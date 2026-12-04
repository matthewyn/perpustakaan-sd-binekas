import { expect } from '@playwright/test';

export async function snapshot(api, fixture = api.fixture) {
  return api.db.snapshot(fixture);
}

export async function loanFor(api, fixture = api.fixture) {
  const state = await snapshot(api, fixture);
  const loans = state.transactions.filter(row => row.type === 'borrow' && row.status === 'active');
  expect(loans).toHaveLength(1);
  return loans[0];
}

export async function rejectedWithoutMutation(api, path, form, before, fixture = api.fixture) {
  const response = await api.admin.post(path, { form, maxRedirects: 0 });
  expect.soft(response.status(), 'Invalid input must not cause a server error').toBeLessThan(500);
  expect.soft(response.headers()['content-type'], 'Invalid input must receive a JSON response').toContain('application/json');
  let body;
  try { body = await response.json(); } catch { /* Preserve the state assertion if a server returned invalid JSON. */ }
  const rejected = body?.success === false || (body?.processed === 0 && Array.isArray(body.errors) && body.errors.length > 0);
  expect.soft(rejected, 'The API must explicitly reject the invalid operation').toBe(true);
  await expect.soft.poll(() => snapshot(api, fixture), {
    message: 'Rejected input must not mutate loans, inventory or borrower counts', timeout: 5000,
  }).toEqual(before);
  return body;
}
