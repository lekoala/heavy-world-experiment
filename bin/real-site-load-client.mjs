#!/usr/bin/env node
import http from 'node:http';

const args = new Map(process.argv.slice(2).map((arg) => {
  const [key, value = true] = arg.replace(/^--/, '').split('=');
  return [key, value];
}));
const port = Number(args.get('port'));
const workload = String(args.get('workload'));
const cellId = String(args.get('cell'));
const concurrency = Math.max(1, Number(args.get('concurrency') || 1));
const durationSeconds = Math.max(0.2, Number(args.get('duration') || 2));
const startAtUnixMs = Number(args.get('startAt') || 0);
const waitMs = Math.max(0, Number(args.get('waitMs') || 50));
const productCount = Math.max(1, Number(args.get('productCount') || 10000));
if (!port || !workload || !cellId) {
  throw new Error('port, workload and cell are required');
}

const agent = new http.Agent({ keepAlive: true, maxSockets: concurrency });
const latencies = [];
const statusHistogram = {};
const activeRequests = new Map();
let sequence = 0;
let successful = 0;
let transportErrors = 0;
let invalidResponses = 0;
let applicationErrors = 0;
let responseBytes = 0;

function requestIndex(sequenceNumber) {
  return 1 + (sequenceNumber % productCount);
}

function referenceFor(index) {
  return `rs-${cellId}-${index}`;
}

function urlFor(index) {
  const params = new URLSearchParams({ seq: String(index) });
  if (workload === 'read' || workload === 'wait') {
    params.set('id', String(requestIndex(index)));
  }
  if (workload === 'wait') {
    params.set('ms', String(waitMs));
  }
  if (workload === 'write') {
    params.set('ref', referenceFor(index));
  }
  return `http://127.0.0.1:${port}/${workload}?${params}`;
}

function numeric(value) {
  if (typeof value === 'number') return value;
  if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value);
  return null;
}

function validate(body, index) {
  let decoded;
  try {
    decoded = JSON.parse(body);
  } catch {
    return 'invalid-json';
  }
  if (!decoded || typeof decoded !== 'object') return 'non-object-json';
  if ('error' in decoded) return 'application-error';
  if (decoded.workload !== workload) return 'workload-mismatch';
  if (numeric(decoded.sequence) !== index) return 'sequence-mismatch';

  if (workload === 'static') return null;

  if (workload === 'read' || workload === 'wait') {
    const id = requestIndex(index);
    const row = decoded.row;
    if (!row || typeof row !== 'object') return 'missing-row';
    if (numeric(row.id) !== id) return 'row-id-mismatch';
    if (row.sku !== `real-site-product-${id}`) return 'row-sku-mismatch';
    if (typeof row.name !== 'string' || row.name.length === 0) return 'row-name-mismatch';
    if (numeric(row.price_minor) === null) return 'row-price-mismatch';
    if (workload === 'wait' && numeric(decoded.waitMs) !== waitMs) return 'wait-ms-mismatch';
    return null;
  }

  if (workload === 'write') {
    if (decoded.reference !== referenceFor(index)) return 'reference-mismatch';
    if (!(numeric(decoded.orderId) > 0)) return 'order-id-mismatch';
    return null;
  }

  return 'unknown-workload';
}

function oneRequest(index) {
  return new Promise((resolve) => {
    const started = performance.now();
    let settled = false;
    let request = null;

    const finish = (status, body, transportFailed) => {
      if (settled) return;
      settled = true;
      if (request !== null) activeRequests.delete(request);
      record(performance.now() - started, status, body, transportFailed, index);
      resolve();
    };

    request = http.get(urlFor(index), { agent, timeout: 10000 }, (response) => {
      const chunks = [];
      let ended = false;
      response.on('data', (chunk) => chunks.push(chunk));
      response.on('end', () => {
        ended = true;
        finish(response.statusCode || 0, Buffer.concat(chunks).toString('utf8'), false);
      });
      response.on('error', () => finish(response.statusCode || 0, Buffer.concat(chunks).toString('utf8'), true));
      response.on('close', () => {
        if (!ended || !response.complete) finish(response.statusCode || 0, Buffer.concat(chunks).toString('utf8'), true);
      });
    });
    activeRequests.set(request, (transportFailed = true) => finish(0, '', transportFailed));
    request.on('timeout', () => request.destroy(new Error('request timeout')));
    request.on('error', () => finish(0, '', true));
  });
}

function record(latencyMs, status, body, transportFailed, index) {
  latencies.push(Math.round(latencyMs * 1000) / 1000);
  const key = status > 0 ? String(status) : 'transport';
  statusHistogram[key] = (statusHistogram[key] || 0) + 1;
  responseBytes += body.length;
  if (transportFailed) {
    transportErrors++;
    return;
  }
  if (status !== 200) return;
  const validation = validate(body, index);
  if (validation === 'application-error') {
    applicationErrors++;
    return;
  }
  if (validation !== null) {
    invalidResponses++;
    return;
  }
  successful++;
}

if (startAtUnixMs > Date.now()) {
  await new Promise((resolve) => setTimeout(resolve, startAtUnixMs - Date.now()));
}
const cpuStarted = process.cpuUsage();
const startedUnixMs = Date.now();
const startedAt = performance.now();
const issueDeadline = startedAt + durationSeconds * 1000;
const watchdog = setTimeout(() => {
  for (const [request, finish] of [...activeRequests]) {
    finish(true);
    request.destroy(new Error('lane watchdog deadline'));
  }
}, durationSeconds * 1000 + 15000);

async function slot() {
  while (performance.now() < issueDeadline) {
    const index = ++sequence;
    await oneRequest(index);
  }
}
await Promise.all(Array.from({ length: concurrency }, () => slot()));
clearTimeout(watchdog);
agent.destroy();
const endedAt = performance.now();
const endedUnixMs = Date.now();
const wallSeconds = (endedAt - startedAt) / 1000;
const cpu = process.cpuUsage(cpuStarted);
const clientCpuMilliseconds = (cpu.user + cpu.system) / 1000;
const sortedKeys = Object.keys(statusHistogram).sort();
const sortedHistogram = {};
for (const key of sortedKeys) sortedHistogram[key] = statusHistogram[key];

process.stdout.write(`${JSON.stringify({
  latenciesMs: latencies,
  completedRequests: latencies.length,
  successfulRequests: successful,
  transportErrors,
  invalidResponses,
  applicationErrors,
  statusHistogram: sortedHistogram,
  responseBytes,
  startedAtUnixMs: startedUnixMs,
  endedAtUnixMs: endedUnixMs,
  wallSeconds,
  clientCpuMilliseconds,
  clientCpuUtilizationPercent: wallSeconds > 0 ? Math.round((clientCpuMilliseconds / (wallSeconds * 1000)) * 10000) / 100 : 0,
  throughputPerSecond: wallSeconds > 0 ? Math.round((successful / wallSeconds) * 100) / 100 : 0,
  node: process.version,
})}\n`);
