import { test as baseTest, expect } from './fixtures.mjs';
import fs from 'node:fs';
import nodePath from 'node:path';

// P5 — E2E preparation tax. One scenario objective, four preparation
// strategies: "a newly created order reference is visible in the customer's
// rendered order history". Phases are timed explicitly per repetition and
// written as JSON lines for the PHP aggregator.

// The shared fixture auto-restores the world once per test, outside any
// measurement. This experiment restores explicitly at the start of every
// repetition and times it, so the automatic restoration is neutralized here.
const test = baseTest.extend({
  cleanWorld: [async ({ }, use) => {
    await use();
  }, { auto: true }],
});

const REPS = Number.parseInt(process.env.HWXP_E2E_REPS || '5', 10);
const OUT = process.env.HWXP_E2E_PREP_OUT || 'benchmarks/results/e2e-preparation.jsonl';
const CUSTOMER_URL = '/ui/customer?id=1';

test.describe.configure({ mode: 'serial' });

function record(rep) {
  fs.mkdirSync(nodePath.dirname(OUT), { recursive: true });
  fs.appendFileSync(OUT, JSON.stringify(rep) + '\n');
}

async function ensureCleanNow(request, server) {
  const t0 = performance.now();
  const response = await request.post(`${server.baseUrl}/control/ensure-clean`);
  expect(response.ok()).toBeTruthy();
  return performance.now() - t0;
}

async function createOrderHttp(request, server) {
  const t0 = performance.now();
  const response = await request.post(`${server.baseUrl}/api/orders`, {
    data: { customerId: 1, productId: 1, warehouseId: 1, quantity: 1 },
  });
  expect(response.ok()).toBeTruthy();
  const body = await response.json();
  return { ms: performance.now() - t0, reference: body.reference };
}

async function runRep(browser, request, server, variant, repIndex) {
  const rep = {
    variant,
    rep: repIndex,
    restorationMs: 0,
    httpPreparationMs: 0,
    httpPreparationCount: 0,
    browserContextMs: 0,
    navigationMs: 0,
    navigationCount: 0,
    behaviorMs: 0,
    assertionMs: 0,
    cleanupMs: 0,
    totalMs: 0,
    // Everything spent before the behavior under test starts: restoration,
    // context creation, preparation requests and preparatory navigations.
    preparationMs: 0,
  };
  const total0 = performance.now();
  let context = null;

  try {
    // Required fixture preparation: identical restoration strategy across variants.
    rep.restorationMs = await ensureCleanNow(request, server);

    let reference = null;
    let page = null;
    const nav = async (fn) => {
      const t0 = performance.now();
      const result = await fn();
      rep.navigationMs += performance.now() - t0;
      rep.navigationCount += 1;
      return result;
    };
    // A form submission is a navigation too: click, then wait for the load.
    const submitForm = async (button) => {
      await nav(async () => {
        await button.click();
        await page.waitForLoadState('load');
      });
    };

    if (variant !== 'b4') {
      const t0 = performance.now();
      context = await browser.newContext();
      page = await context.newPage();
      rep.browserContextMs = performance.now() - t0;
    }

    let behaviorStart = null;
    const assertVisible = async () => {
      const t0 = performance.now();
      await expect(page.locator('tbody tr', { hasText: reference }).first()).toBeVisible();
      rep.assertionMs = performance.now() - t0;
    };
    const extractReference = async () => {
      await expect(page.locator('body')).toContainText('orderId');
      return (await page.locator('body').textContent()).match(/"reference":\s*"([^"]+)"/)[1];
    };
    const verifyInBrowser = async () => {
      // Behavior under test: the server-rendered history page must show the reference.
      behaviorStart = performance.now();
      await nav(() => page.goto(`${server.baseUrl}${CUSTOMER_URL}`));
      rep.behaviorMs = performance.now() - behaviorStart;
      await assertVisible();
    };

    if (variant === 'b1') {
      // Full navigation for everything: preconditions and the screen under test
      // are reached by clicking through the rendered application.
      await nav(() => page.goto(`${server.baseUrl}/`));
      await nav(() => page.getByRole('link', { name: 'Customers' }).click());
      await nav(() => page.getByRole('link', { name: 'Customer 1' }).click());
      await submitForm(page.getByRole('button', { name: 'Create order' }));
      reference = await extractReference();
      // Navigate back through the whole path to the screen under test.
      await nav(() => page.goto(`${server.baseUrl}/`));
      await nav(() => page.getByRole('link', { name: 'Customers' }).click());
      behaviorStart = performance.now();
      await nav(() => page.getByRole('link', { name: 'Customer 1' }).click());
      rep.behaviorMs = performance.now() - behaviorStart;
      await assertVisible();
    } else if (variant === 'b2') {
      // Direct navigation: same browser interactions, no click-through path.
      await nav(() => page.goto(`${server.baseUrl}${CUSTOMER_URL}`));
      await submitForm(page.getByRole('button', { name: 'Create order' }));
      reference = await extractReference();
      await verifyInBrowser();
    } else if (variant === 'b3') {
      // HTTP-based preparation; the browser only exercises the behavior under test.
      const created = await createOrderHttp(request, server);
      rep.httpPreparationMs = created.ms;
      rep.httpPreparationCount = 1;
      reference = created.reference;
      await verifyInBrowser();
    } else {
      // b4: HTTP-only verification. Proves the data is in the rendered HTML;
      // proves nothing about DOM behavior, JavaScript or interaction.
      const created = await createOrderHttp(request, server);
      rep.httpPreparationMs = created.ms;
      rep.httpPreparationCount = 1;
      reference = created.reference;
      behaviorStart = performance.now();
      const response = await request.get(`${server.baseUrl}${CUSTOMER_URL}`);
      rep.behaviorMs = performance.now() - behaviorStart;
      expect(response.ok()).toBeTruthy();
      const t0 = performance.now();
      expect(await response.text()).toContain(reference);
      rep.assertionMs = performance.now() - t0;
    }

    rep.preparationMs = behaviorStart !== null ? behaviorStart - total0 : 0;
  } finally {
    if (context) {
      const t0 = performance.now();
      await context.close();
      rep.cleanupMs = performance.now() - t0;
    }
  }
  rep.totalMs = performance.now() - total0;
  record(rep);
}

for (const variant of ['b1', 'b2', 'b3', 'b4']) {
  test(`preparation variant ${variant}`, async ({ browser, request, server }) => {
    for (let rep = 0; rep < REPS; rep++) {
      await runRep(browser, request, server, variant, rep);
    }
  });
}
