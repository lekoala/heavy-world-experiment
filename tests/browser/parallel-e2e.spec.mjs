import { test as baseTest, expect } from './fixtures.mjs';
import fs from 'node:fs';
import nodePath from 'node:path';

// P6 — Parallel E2E. N independent scenarios of one preparation variant
// (B1 or B3), distributed over Playwright workers. Each worker owns an
// independent world (schema + server) through the shared fixture; optional
// latency injection goes through the P4 proxy. Per-scenario durations are
// written as JSON lines; per-worker database evidence (events file copy,
// world-init duration) is exported for the PHP aggregator.

const SCENARIOS = Number.parseInt(process.env.HWXP_P6_SCENARIOS || '12', 10);
const VARIANT = process.env.HWXP_P6_VARIANT || 'b1';
const OUT = process.env.HWXP_P6_OUT || 'benchmarks/results/parallel-e2e.jsonl';
const CUSTOMER_URL = '/ui/customer?id=1';

// Same neutralization as P5: restoration is explicit and measured.
const test = baseTest.extend({
  cleanWorld: [async ({ }, use) => {
    await use();
  }, { auto: true }],
  workerEvidence: [async ({ server }, use) => {
    await use();
    // Worker teardown: export the database-side evidence for the aggregator.
    const dir = nodePath.dirname(OUT);
    fs.mkdirSync(dir, { recursive: true });
    const eventsFile = server.runtimeFile.replace(/\.json$/, '.events.ndjson');
    if (fs.existsSync(eventsFile)) {
      fs.copyFileSync(eventsFile, nodePath.join(dir, `events-${server.run}.jsonl`));
    }
    fs.writeFileSync(nodePath.join(dir, `worker-${server.run}.json`), JSON.stringify({
      run: server.run,
      worldInitMs: server.worldInitMs,
      latencyMs: server.latencyMs,
    }) + '\n');
  }, { scope: 'worker', auto: true }],
});

test.describe.configure({ mode: 'parallel' });

function record(row) {
  fs.mkdirSync(nodePath.dirname(OUT), { recursive: true });
  fs.appendFileSync(OUT, JSON.stringify(row) + '\n');
}

async function runScenario(browser, request, server, index) {
  const total0 = performance.now();
  let context = null;
  const row = { scenario: index, variant: VARIANT, restorationMs: 0, navigationMs: 0, navigationCount: 0, preparationMs: 0, behaviorMs: 0, assertionMs: 0, totalMs: 0 };
  try {
    const t0 = performance.now();
    const response = await request.post(`${server.baseUrl}/control/ensure-clean`);
    // Surface the server's error payload on failure: without it a 400/500 is
    // undiagnosable — the error body IS the evidence.
    expect(response.ok(), `ensure-clean failed: ${await response.text()}`).toBeTruthy();
    row.restorationMs = performance.now() - t0;

    context = await browser.newContext();
    const page = await context.newPage();
    const nav = async (fn) => {
      const n0 = performance.now();
      const result = await fn();
      row.navigationMs += performance.now() - n0;
      row.navigationCount += 1;
      return result;
    };
    const submitForm = async (button) => {
      await nav(async () => {
        await button.click();
        await page.waitForLoadState('load');
      });
    };

    let reference = null;
    let behaviorStart = null;
    const assertVisible = async () => {
      const a0 = performance.now();
      await expect(page.locator('tbody tr', { hasText: reference }).first()).toBeVisible();
      row.assertionMs = performance.now() - a0;
    };
    const verifyInBrowser = async () => {
      behaviorStart = performance.now();
      await nav(() => page.goto(`${server.baseUrl}${CUSTOMER_URL}`));
      row.behaviorMs = performance.now() - behaviorStart;
      await assertVisible();
    };

    if (VARIANT === 'b1') {
      await nav(() => page.goto(`${server.baseUrl}/`));
      await nav(() => page.getByRole('link', { name: 'Customers' }).click());
      await nav(() => page.getByRole('link', { name: 'Customer 1' }).click());
      await submitForm(page.getByRole('button', { name: 'Create order' }));
      await expect(page.locator('body')).toContainText('orderId');
      reference = (await page.locator('body').textContent()).match(/"reference":\s*"([^"]+)"/)[1];
      // Same scenario as P5 B1: the screen under test is reached again
      // through the full click-through path, never by direct URL.
      await nav(() => page.goto(`${server.baseUrl}/`));
      await nav(() => page.getByRole('link', { name: 'Customers' }).click());
      behaviorStart = performance.now();
      await nav(() => page.getByRole('link', { name: 'Customer 1' }).click());
      row.behaviorMs = performance.now() - behaviorStart;
      await assertVisible();
    } else {
      const created = await request.post(`${server.baseUrl}/api/orders`, {
        data: { customerId: 1, productId: 1, warehouseId: 1, quantity: 1 },
      });
      expect(created.ok(), `order creation failed: ${await created.text()}`).toBeTruthy();
      reference = (await created.json()).reference;
      await verifyInBrowser();
    }
    row.preparationMs = behaviorStart !== null ? behaviorStart - total0 : 0;
  } finally {
    if (context) {
      try {
        await context.close();
      } catch (error) {
        if (!String(error).includes('Target page, context or browser has been closed')) {
          throw error;
        }
      }
    }
  }
  row.totalMs = performance.now() - total0;
  record(row);
}

for (let index = 0; index < SCENARIOS; index++) {
  test(`parallel scenario ${index}`, async ({ browser, request, server }) => {
    await runScenario(browser, request, server, index);
  });
}
