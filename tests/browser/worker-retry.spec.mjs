import fs from 'node:fs';
import path from 'node:path';
import { test, expect } from './fixtures.mjs';

test.skip(process.env.HWXP_RETRY_PROBE !== '1', 'retry probe runs only through make test-cross-retry');

test('a retried scenario still receives a clean server-side world', async ({ request, server }) => {
  const marker = path.join(path.dirname(server.runtimeFile), `retry-probe.marker`);
  const state = await (await request.get(`${server.baseUrl}/control/state`)).json();
  expect(state.counts.orders).toBe(1);
  if (!fs.existsSync(marker)) {
    fs.writeFileSync(marker, 'first attempt\n');
    throw new Error('intentional first-attempt failure');
  }
  fs.rmSync(marker, { force: true });
});
