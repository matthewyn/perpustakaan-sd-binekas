import { test, expect, borrow, returnLoan, BORROW_PATH } from './support/api-fixture.js';
import { snapshot, loanFor, rejectedWithoutMutation } from './support/assertions.js';

test.setTimeout(90000);

test.describe('@integration boundary values and borrower state', () => {
  test('consumes the last available copy and makes it borrowable again after return', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { quantity: 1, available: 1 });
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    expect(await snapshot(api)).toMatchObject({ available: 0, activeCount: 1 });
    const loan = await loanFor(api);
    await rejectedWithoutMutation(api, BORROW_PATH, {
      user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId),
    }, await snapshot(api));
    expect((await returnLoan(api.admin, loan.id)).body.processed).toBe(1);
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const after = await snapshot(api);
    expect(after).toMatchObject({ available: 0, activeCount: 1 });
    expect(after.transactions).toHaveLength(3);
    expect(after.transactions.filter(t => t.type === 'borrow' && t.status === 'active')).toHaveLength(1);
  });

  test('max_borrow=0 rejects the first loan despite available stock', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { max_borrow: 0 });
    await rejectedWithoutMutation(api, BORROW_PATH, {
      user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId),
    }, await snapshot(api));
  });

  test('accepts the tenth loan at the supported upper limit and rejects the eleventh', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { max_borrow: 10 });
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { quantity: 11, available: 11 });
    await api.db.request('POST', 'transactions', {}, Array.from({ length: 9 }, () => ({
      user_id: api.fixture.borrowerId, book_id: api.fixture.bookId,
      type: 'borrow', status: 'active', tanggal: '2026-12-01', due_date: '2026-12-08',
      transaction_location: 'perpustakaan',
    })));
    expect(await snapshot(api)).toMatchObject({ available: 2, activeCount: 9 });
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const atLimit = await snapshot(api);
    expect(atLimit).toMatchObject({ available: 1, activeCount: 10 });
    expect(atLimit.transactions).toHaveLength(10);
    await rejectedWithoutMutation(api, BORROW_PATH, {
      user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId),
    }, atLimit);
  });

  test('one borrower reaching their limit does not block another borrower', async ({ apiFixture: api }) => {
    const other = await api.createFixture();
    const second = { ...other, bookId: api.fixture.bookId };
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { max_borrow: 1 });
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    expect((await borrow(api.admin, second)).body.success).toBe(true);
    expect(await snapshot(api)).toMatchObject({ available: 0, activeCount: 1 });
    expect(await snapshot(api, second)).toMatchObject({ available: 0, activeCount: 1 });
  });

  test('rejects a hidden test-data book through the normal borrowing endpoint', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { is_test_data: true });
    await rejectedWithoutMutation(api, BORROW_PATH, {
      user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId),
    }, await snapshot(api));
  });

  test('rejects a soft-deleted borrower even when its ID is supplied directly', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { is_active: false });
    await rejectedWithoutMutation(api, BORROW_PATH, {
      user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId),
    }, await snapshot(api));
  });

  test('a return preserves a frozen trust score while completing the existing loan', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await loanFor(api);
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { is_freezed: true, trust_score: 123.45 });
    expect((await returnLoan(api.admin, loan.id)).body.processed).toBe(1);
    const [borrower] = await api.db.request('GET', 'users', { id: `eq.${api.fixture.borrowerId}`, select: 'trust_score,is_freezed' });
    expect(borrower).toMatchObject({ is_freezed: true, trust_score: 123.45 });
    expect(await snapshot(api)).toMatchObject({ available: 2, activeCount: 0 });
  });

  test('an empty date defaults to the current application date in UTC', async ({ apiFixture: api }) => {
    const before = new Date().toISOString().slice(0, 10);
    expect((await borrow(api.admin, api.fixture, { tanggal: '' })).body.success).toBe(true);
    const after = new Date().toISOString().slice(0, 10);
    expect([before, after]).toContain((await loanFor(api)).tanggal);
  });

  for (const [label, oneDay, date, due] of [
    ['one-day leap day', true, '2024-02-28', '2024-02-29'],
    ['one-day non-leap month end', true, '2025-02-28', '2025-03-01'],
    ['ordinary loan across leap month end', false, '2024-02-27', '2024-03-05'],
  ]) {
    test(`calculates ${label}`, async ({ apiFixture: api }) => {
      await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { is_one_day_book: oneDay });
      expect((await borrow(api.admin, api.fixture, { tanggal: date })).body.success).toBe(true);
      expect((await loanFor(api)).due_date).toBe(due);
    });
  }

  for (const date of ['not-a-date', '2026-02-30', '2026-13-01']) {
    test(`rejects invalid calendar date ${date}`, async ({ apiFixture: api }) => {
      await rejectedWithoutMutation(api, BORROW_PATH, {
        user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId), tanggal: date,
      }, await snapshot(api));
    });
  }

  for (const field of ['user_id', 'book_id']) {
    for (const [label, value] of [['zero', '0'], ['negative', '-1'], ['fractional', '1.5'], ['bigint overflow', '9223372036854775808']]) {
      test(`rejects ${field} at the ${label} boundary`, async ({ apiFixture: api }) => {
        await rejectedWithoutMutation(api, BORROW_PATH, {
          user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId), [field]: value,
        }, await snapshot(api));
      });
    }
  }
});
