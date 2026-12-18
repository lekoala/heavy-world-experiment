#!/usr/bin/env node
import assert from 'node:assert/strict';
import http from 'node:http';
import { spawn } from 'node:child_process';

const client = new URL('../bin/runtime-shift-saturation-client.mjs', import.meta.url).pathname;
const server = http.createServer((request, response) => {
  const url = new URL(request.url || '/', 'http://127.0.0.1');
  if (url.searchParams.get('sequence') === '1') {
    response.writeHead(200, { 'content-type': 'application/json' });
    response.write('{"interrupted":');
    response.socket.destroy();
    return;
  }
  response.writeHead(200, { 'content-type': 'application/json' });
  response.end(JSON.stringify({ worker: { bootId: 'test', pid: 1, applicationId: 1 } }));
});

await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const address = server.address();
assert.ok(address && typeof address === 'object');

const child = spawn(process.execPath, [
  client,
  `--port=${address.port}`,
  '--workload=w0',
  '--cell=client-error-test',
  '--concurrency=1',
  '--duration=0.5',
], { stdio: ['ignore', 'pipe', 'pipe'] });
let stdout = '';
let stderr = '';
child.stdout.on('data', (chunk) => { stdout += chunk; });
child.stderr.on('data', (chunk) => { stderr += chunk; });
const exitCode = await new Promise((resolve, reject) => {
  const killer = setTimeout(() => {
    child.kill('SIGKILL');
    reject(new Error(`defective-server client test timed out: ${stderr}`));
  }, 7000);
  child.on('close', (code) => {
    clearTimeout(killer);
    resolve(code);
  });
});
server.closeAllConnections();
await new Promise((resolve) => server.close(resolve));

assert.equal(exitCode, 0, stderr);
const result = JSON.parse(stdout);
assert.ok(result.completedRequests >= 2, 'expected repeated closed-loop requests');
assert.ok(result.transportErrors >= 1, 'interrupted response must be recorded as a transport error');
assert.equal(result.completedRequests, result.successfulRequests + result.transportErrors);
assert.ok(result.startedAtUnixMs <= result.endedAtUnixMs, 'lane timing window must be ordered');
console.log('runtime-shift saturation client error handling test passed');
