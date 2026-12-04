import { test, expect } from './support/race-fixture.js';
import { borrow, returnLoan } from './support/api-fixture.js';
import { snapshot, loanFor } from './support/assertions.js';

test.setTimeout(90000);

function verifyOverlap(overlap, rowCount) {
  expect(overlap.evidence(), 'Both real reads must arrive before either response is released').toMatchObject({
    expected: 2, arrived: 2, released: true, timedOut: false, aborted: false,
    upstreamStatuses: [200, 200], rowCounts: [rowCount, rowCount],
  });
}

test.describe('@integration @race genuinely overlapping PHP requests', () => {
  test('two borrowers cannot both take the last copy after reading available=1', async ({ apiFixture: api, overlap, raceHarness }) => {
    const other = await api.createFixture();
    const second = { ...other, bookId: api.fixture.bookId };
    const secondSession = await api.newClient({ origin: raceHarness.peerURL });
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { quantity: 1, available: 1 });
    overlap.arm('books', { id: `eq.${api.fixture.bookId}` });
    const results = await Promise.all([borrow(api.admin, api.fixture), borrow(secondSession, second)]);
    verifyOverlap(overlap, 1);
    expect(overlap.evidence().availableValues).toEqual([1, 1]);
    expect.soft(results.filter(result => result.body.success).length).toBe(1);
    const loans = await api.db.request('GET', 'transactions', { book_id: `eq.${api.fixture.bookId}`, select: 'id,type,status' });
    expect.soft(loans, 'Inventory must never be oversubscribed').toHaveLength(1);
    expect(await snapshot(api)).toMatchObject({ quantity: 1, available: 0 });
    const counts = (await snapshot(api)).activeCount + (await snapshot(api, second)).activeCount;
    expect(counts).toBe(1);
  });

  test('simultaneous borrows of different books cannot exceed max_borrow=1', async ({ apiFixture: api, overlap, raceHarness }) => {
    const other = await api.createFixture();
    const second = { ...api.fixture, bookId: other.bookId };
    const secondSession = await api.newClient({ origin: raceHarness.peerURL });
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { max_borrow: 1 });
    overlap.arm('transactions', { user_id: `eq.${api.fixture.borrowerId}`, status: 'eq.active', type: 'eq.borrow' });
    const results = await Promise.all([borrow(api.admin, api.fixture), borrow(secondSession, second)]);
    verifyOverlap(overlap, 0);
    expect.soft(results.filter(result => result.body.success).length, 'At most one request may consume the remaining borrowing slot').toBe(1);
    const loans = await api.db.request('GET', 'transactions', { user_id: `eq.${api.fixture.borrowerId}`, type: 'eq.borrow', status: 'eq.active', select: 'id' });
    expect.soft(loans).toHaveLength(1);
    expect((await snapshot(api)).activeCount).toBe(1);
  });

  test('two returns reading the same active loan create only one return record', async ({ apiFixture: api, overlap, raceHarness }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await loanFor(api);
    const secondSession = await api.newClient({ origin: raceHarness.peerURL });
    overlap.arm('transactions', { id: `eq.${loan.id}`, status: 'eq.active', type: 'eq.borrow' });
    const results = await Promise.all([returnLoan(api.admin, loan.id), returnLoan(secondSession, loan.id)]);
    verifyOverlap(overlap, 1);
    expect.soft(results.reduce((total, result) => total + (result.body.processed || 0), 0)).toBe(1);
    const state = await snapshot(api);
    expect(state).toMatchObject({ available: 2, activeCount: 0 });
    expect.soft(state.transactions).toHaveLength(2);
    expect(state.transactions.filter(row => row.type === 'return')).toHaveLength(1);
  });
});
