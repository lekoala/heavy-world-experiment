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
const durationSeconds = Math.max(0.5, Number(args.get('duration') || 2));
const startAtUnixMs = Number(args.get('startAt') || 0);
if (!port || !workload || !cellId) {
  throw new Error('port, workload and cell are required');
}

const agent = new http.Agent({ keepAlive: true, maxSockets: concurrency });
const latencies = [];
const statusHistogram = {};
const workerBoots = new Set();
const workerPids = new Set();
const applicationIds = new Set();
let sequence = 0;
let successful = 0;
let transportErrors = 0;
let invalidJson = 0;
let jsonSamples = 0;
let applicationErrors = 0;
let responseBytes = 0;

function urlFor(index) {
  const user = index % 2 === 0 ? 'user-a' : 'user-b';
  const org = index % 2 === 0 ? 'org-a' : 'org-b';
  const params = new URLSearchParams({
    workload,
    user,
    org,
    sequence: String(index),
    requestId: `saturation-${cellId}-${index}`,
    diagnosticsOff: '1',
  });
  return `http://127.0.0.1:${port}/?${params}`;
}

function oneRequest(index) {
  return new Promise((resolve) => {
    const started = performance.now();
    let failed = false;
    const request = http.get(urlFor(index), { agent, timeout: 10000 }, (response) => {
      const chunks = [];
      response.on('data', (chunk) => chunks.push(chunk));
      response.on('end', () => {
        const latencyMs = performance.now() - started;
        const body = Buffer.concat(chunks).toString('utf8');
        record(latencyMs, response.statusCode || 0, body, failed);
        resolve();
      });
    });
    request.on('timeout', () => request.destroy(new Error('request timeout')));
    request.on('error', () => {
      if (!request.destroyed) {
        request.destroy();
      }
      const latencyMs = performance.now() - started;
      record(latencyMs, 0, '', true);
      resolve();
    });
  });
}

function record(latencyMs, status, body, transportFailed) {
  latencies.push(Math.round(latencyMs * 1000) / 1000);
  const key = status > 0 ? String(status) : 'transport';
  statusHistogram[key] = (statusHistogram[key] || 0) + 1;
  responseBytes += body.length;
  if (transportFailed) {
    transportErrors++;
  }
  if (!transportFailed && status === 200 && body !== '') {
    successful++;
  }

  const completed = latencies.length;
  if (!(completed <= 20 || completed % 16 === 0)) {
    return;
  }
  if (transportFailed || body === '') {
    return;
  }
  jsonSamples++;
  try {
    const decoded = JSON.parse(body);
    if (decoded && typeof decoded === 'object') {
      if ('error' in decoded) {
        applicationErrors++;
      }
      if (decoded.worker && typeof decoded.worker === 'object') {
        if (decoded.worker.bootId !== undefined) workerBoots.add(String(decoded.worker.bootId));
        if (decoded.worker.pid !== undefined) workerPids.add(String(decoded.worker.pid));
        if (decoded.worker.applicationId !== undefined) applicationIds.add(String(decoded.worker.applicationId));
      }
    } else {
      invalidJson++;
    }
  } catch {
    invalidJson++;
  }
}

if (startAtUnixMs > Date.now()) {
  await new Promise((resolve) => setTimeout(resolve, startAtUnixMs - Date.now()));
}
const cpuStarted = process.cpuUsage();
const startedAt = performance.now();
const issueDeadline = startedAt + durationSeconds * 1000;
async function slot() {
  while (performance.now() < issueDeadline) {
    const index = ++sequence;
    await oneRequest(index);
  }
}
await Promise.all(Array.from({ length: concurrency }, () => slot()));
agent.destroy();
const wallSeconds = (performance.now() - startedAt) / 1000;
const cpu = process.cpuUsage(cpuStarted);
const clientCpuMilliseconds = (cpu.user + cpu.system) / 1000;
const sortedKeys = Object.keys(statusHistogram).sort();
const sortedHistogram = {};
for (const key of sortedKeys) sortedHistogram[key] = statusHistogram[key];

const result = {
  latenciesMs: latencies,
  completedRequests: latencies.length,
  successfulRequests: successful,
  transportErrors,
  invalidJsonResponses: invalidJson,
  jsonSampledResponses: jsonSamples,
  applicationErrors,
  statusHistogram: sortedHistogram,
  responseBytes,
  wallSeconds,
  clientCpuMilliseconds,
  clientCpuUtilizationPercent: wallSeconds > 0 ? Math.round((clientCpuMilliseconds / (wallSeconds * 1000)) * 10000) / 100 : 0,
  throughputPerSecond: wallSeconds > 0 ? Math.round((successful / wallSeconds) * 100) / 100 : 0,
  distinctWorkerBootsInJsonSamples: workerBoots.size,
  distinctWorkerPidsInJsonSamples: workerPids.size,
  distinctApplicationIdsInJsonSamples: applicationIds.size,
  workerBootsInJsonSamples: [...workerBoots],
  workerPidsInJsonSamples: [...workerPids],
  applicationIdsInJsonSamples: [...applicationIds],
  node: process.version,
};
process.stdout.write(`${JSON.stringify(result)}\n`);
