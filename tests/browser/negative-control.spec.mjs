import { test, expect } from './fixtures.mjs';

test.describe.configure({ mode: 'serial' });

test.skip(process.env.HWXP_STRATEGY !== 'e5', 'negative control evidence runs only with HWXP_STRATEGY=e5');

test('E5 committed mutation remains visible in the shared world', async ({ request, server }) => {
  const response = await request.post(`${server.baseUrl}/api/orders`, { data: { quantity: 1 } });
  expect(response.ok(), await response.text()).toBeTruthy();
  const state = await (await request.get(`${server.baseUrl}/control/state`)).json();
  expect(state.counts.orders).toBe(2);
});

test('E5 negative control: the next scenario is contaminated', async ({ request, server }) => {
  const state = await (await request.get(`${server.baseUrl}/control/state`)).json();
  expect(state.counts.orders).toBe(2);
});
