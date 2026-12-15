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

export const test = base.extend({
  server: [async ({}, use, workerInfo) => {
    const strategy = process.env.HWXP_STRATEGY || 'e4';
    const profile = process.env.HWXP_PROFILE || 'probe';
    const run = `pw${workerInfo.workerIndex}${Math.random().toString(36).slice(2, 9)}`.replace(/[^a-z0-9]/g, '').toLowerCase();
    const runtimeFile = path.join(root, 'runtime', `${run}.json`);
    execFileSync(php, [
      'bin/cross-process.php',
      `--runtime=${runtimeFile}`,
      '--action=init',
      `--run=${run}`,
      `--strategy=${strategy}`,
      `--profile=${profile}`,
    ], { cwd: root, stdio: 'pipe' });

    const port = await freePort();
    const child = spawn(php, ['-S', `127.0.0.1:${port}`, 'bin/server.php'], {
      cwd: root,
      env: { ...process.env, HWXP_RUNTIME: runtimeFile },
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    let serverOutput = '';
    child.stdout.on('data', (chunk) => { serverOutput += chunk; });
    child.stderr.on('data', (chunk) => { serverOutput += chunk; });
    const baseUrl = `http://127.0.0.1:${port}`;
    await waitForServer(baseUrl);

    await use({ baseUrl, runtimeFile, strategy, profile, run });

    child.kill('SIGTERM');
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
