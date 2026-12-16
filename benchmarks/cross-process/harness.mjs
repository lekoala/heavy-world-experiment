import { spawn, execFileSync } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';

export const root = path.resolve(new URL('../..', import.meta.url).pathname);
export const php = process.env.PHP_BINARY || 'php';

export async function freePort() {
  return new Promise((resolve, reject) => {
    const listener = net.createServer();
    listener.on('error', reject);
    listener.listen(0, '127.0.0.1', () => {
      const port = listener.address().port;
      listener.close(() => resolve(port));
    });
  });
}

export async function waitForServer(baseUrl) {
  const deadline = Date.now() + 10000;
  while (Date.now() < deadline) {
    try {
      const response = await fetch(`${baseUrl}/control/state`);
      if (response.ok) return;
    } catch {}
    await new Promise((resolve) => setTimeout(resolve, 75));
  }
  throw new Error('server did not start');
}

export async function startWorld({ strategy, profile = 'small', run, variant = 'r0' }) {
  const safeRun = run.replace(/[^a-z0-9]/g, '').toLowerCase();
  const runtimeFile = path.join(root, 'runtime', `${safeRun}.json`);
  for (const suffix of ['.json', '.events.ndjson']) {
    fs.rmSync(path.join(root, 'runtime', `${safeRun}${suffix}`), { force: true });
  }
  execFileSync(php, [
    'bin/cross-process.php',
    `--runtime=${runtimeFile}`,
    '--action=init',
    `--run=${safeRun}`,
    `--strategy=${strategy}`,
    `--profile=${profile}`,
    `--variant=${variant}`,
  ], { cwd: root, stdio: 'pipe' });
  const port = await freePort();
  const child = spawn(php, ['-S', `127.0.0.1:${port}`, 'bin/server.php'], {
    cwd: root,
    env: { ...process.env, HWXP_RUNTIME: runtimeFile },
    stdio: ['ignore', 'ignore', 'pipe'],
  });
  let stderr = '';
  child.stderr.on('data', (chunk) => { stderr += chunk; });
  const baseUrl = `http://127.0.0.1:${port}`;
  await waitForServer(baseUrl);
  return {
    strategy,
    profile,
    variant,
    run: safeRun,
    runtimeFile,
    baseUrl,
    child,
    async stop() {
      child.kill('SIGTERM');
      await new Promise((resolve) => setTimeout(resolve, 100));
      try {
        execFileSync(php, ['bin/cross-process.php', `--runtime=${runtimeFile}`, '--action=drop'], { cwd: root, stdio: 'pipe' });
      } catch (error) {
        console.warn(`cleanup failed for ${safeRun}: ${error.message}\n${stderr}`);
      }
    },
  };
}

export async function ensureClean(baseUrl) {
  const started = performance.now();
  const response = await fetch(`${baseUrl}/control/ensure-clean`, { method: 'POST' });
  const body = await response.json();
  if (!response.ok) throw new Error(`ensure-clean failed: ${JSON.stringify(body)}`);
  return { ...body, clientDurationMs: performance.now() - started };
}

export async function runScenario(baseUrl, mutating) {
  const started = performance.now();
  const reads = [
    fetch(`${baseUrl}/api/products`),
    fetch(`${baseUrl}/api/customer-orders?customerId=1`),
    fetch(`${baseUrl}/api/stock?productId=1&warehouseId=1`),
  ];
  const responses = await Promise.all(reads);
  for (const response of responses) {
    if (!response.ok) throw new Error(`read scenario failed: HTTP ${response.status}`);
  }
  if (mutating) {
    const mutation = await fetch(`${baseUrl}/api/orders`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ customerId: 1, productId: 1, warehouseId: 1, quantity: 1 }),
    });
    if (!mutation.ok) throw new Error(`mutating scenario failed: HTTP ${mutation.status} ${await mutation.text()}`);
  }
  return performance.now() - started;
}

export async function state(baseUrl) {
  const response = await fetch(`${baseUrl}/control/state`);
  if (!response.ok) throw new Error(`state failed: HTTP ${response.status}`);
  return response.json();
}

export function childCpuMs(pid) {
  try {
    const stat = fs.readFileSync(`/proc/${pid}/stat`, 'utf8');
    const close = stat.lastIndexOf(')');
    const rest = stat.slice(close + 2).split(' ');
    const ticks = Number(execFileSync('getconf', ['CLK_TCK'], { encoding: 'utf8' }).trim());
    return ((Number(rest[11]) + Number(rest[12])) / ticks) * 1000;
  } catch {
    return 0;
  }
}

export function phpVersion() {
  return execFileSync(php, ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim();
}

export function postgresVersion() {
  const code = '$dsn = getenv("HEAVY_WORLD_DSN") ?: "pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test"; $pdo = new PDO($dsn, getenv("HEAVY_WORLD_USER") ?: "heavy", getenv("HEAVY_WORLD_PASSWORD") ?: "heavy"); echo $pdo->query("SHOW server_version")->fetchColumn();';
  return execFileSync(php, ['-r', code], { encoding: 'utf8' }).trim();
}

export function composerDependencyRevisions() {
  const lock = JSON.parse(fs.readFileSync(path.join(root, 'composer.lock'), 'utf8'));
  return Object.fromEntries(['lekoala/kaly-db', 'lekoala/kaly-tests', 'lekoala/kaly-mago', 'carthage-software/mago']
    .map((name) => [name, findComposerPackage(lock, name)]).filter(([, value]) => value));
}

function findComposerPackage(lock, name) {
  for (const section of ['packages', 'packages-dev']) {
    const found = (lock[section] || []).find((entry) => entry.name === name);
    if (found) return { version: found.version, reference: found.source?.reference || 'unknown' };
  }
  return null;
}

export function median(values) {
  if (values.length === 0) return 0;
  const sorted = [...values].sort((a, b) => a - b);
  const middle = Math.floor(sorted.length / 2);
  return sorted.length % 2 ? sorted[middle] : (sorted[middle - 1] + sorted[middle]) / 2;
}
