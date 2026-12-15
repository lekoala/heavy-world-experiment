#!/usr/bin/env node
import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { childCpuMs, ensureClean, median, root, startWorld, state } from './harness.mjs';

const args = new Map(process.argv.slice(2).map((arg) => {
  const [key, value = true] = arg.replace(/^--/, '').split('=');
  return [key, value];
}));
const iterations = Number(args.get('iterations') || 1);
const scenarioCount = Number(args.get('scenarios') || 4);
const profile = String(args.get('profile') || 'probe');
const strategies = String(args.get('strategies') || 'e1,e2,e3,e4,e5').split(',');
const ratios = String(args.get('ratios') || '0,25,50,75,100').split(',').map(Number);
const out = String(args.get('out') || 'benchmarks/results/cross-process-browser-matrix.json');

if (scenarioCount % 4 !== 0) {
  throw new Error('scenario count must be divisible by 4 so the mutation ratios are exact');
}

const cells = [];
for (let iteration = 1; iteration <= iterations; iteration++) {
  for (const ratio of ratios) {
    for (const strategy of strategies) {
      const mutatingCount = Math.round((ratio / 100) * scenarioCount);
      const run = `bb${iteration}r${ratio}${strategy}${Math.random().toString(36).slice(2, 7)}`;
      const world = await startWorld({ strategy, profile, run });
      const cpuStart = childCpuMs(world.child.pid);
      const browserStart = performance.now();
      const browser = await chromium.launch({ headless: true });
      const browserStartupMs = performance.now() - browserStart;
      const wallStart = performance.now();
      const scenarios = [];
      let failed = null;
      try {
        for (let index = 0; index < scenarioCount; index++) {
          const mutating = index < mutatingCount;
          const clean = await ensureClean(world.baseUrl);
          const contextStart = performance.now();
          const context = await browser.newContext();
          const page = await context.newPage();
          const contextMs = performance.now() - contextStart;
          const interactionStart = performance.now();
          await page.goto(`${world.baseUrl}/api/products`);
          await page.goto(`${world.baseUrl}/api/customer-orders?customerId=1`);
          await page.goto(`${world.baseUrl}/api/stock?productId=1&warehouseId=1`);
          if (mutating) {
            await page.goto(`${world.baseUrl}/`);
            await page.getByRole('button', { name: 'Create order' }).click();
            await page.waitForFunction(() => document.body.textContent.includes('orderId'));
          }
          const interactionMs = performance.now() - interactionStart;
          await context.close();
          scenarios.push({
            index,
            mutating,
            ensureAction: clean.action,
            ensureMs: round(clean.clientDurationMs),
            contextMs: round(contextMs),
            interactionMs: round(interactionMs),
          });
        }
      } catch (error) {
        failed = error.message;
      }
      const wallMs = performance.now() - wallStart;
      await browser.close();
      const cpuMs = childCpuMs(world.child.pid) - cpuStart;
      let finalState = null;
      try {
        finalState = await state(world.baseUrl);
      } catch (error) {
        failed ||= error.message;
      }
      await world.stop();
      cells.push({
        iteration,
        strategy,
        mutationRatio: ratio,
        scenarioCount,
        mutatingCount,
        failed,
        wallMs: round(wallMs),
        browserStartupMs: round(browserStartupMs),
        childCpuMs: round(cpuMs),
        childCpuScope: 'php-server-process; browser CPU is outside this counter',
        contextMsMedian: round(median(scenarios.map((scenario) => scenario.contextMs))),
        interactionMsMedian: round(median(scenarios.map((scenario) => scenario.interactionMs))),
        ensureMsMedian: round(median(scenarios.map((scenario) => scenario.ensureMs))),
        scenarios,
        metrics: finalState?.metrics || null,
      });
      console.log(`browser ${strategy} ${ratio}% iteration ${iteration}: wall=${round(wallMs)}ms failed=${failed || 'no'}`);
    }
  }
}

const artifact = {
  schemaVersion: 1,
  experiment: 'cross-process-isolation',
  level: 'browser',
  protocol: {
    profile,
    iterations,
    scenarioCount,
    mutationRatios: ratios,
    strategies,
    scenarioShape: 'browser navigations for products/history/stock; mutating scenarios use the HTML create-order form',
    browser: 'chromium headless, one browser process per matrix cell and one isolated context per scenario',
  },
  environment: {
    node: process.version,
    playwright: JSON.parse(fs.readFileSync(path.join(root, 'package-lock.json'), 'utf8')).packages?.['node_modules/@playwright/test']?.version || null,
  },
  cells,
};
const outFile = path.join(root, out);
fs.mkdirSync(path.dirname(outFile), { recursive: true });
fs.writeFileSync(outFile, `${JSON.stringify(artifact, null, 2)}\n`);
console.log(`wrote ${out}`);

function round(value) {
  return Math.round((value + Number.EPSILON) * 1000) / 1000;
}
