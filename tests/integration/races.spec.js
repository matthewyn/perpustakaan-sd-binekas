import { test, expect } from './support/race-fixture.js';
import { borrow, returnLoan } from './support/api-fixture.js';
import { snapshot, loanFor } from './support/assertions.js';

test.setTimeout(90000);

function verifyOverlap(overlap) {
  expect(overlap.evidence(), 'Both competing RPCs must be forwarded before either response completes').toMatchObject({
    expected: 2, arrived: 2, released: true, timedOut: false, aborted: false,
    started: 2, completed: 2, peakInFlight: 2, upstreamStatuses: [200, 200],
  });
}

async function concurrent(requests) {
  const settled = await Promise.allSettled(requests);
  const failures = settled.filter(result => result.status === 'rejected').map(result => result.reason);
  if (failures.length) throw new AggregateError(failures, 'Competing API requests failed');
  return settled.map(result => result.value);
}

test.describe('@integration @race genuinely overlapping PHP requests', () => {
  test('two borrowers cannot both take the last available copy', async ({ apiFixture: api, overlap, raceHarness }) => {
    const other = await api.createFixture();
    const second = { ...other, bookId: api.fixture.bookId };
    const secondSession = await api.newClient({ origin: raceHarness.peerURL });
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { quantity: 1, available: 1 });
    overlap.arm('library_borrow', { p_book_id: api.fixture.bookId });
    const results = await concurrent([borrow(api.admin, api.fixture), borrow(secondSession, second)]);
    verifyOverlap(overlap);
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
    overlap.arm('library_borrow', { p_user_id: api.fixture.borrowerId });
    const results = await concurrent([borrow(api.admin, api.fixture), borrow(secondSession, second)]);
    verifyOverlap(overlap);
    expect.soft(results.filter(result => result.body.success).length, 'At most one request may consume the remaining borrowing slot').toBe(1);
    const loans = await api.db.request('GET', 'transactions', { user_id: `eq.${api.fixture.borrowerId}`, type: 'eq.borrow', status: 'eq.active', select: 'id' });
    expect.soft(loans).toHaveLength(1);
    expect((await snapshot(api)).activeCount).toBe(1);
  });

  test('two competing returns of the same active loan create only one return record', async ({ apiFixture: api, overlap, raceHarness }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await loanFor(api);
    const secondSession = await api.newClient({ origin: raceHarness.peerURL });
    overlap.arm('library_return', { p_loan_id: loan.id });
    const results = await concurrent([returnLoan(api.admin, loan.id), returnLoan(secondSession, loan.id)]);
    verifyOverlap(overlap);
    expect.soft(results.reduce((total, result) => total + (result.body.processed || 0), 0)).toBe(1);
    const state = await snapshot(api);
    expect(state).toMatchObject({ available: 2, activeCount: 0 });
    expect.soft(state.transactions).toHaveLength(2);
    expect(state.transactions.filter(row => row.type === 'return')).toHaveLength(1);
  });

  test('simultaneous retries with the same key create one loan and replay its response', async ({ apiFixture: api, overlap, raceHarness }) => {
    const secondSession = await api.newClient({ origin: raceHarness.peerURL });
    const options = { headers: { 'Idempotency-Key': api.fixture.runId } };
    overlap.arm('library_borrow', { p_user_id: api.fixture.borrowerId });
    const results = await concurrent([borrow(api.admin, api.fixture, {}, options), borrow(secondSession, api.fixture, {}, options)]);
    verifyOverlap(overlap);
    expect(results.every(result => result.body.success)).toBe(true);
    expect(results[1].body).toEqual(results[0].body);
    const state = await snapshot(api);
    expect(state).toMatchObject({ available: 1, activeCount: 1 });
    expect(state.transactions).toHaveLength(1);
  });

  test('simultaneous different payloads with one key permit only the winning request', async ({ apiFixture: api, overlap, raceHarness }) => {
    const other = await api.createFixture();
    const second = { ...api.fixture, bookId: other.bookId };
    const secondSession = await api.newClient({ origin: raceHarness.peerURL });
    const options = { headers: { 'Idempotency-Key': api.fixture.runId } };
    overlap.arm('library_borrow', { p_user_id: api.fixture.borrowerId });
    const results = await concurrent([borrow(api.admin, api.fixture, {}, options), borrow(secondSession, second, {}, options)]);
    verifyOverlap(overlap);
    expect(results.filter(result => result.body.success).length).toBe(1);
    expect(results.filter(result => result.body.code === 'idempotency_conflict').length).toBe(1);
    const states = [await snapshot(api), await snapshot(api, second)];
    expect(states.map(state => state.activeCount)).toEqual([1, 1]);
    expect(states.flatMap(state => state.transactions)).toHaveLength(1);
  });
});
