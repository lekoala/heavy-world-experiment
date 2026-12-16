import { test, expect, independentProcessMutation, heldIndependentProcessMutation } from './fixtures.mjs';

async function state(request, server) {
  const response = await request.get(`${server.baseUrl}/control/state`);
  expect(response.ok()).toBeTruthy();
  return response.json();
}

async function ensureClean(request, server) {
  const response = await request.post(`${server.baseUrl}/control/ensure-clean`);
  expect(response.ok(), await response.text()).toBeTruthy();
  return response.json();
}

test('consecutive read-only scenario: catalogue, history and stock stay stable', async ({ request, server }) => {
  const before = await state(request, server);
  const [products, orders, stock] = await Promise.all([
    request.get(`${server.baseUrl}/api/products`),
    request.get(`${server.baseUrl}/api/customer-orders?customerId=1`),
    request.get(`${server.baseUrl}/api/stock?productId=1&warehouseId=1`),
  ]);
  expect(products.ok()).toBeTruthy();
  expect(orders.ok()).toBeTruthy();
  expect(stock.ok()).toBeTruthy();
  const after = await state(request, server);
  expect(after.counts).toEqual(before.counts);
});

test('consecutive read-only scenarios skip redundant restoration in E4', async ({ request, server }) => {
  test.skip(server.strategy !== 'e4', 'dirty tracking assertions are specific to E4');
  const before = await state(request, server);
  await ensureClean(request, server);
  await ensureClean(request, server);
  const after = await state(request, server);
  expect(after.metrics.dirtyChecks - before.metrics.dirtyChecks).toBe(2);
  expect(after.metrics.skippedRestorations - before.metrics.skippedRestorations).toBe(2);
  expect(after.metrics.restorations).toBe(before.metrics.restorations);
});

test('successful mutation is visible before cleanup', async ({ request, server }) => {
  const response = await request.post(`${server.baseUrl}/api/orders`, {
    data: { customerId: 1, productId: 1, warehouseId: 1, quantity: 1 },
  });
  expect(response.ok(), await response.text()).toBeTruthy();
  const result = await state(request, server);
  expect(result.counts.orders).toBe(2);
  if (result.dirty !== null) expect(result.dirty).toBe(true);
});

test('mutation is isolated from the following read scenario', async ({ request, server }) => {
  const result = await state(request, server);
  expect(result.counts.orders).toBe(1);
  expect(result.counts.order_lines).toBe(1);
  if (result.dirty !== null) expect(result.dirty).toBe(false);
});

test('multiple HTTP requests can compose one scenario', async ({ request, server }) => {
  const created = await request.post(`${server.baseUrl}/api/orders`, { data: { quantity: 1 } });
  expect(created.ok()).toBeTruthy();
  const body = await created.json();
  const cancelled = await request.post(`${server.baseUrl}/api/orders/cancel`, { data: { orderId: body.orderId } });
  expect(cancelled.ok(), await cancelled.text()).toBeTruthy();
  const history = await request.get(`${server.baseUrl}/api/customer-orders?customerId=1`);
  const payload = await history.json();
  expect(payload.orders.some((order) => order.reference === body.reference)).toBeTruthy();
});

test('mutation through an independent connection is tracked and removed', async ({ request, server }) => {
  const mutation = await request.post(`${server.baseUrl}/api/independent-mutation`);
  expect(mutation.ok(), await mutation.text()).toBeTruthy();
  expect((await state(request, server)).counts.orders).toBe(2);
  await ensureClean(request, server);
  expect((await state(request, server)).counts.orders).toBe(1);
});

test('a mutation performed by GET is still database-visible dirty work', async ({ request, server }) => {
  const mutation = await request.get(`${server.baseUrl}/api/get-mutation`);
  expect(mutation.ok(), await mutation.text()).toBeTruthy();
  const result = await state(request, server);
  expect(result.counts.customers).toBe(2);
  if (result.dirty !== null) expect(result.dirty).toBe(true);
});

test('GET mutation is absent from the following scenario', async ({ request, server }) => {
  const result = await state(request, server);
  expect(result.counts.customers).toBe(1);
  if (result.dirty !== null) expect(result.dirty).toBe(false);
});

test('rollback preserves rows while PostgreSQL sequence state follows the declared contract', async ({ request, server }) => {
  const before = await state(request, server);
  const response = await request.post(`${server.baseUrl}/api/failing-transaction`);
  expect(response.ok(), await response.text()).toBeTruthy();
  const probe = await response.json();
  expect(probe.customers).toBe(before.counts.customers);
  expect(probe.customerSequenceAfter).toBeGreaterThan(probe.customerSequenceBefore);
  expect(probe.contract).toContain('outside-isolation');
});

test('a simulated failed scenario after committed mutations does not contaminate the next one', async ({ request, server }) => {
  const response = await request.post(`${server.baseUrl}/api/orders`, { data: { quantity: 1 } });
  expect(response.ok()).toBeTruthy();
  await expect(async () => {
    throw new Error('simulated scenario failure');
  }).rejects.toThrow('simulated scenario failure');
});

test('the scenario after a failure starts from the reference world', async ({ request, server }) => {
  expect((await state(request, server)).counts.orders).toBe(1);
});

test('failed restoration is atomic and a later restoration recovers explicitly', async ({ request, server }) => {
  test.skip(!['e2', 'e4'].includes(server.strategy), 'failed restoration probe requires reference tables');
  const mutation = await request.post(`${server.baseUrl}/api/independent-mutation`);
  expect(mutation.ok()).toBeTruthy();
  const failed = await request.post(`${server.baseUrl}/control/fail-restoration`);
  expect(failed.status()).toBe(500);
  const recovered = await ensureClean(request, server);
  expect(recovered.restored).toBe(true);
  expect((await state(request, server)).counts.orders).toBe(1);
});

test('late or concurrent writers are dirty evidence rather than silent contamination', async ({ request, server }) => {
  const write = independentProcessMutation(server);
  const read = request.get(`${server.baseUrl}/api/products`);
  const [writeResult, readResponse] = await Promise.all([write, read]);
  expect(writeResult.stdout).toContain('orderId');
  expect(readResponse.ok()).toBeTruthy();
  const result = await state(request, server);
  if (result.dirty !== null) expect(result.dirty).toBe(true);
});

test('a writer overlapping restoration cannot be silently cleared as clean', async ({ request, server }) => {
  test.skip(!['e2', 'e4'].includes(server.strategy), 'restoration locking is specific to reference-table strategies');
  const before = await state(request, server);
  const write = heldIndependentProcessMutation(server, 500);
  await write.started;
  const cleaning = ensureClean(request, server);
  const [writeResult, cleaned] = await Promise.all([write.done, cleaning]);
  expect(writeResult.stdout).toContain('customerId');
  expect(cleaned.restored).toBe(true);
  const after = await state(request, server);
  expect(after.counts).toEqual(before.counts);
  if (after.dirty !== null) expect(after.dirty).toBe(false);
});

test('the scenario after a concurrent writer starts clean', async ({ request, server }) => {
  expect((await state(request, server)).counts.orders).toBe(1);
});

test('the mutable perimeter and reference protection objects are explicit', async ({ request, server }) => {
  const response = await request.get(`${server.baseUrl}/control/perimeter`);
  expect(response.ok()).toBeTruthy();
  const perimeter = await response.json();
  expect(perimeter.mutable).toContain('orders');
  expect(perimeter.reference).toContain('ref_orders');
  if (!['e1'].includes(server.strategy)) {
    expect(perimeter.actualTables).toContain('world_dirty');
  }
});

test('browser-driven order creation and cancellation use isolated contexts', async ({ page, request, server }) => {
  await page.goto(`${server.baseUrl}/`);
  await expect(page.getByRole('heading', { name: 'Heavy World' })).toBeVisible();
  await page.getByRole('button', { name: 'Create order' }).click();
  await expect(page.locator('body')).toContainText('orderId');
  expect((await state(request, server)).counts.orders).toBe(2);
  await ensureClean(request, server);
  await page.goto(`${server.baseUrl}/api/customer-orders?customerId=1`);
  await expect(page.locator('body')).toContainText('hw-order-000000');
});
