#!/usr/bin/env node
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { childCpuMs, ensureClean, median, root, runScenario, startWorld, state } from './harness.mjs';

const args = new Map(process.argv.slice(2).map((arg) => {
  const [key, value = true] = arg.replace(/^--/, '').split('=');
  return [key, value];
}));
const iterations = Number(args.get('iterations') || 3);
const scenarioCount = Number(args.get('scenarios') || 12);
const profile = String(args.get('profile') || 'small');
const strategies = String(args.get('strategies') || 'e1,e2,e3,e4,e5').split(',');
const ratios = String(args.get('ratios') || '0,25,50,75,100').split(',').map(Number);
const out = String(args.get('out') || 'benchmarks/results/cross-process-http-matrix.json');

if (scenarioCount % 4 !== 0) {
  throw new Error('scenario count must be divisible by 4 so the mutation ratios are exact');
}

const cells = [];
for (let iteration = 1; iteration <= iterations; iteration++) {
  for (const ratio of ratios) {
    for (const strategy of strategies) {
      const mutatingCount = Math.round((ratio / 100) * scenarioCount);
      const run = `bm${iteration}r${ratio}${strategy}${Math.random().toString(36).slice(2, 7)}`;
      const world = await startWorld({ strategy, profile, run });
      const cpuStart = childCpuMs(world.child.pid);
      const wallStart = performance.now();
      const scenarios = [];
      let failed = null;
      try {
        for (let index = 0; index < scenarioCount; index++) {
          const mutating = index < mutatingCount;
          const clean = await ensureClean(world.baseUrl);
          const scenarioMs = await runScenario(world.baseUrl, mutating);
          scenarios.push({
            index,
            mutating,
            ensureAction: clean.action,
            ensureMs: round(clean.clientDurationMs),
            scenarioMs: round(scenarioMs),
          });
        }
      } catch (error) {
        failed = error.message;
      }
      const wallMs = performance.now() - wallStart;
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
        childCpuMs: round(cpuMs),
        scenarioMsMedian: round(median(scenarios.map((scenario) => scenario.scenarioMs))),
        ensureMsMedian: round(median(scenarios.map((scenario) => scenario.ensureMs))),
        scenarios,
        metrics: finalState?.metrics || null,
      });
      console.log(`${strategy} ${ratio}% iteration ${iteration}: wall=${round(wallMs)}ms failed=${failed || 'no'}`);
    }
  }
}

const summaries = [];
for (const strategy of strategies) {
  for (const ratio of ratios) {
    const matching = cells.filter((cell) => cell.strategy === strategy && cell.mutationRatio === ratio && !cell.failed);
    summaries.push({
      strategy,
      mutationRatio: ratio,
      iterations: matching.length,
      wallMsMedian: round(median(matching.map((cell) => cell.wallMs))),
      childCpuMsMedian: round(median(matching.map((cell) => cell.childCpuMs))),
      worldBuildsMedian: round(median(matching.map((cell) => cell.metrics?.worldBuilds || 0))),
      restorationsMedian: round(median(matching.map((cell) => cell.metrics?.restorations || 0))),
      skippedRestorationsMedian: round(median(matching.map((cell) => cell.metrics?.skippedRestorations || 0))),
      dirtyCheckMsMedian: round(median(matching.map((cell) => cell.metrics?.dirtyCheckMs || 0))),
      restorationMsMedian: round(median(matching.map((cell) => cell.metrics?.restorationMs || 0))),
      httpExecutionMsMedian: round(median(matching.map((cell) => cell.metrics?.httpExecutionMs || 0))),
      sqlCountMedian: round(median(matching.map((cell) => cell.metrics?.sqlCount || 0))),
      transactionSqlCountMedian: round(median(matching.map((cell) => cell.metrics?.transactionSqlCount || 0))),
    });
  }
}

const composerLock = JSON.parse(fs.readFileSync(path.join(root, 'composer.lock'), 'utf8'));
const packageLock = JSON.parse(fs.readFileSync(path.join(root, 'package-lock.json'), 'utf8'));
const artifact = {
  schemaVersion: 1,
  experiment: 'cross-process-isolation',
  level: 'http',
  protocol: {
    profile,
    iterations,
    scenarioCount,
    mutationRatios: ratios,
    strategies,
    scenarioShape: 'GET products + GET customer history + GET stock; mutating scenarios add POST order',
    sequenceContract: 'rollback increments are outside isolation; successful restorations reset sequences',
  },
  environment: {
    php: process.env.PHP_VERSION || execOutput('php', ['-r', 'echo PHP_VERSION;']),
    node: process.version,
    playwright: packageLock.packages?.['node_modules/@playwright/test']?.version || null,
    dependencies: Object.fromEntries(['lekoala/kaly-db', 'lekoala/kaly-tests', 'lekoala/kaly-mago', 'carthage-software/mago']
      .map((name) => [name, findComposerPackage(composerLock, name)]).filter(([, value]) => value)),
  },
  summaries,
  cells,
};
const outFile = path.join(root, out);
fs.mkdirSync(path.dirname(outFile), { recursive: true });
fs.writeFileSync(outFile, `${JSON.stringify(artifact, null, 2)}\n`);
console.log(`wrote ${out}`);

function round(value) {
  return Math.round((value + Number.EPSILON) * 1000) / 1000;
}

function findComposerPackage(lock, name) {
  for (const section of ['packages', 'packages-dev']) {
    const found = (lock[section] || []).find((entry) => entry.name === name);
    if (found) return { version: found.version, reference: found.source?.reference || 'unknown' };
  }
  return null;
}

function execOutput(command, args) {
  return execFileSync(command, args, { encoding: 'utf8' }).trim();
}
