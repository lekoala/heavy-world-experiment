import { test as base, expect } from '@playwright/test';
import { spawn, execFile, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const php = process.env.PHP_BINARY || 'php';

async function freePort() {
  return new Promise((resolve, reject) => {
    const listener = net.createServer();
    listener.on('error', reject);
    listener.listen(0, '127.0.0.1', () => {
      const address = listener.address();
      const port = address.port;
      listener.close(() => resolve(port));
    });
  });
}

async function waitForServer(baseUrl) {
  const deadline = Date.now() + 10000;
  let lastError;
  while (Date.now() < deadline) {
    try {
      const response = await fetch(`${baseUrl}/control/state`);
      if (response.ok) return;
      lastError = new Error(`HTTP ${response.status}`);
    } catch (error) {
      lastError = error;
    }
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
  throw lastError || new Error('server did not start');
}


async function portAccepts(port) {
  return new Promise((resolve) => {
    const socket = net.connect(port, '127.0.0.1');
    socket.once('connect', () => { socket.end(); resolve(true); });
    socket.once('error', () => resolve(false));
  });
}

// A freePort()-then-bind sequence is a race: two workers can probe the same
// port, and the loser of the bind exits silently on its stderr pipe. Worse,
// the loser's traffic then flows through the winner's socket and breaks when
// the winner tears down — intermittent, timing-dependent, CI-shaped. Ports
// are therefore allocated from a worker-scoped range, making cross-worker
// collision impossible by construction, and the child is verified to have
// actually bound its port — a probe alone cannot tell our listener from
// another process's.
async function spawnBound(command, args, options, firstPort, timeoutMs = 4000) {
  for (let attempt = 0; attempt < 6; attempt++) {
    const bindPort = firstPort + attempt;
    const child = spawn(command, args(bindPort), options);
    let exited = false;
    child.once('exit', () => { exited = true; });
    // Let a losing child exit before probing: a successful probe on a port
    // owned by another process must never validate this child.
    await new Promise((resolve) => setTimeout(resolve, 250));
    const deadline = Date.now() + timeoutMs;
    while (Date.now() < deadline) {
      if (exited) break;
      if (await portAccepts(bindPort)) {
        return { child, port: bindPort };
      }
      await new Promise((resolve) => setTimeout(resolve, 60));
    }
    child.kill('SIGKILL');
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
  throw new Error('child process could not bind a port after several attempts');
}

function workerPortBase(workerIndex) {
  // 500 ports per worker; the server uses the base, the proxy base + 250,
  // with a few retry increments each — adjacent workers can never overlap.
  return 20000 + (workerIndex % 16) * 500 + Math.floor(Math.random() * 100);
}

export const test = base.extend({
  server: [async ({}, use, workerInfo) => {
    const strategy = process.env.HWXP_STRATEGY || 'e4';
    const profile = process.env.HWXP_PROFILE || 'probe';
    const run = `pw${workerInfo.workerIndex}${Math.random().toString(36).slice(2, 9)}`.replace(/[^a-z0-9]/g, '').toLowerCase();
    const runtimeFile = path.join(root, 'runtime', `${run}.json`);
    // Optional one-way latency injection (P6): every PostgreSQL connection of
    // this worker — world construction included — goes through a per-worker
    // latency proxy reusing the validated P4 mechanism.
    const latencyMs = Number.parseFloat(process.env.HWXP_LATENCY_MS || '0');
    let proxy = null;
    let dsnEnv = {};
    if (latencyMs > 0) {
      // Never hardcode the target topology: parse the reference DSN exactly
      // like the P4 harness, then rewrite host/port through the proxy.
      const referenceDsn = process.env.HEAVY_WORLD_DSN || 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
      const dsnMatch = referenceDsn.match(/^pgsql:host=([^;]+);port=(\d+);dbname=([^;]+)/);
      if (!dsnMatch) throw new Error(`unsupported HEAVY_WORLD_DSN for latency injection: ${referenceDsn}`);
      const [, targetHost, targetPort, dbname] = dsnMatch;
      const statsFile = path.join(root, 'runtime', `${run}-proxy-stats.jsonl`);
      const proxyBase = workerPortBase(workerInfo.workerIndex) + 250;
      const boundProxy = await spawnBound(php, (port) => [
        'benchmarks/infra/latency-proxy.php',
        String(port), targetPort, String(latencyMs), statsFile,
      ], { cwd: root, stdio: ['ignore', 'pipe', 'pipe'] }, proxyBase);
      proxy = boundProxy.child;
      dsnEnv = { HEAVY_WORLD_DSN: `pgsql:host=127.0.0.1;port=${boundProxy.port};dbname=${dbname}` };
    }
    const initStart = performance.now();
    execFileSync(php, [
      'bin/cross-process.php',
      `--runtime=${runtimeFile}`,
      '--action=init',
      `--run=${run}`,
      `--strategy=${strategy}`,
      `--profile=${profile}`,
    ], { cwd: root, stdio: 'pipe', env: { ...process.env, ...dsnEnv } });
    const worldInitMs = performance.now() - initStart;

    const serverBase = workerPortBase(workerInfo.workerIndex);
    const boundServer = await spawnBound(php, (candidate) => [
      '-S', `127.0.0.1:${candidate}`, 'bin/server.php',
    ], {
      cwd: root,
      env: { ...process.env, ...dsnEnv, HWXP_RUNTIME: runtimeFile },
      stdio: ['ignore', 'pipe', 'pipe'],
    }, serverBase);
    const child = boundServer.child;
    const port = boundServer.port;
    let serverOutput = '';
    child.stdout.on('data', (chunk) => { serverOutput += chunk; });
    child.stderr.on('data', (chunk) => { serverOutput += chunk; });
    const baseUrl = `http://127.0.0.1:${port}`;
    await waitForServer(baseUrl);

    await use({ baseUrl, runtimeFile, strategy, profile, run, worldInitMs, latencyMs });

    child.kill('SIGTERM');
    if (proxy) proxy.kill('SIGTERM');
    try {
      execFileSync(php, ['bin/cross-process.php', `--runtime=${runtimeFile}`, '--action=drop'], { cwd: root, stdio: 'pipe' });
    } catch (error) {
      console.warn(`cross-process cleanup failed: ${error.message}\n${serverOutput}`);
    }
  }, { scope: 'worker' }],

  cleanWorld: [async ({ server, request }, use) => {
    const response = await request.post(`${server.baseUrl}/control/ensure-clean`);
    expect(response.ok(), await response.text()).toBeTruthy();
    await use();
  }, { auto: true }],
});

export { expect };

const execFileAsync = promisify(execFile);

export async function independentProcessMutation(server) {
  return execFileAsync(php, [
    'bin/cross-process.php',
    `--runtime=${server.runtimeFile}`,
    '--action=independent-mutation',
  ], { cwd: root });
}

export function heldIndependentProcessMutation(server, delayMs = 500) {
  const child = spawn(php, [
    'bin/cross-process.php',
    `--runtime=${server.runtimeFile}`,
    '--action=held-independent-mutation',
    `--delay=${delayMs}`,
  ], { cwd: root, stdio: ['ignore', 'pipe', 'pipe'] });
  let stdout = '';
  let stderr = '';
  const started = new Promise((resolve, reject) => {
    child.stdout.on('data', (chunk) => {
      stdout += chunk;
      if (stdout.includes('ready')) resolve();
    });
    child.stderr.on('data', (chunk) => { stderr += chunk; });
    child.on('error', reject);
    child.on('close', (code) => {
      if (code !== 0) reject(new Error(`held writer exited ${code}: ${stderr}`));
    });
  });
  const done = new Promise((resolve, reject) => {
    child.on('error', reject);
    child.on('close', (code) => {
      if (code === 0) resolve({ stdout, stderr });
      else reject(new Error(`held writer exited ${code}: ${stderr}`));
    });
  });
  return { started, done };
}
