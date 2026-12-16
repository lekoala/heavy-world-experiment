#!/usr/bin/env node
import { ensureClean, runScenario, startWorld, state } from '../benchmarks/cross-process/harness.mjs';

const run = `order${Math.random().toString(36).slice(2, 8)}`;
const world = await startWorld({ strategy: 'e4', profile: 'probe', run });
const failures = [];

async function expectReference(label) {
  const result = await state(world.baseUrl);
  if (result.counts.orders !== 1 || result.counts.customers !== 1) {
    failures.push(`${label}: expected reference counts, got orders=${result.counts.orders} customers=${result.counts.customers}`);
  }
}

async function scenario(label, mutating) {
  await ensureClean(world.baseUrl);
  await runScenario(world.baseUrl, mutating);
  if (!mutating) {
    await expectReference(label);
  }
}

try {
  for (const [pass, steps] of [
    ['forward', [false, true, false, true, false]],
    ['reordered', [true, false, false, true, false]],
  ]) {
    for (const [index, mutating] of steps.entries()) {
      await scenario(`${pass}[${index}]`, mutating);
    }
  }
} finally {
  await world.stop();
}

if (failures.length) {
  console.error(failures.join('\n'));
  process.exit(1);
}
console.log('Cross-process ordering probe passed');
