import { test, expect, borrow, returnLoan, postJson, RETURN_PATH } from './support/api-fixture.js';
import { snapshot, loanFor } from './support/assertions.js';

test.setTimeout(90000);

test.describe('@integration explicit request idempotency', () => {
  test('replaying a borrow with the same Idempotency-Key creates only one loan', async ({ apiFixture: api }) => {
    const options = { headers: { 'Idempotency-Key': api.fixture.runId } };
    expect((await borrow(api.admin, api.fixture, {}, options)).body.success).toBe(true);
    const before = await snapshot(api);
    await borrow(api.admin, api.fixture, {}, options);
    // This is a desired retry-safety contract; current endpoints do not implement it.
    await expect.poll(() => snapshot(api), { message: 'Same-key retry must not create a second loan' }).toEqual(before);
  });

  test('reusing a key for a different book is rejected without changing either loan set', async ({ apiFixture: api }) => {
    const other = await api.createFixture();
    const second = { ...api.fixture, bookId: other.bookId };
    const options = { headers: { 'Idempotency-Key': api.fixture.runId } };
    expect((await borrow(api.admin, api.fixture, {}, options)).body.success).toBe(true);
    const before = [await snapshot(api), await snapshot(api, second)];
    const result = await borrow(api.admin, second, {}, options);
    expect.soft(result.body.success, 'A key must be bound to its original request payload').toBe(false);
    expect(await snapshot(api)).toEqual(before[0]);
    expect(await snapshot(api, second)).toEqual(before[1]);
  });

  test('different keys permit two intentional borrows of the same book', async ({ apiFixture: api }) => {
    for (const suffix of ['first', 'second']) {
      expect((await borrow(api.admin, api.fixture, {}, { headers: { 'Idempotency-Key': `${api.fixture.runId}-${suffix}` } })).body.success).toBe(true);
    }
    const after = await snapshot(api);
    expect(after).toMatchObject({ available: 0, activeCount: 2 });
    expect(after.transactions.filter(t => t.type === 'borrow')).toHaveLength(2);
  });

  test('replaying the same keyed return preserves the completed state', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await loanFor(api);
    const form = { selectedLoans: JSON.stringify([{ loanId: loan.id, status: 'baik' }]) };
    const options = { headers: { 'Idempotency-Key': api.fixture.runId } };
    expect((await postJson(api.admin, RETURN_PATH, form, options)).body.processed).toBe(1);
    const before = await snapshot(api);
    await postJson(api.admin, RETURN_PATH, form, options);
    expect(await snapshot(api)).toEqual(before);
  });

  test('a new request after returning a book can create a new active loan', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture, {}, { headers: { 'Idempotency-Key': `${api.fixture.runId}-first` } })).body.success).toBe(true);
    expect((await returnLoan(api.admin, (await loanFor(api)).id)).body.processed).toBe(1);
    expect((await borrow(api.admin, api.fixture, {}, { headers: { 'Idempotency-Key': `${api.fixture.runId}-next` } })).body.success).toBe(true);
    const state = await snapshot(api);
    expect(state).toMatchObject({ available: 1, activeCount: 1 });
    expect(state.transactions).toHaveLength(3);
  });
});
