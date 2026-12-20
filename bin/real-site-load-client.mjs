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
const checkoutOffset = Math.max(0, Number(args.get('checkoutOffset') || 0));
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
let successfulCheckouts = 0;
let localCheckoutOrdinal = 0;
const checkoutOrdinals = new Map();
const workloadCounts = {};

function requestIndex(sequenceNumber) {
  return 1 + (sequenceNumber % productCount);
}

function endpointFor(index) {
  if (workload !== 'mixed') return workload;
  // Coprime permutation: exact 60/20/10/10 totals per 100 requests without
  // placing all checkouts in a tail position that slow runtimes never reach.
  const bucket = ((index % 100) * 37) % 100;
  if (bucket < 60) return 'read';
  if (bucket < 80) return 'catalog';
  if (bucket < 90) return 'report';
  return 'checkout';
}

function checkoutOrdinalFor(index) {
  if (!checkoutOrdinals.has(index)) {
    localCheckoutOrdinal++;
    checkoutOrdinals.set(index, checkoutOffset + localCheckoutOrdinal);
  }
  return checkoutOrdinals.get(index);
}

function referenceFor(index, endpoint = endpointFor(index)) {
  const sequence = endpoint === 'checkout' ? checkoutOrdinalFor(index) : index;
  return `${endpoint === 'checkout' ? 'checkout' : 'rs'}-${cellId}-${sequence}`;
}

function checkoutProductIds(index) {
  const checkoutSequence = checkoutOrdinalFor(index);
  const first = 1 + ((checkoutSequence * 37) % productCount);
  let second = ((first - 1 + 4999) % productCount) + 1;
  if (second === first && productCount > 1) second = (first % productCount) + 1;
  return [first, second];
}

function expectedCatalogRows(index) {
  const category = index % 20;
  const rows = [];
  const first = category === 0 ? 20 : category;
  for (let id = first; id <= productCount && rows.length < 20; id += 20) {
    rows.push({ id, sku: `real-site-product-${id}`, name: `Real site product ${id}`, price_minor: 500 + id * 17 });
  }
  return rows;
}

function expectedReportRows() {
  const rows = Array.from({ length: 20 }, (_, category) => ({ category, products: 0, valueMinor: 0 }));
  for (let id = 1; id <= productCount; id++) {
    const row = rows[id % 20];
    row.products++;
    row.valueMinor += 500 + id * 17;
  }
  return rows;
}

function urlFor(index) {
  const endpoint = endpointFor(index);
  const params = new URLSearchParams({ seq: String(index) });
  if (endpoint === 'read' || endpoint === 'wait') {
    params.set('id', String(requestIndex(index)));
  }
  if (endpoint === 'wait') {
    params.set('ms', String(waitMs));
  }
  if (endpoint === 'catalog') {
    params.set('category', String(index % 20));
  }
  if (endpoint === 'write' || endpoint === 'checkout') {
    params.set('ref', referenceFor(index, endpoint));
  }
  if (endpoint === 'checkout') {
    params.set('count', String(productCount));
    params.set('checkoutSeq', String(checkoutOrdinalFor(index)));
  }
  return `http://127.0.0.1:${port}/${endpoint}?${params}`;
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
  const endpoint = endpointFor(index);
  if (decoded.workload !== endpoint) return 'workload-mismatch';
  if (numeric(decoded.sequence) !== index) return 'sequence-mismatch';

  if (endpoint === 'static') return null;

  if (endpoint === 'read' || endpoint === 'wait') {
    const id = requestIndex(index);
    const row = decoded.row;
    if (!row || typeof row !== 'object') return 'missing-row';
    if (numeric(row.id) !== id) return 'row-id-mismatch';
    if (row.sku !== `real-site-product-${id}`) return 'row-sku-mismatch';
    if (row.name !== `Real site product ${id}`) return 'row-name-mismatch';
    if (numeric(row.price_minor) !== 500 + id * 17) return 'row-price-mismatch';
    if (endpoint === 'wait' && numeric(decoded.waitMs) !== waitMs) return 'wait-ms-mismatch';
    return null;
  }

  if (endpoint === 'catalog') {
    const expected = expectedCatalogRows(index);
    const rows = decoded.rows;
    if (!Array.isArray(rows) || rows.length !== expected.length) return 'catalog-rows-mismatch';
    for (let position = 0; position < expected.length; position++) {
      const row = rows[position];
      const want = expected[position];
      if (!row || typeof row !== 'object') return 'catalog-row-missing';
      if (numeric(row.id) !== want.id) return 'catalog-row-id-mismatch';
      if (row.sku !== want.sku) return 'catalog-row-sku-mismatch';
      if (row.name !== want.name) return 'catalog-row-name-mismatch';
      if (numeric(row.price_minor) !== want.price_minor) return 'catalog-row-price-mismatch';
    }
    return null;
  }

  if (endpoint === 'report') {
    const expected = expectedReportRows();
    const rows = decoded.rows;
    if (!Array.isArray(rows) || rows.length !== expected.length) return 'report-rows-mismatch';
    for (let position = 0; position < expected.length; position++) {
      const row = rows[position];
      const want = expected[position];
      if (!row || typeof row !== 'object') return 'report-row-missing';
      if (numeric(row.category) !== want.category) return 'report-category-mismatch';
      if (numeric(row.products) !== want.products) return 'report-products-mismatch';
      if (numeric(row.valueMinor) !== want.valueMinor) return 'report-value-mismatch';
    }
    return null;
  }

  if (endpoint === 'write') {
    if (decoded.reference !== referenceFor(index, endpoint)) return 'reference-mismatch';
    if (!(numeric(decoded.orderId) > 0)) return 'order-id-mismatch';
    return null;
  }

  if (endpoint === 'checkout') {
    if (decoded.reference !== referenceFor(index, endpoint)) return 'reference-mismatch';
    if (!(numeric(decoded.orderId) > 0)) return 'order-id-mismatch';
    const [first, second] = checkoutProductIds(index);
    const expectedItems = [
      { productId: first, quantity: 1, unitPriceMinor: 500 + first * 17 },
      { productId: second, quantity: 2, unitPriceMinor: 500 + second * 17 },
    ].sort((left, right) => left.productId - right.productId);
    const expectedTotal = expectedItems.reduce((total, item) => total + item.quantity * item.unitPriceMinor, 0);
    if (numeric(decoded.totalMinor) !== expectedTotal) return 'checkout-total-mismatch';
    const items = decoded.items;
    if (!Array.isArray(items) || items.length !== expectedItems.length) return 'checkout-items-mismatch';
    for (let position = 0; position < expectedItems.length; position++) {
      const item = items[position];
      const want = expectedItems[position];
      if (!item || typeof item !== 'object') return 'checkout-item-missing';
      if (numeric(item.productId) !== want.productId) return 'checkout-product-mismatch';
      if (numeric(item.quantity) !== want.quantity) return 'checkout-quantity-mismatch';
      if (numeric(item.unitPriceMinor) !== want.unitPriceMinor) return 'checkout-price-mismatch';
    }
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
  const endpoint = endpointFor(index);
  workloadCounts[endpoint] = (workloadCounts[endpoint] || 0) + 1;
  if (endpoint === 'checkout') successfulCheckouts++;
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
  successfulCheckouts,
  workloadCounts,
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
