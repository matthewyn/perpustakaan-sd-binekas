import { test, expect, borrow, returnLoan, postJson, BORROW_PATH, RETURN_PATH } from './support/api-fixture.js';

test.setTimeout(90000);

async function activeLoan(api) {
  const state = await api.db.snapshot(api.fixture);
  expect(state.transactions).toHaveLength(1);
  expect(state.transactions[0]).toMatchObject({ type: 'borrow', status: 'active' });
  return state.transactions[0];
}

async function expectUnchanged(api, before) {
  await expect.poll(() => api.db.snapshot(api.fixture), {
    message: 'Rejected requests must preserve inventory, borrower counts, and transaction records',
    timeout: 5000,
  }).toEqual(before);
}

async function assertAccessDenied(client, path, form, api, before, expectedStatus = 401) {
  const response = await client.post(path, { form, maxRedirects: 0 });
  const responseText = await response.text();
  await test.info().attach('Access-control response', {
    body: JSON.stringify({ status: response.status(), response: responseText }, null, 2),
    contentType: 'application/json',
  });
  // Soft assertions retain evidence of both an incorrect response and any mutation.
  expect.soft(response.status(), 'Missing sessions require 401; forbidden roles require 403').toBe(expectedStatus);
  expect.soft(response.headers()['content-type']).toContain('application/json');
  let body;
  try { body = JSON.parse(responseText); } catch { /* Failed JSON is reported by the assertion below. */ }
  expect.soft(body, 'Access denials must include the API error envelope').toMatchObject({
    success: false, message: expect.any(String),
  });
  await expect.soft.poll(() => api.db.snapshot(api.fixture), {
    message: 'Forbidden requests must not change persisted state', timeout: 5000,
  }).toEqual(before);
}

test.describe('@integration library borrowing API', () => {
  test('persists a borrow/return lifecycle and refreshes authenticated history', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture, { tanggal: '2026-12-28' })).body.success).toBe(true);
    await expect.poll(() => api.db.snapshot(api.fixture)).toMatchObject({ available: 1, activeCount: 1 });
    const loan = await activeLoan(api);
    expect(loan.due_date).toBe('2027-01-04');
    expect(loan.pic_id).not.toBeNull();

    const activeHistory = await api.admin.get('/transaction/borrowings');
    expect(activeHistory.ok()).toBe(true);
    expect((await activeHistory.json()).borrowings).toContainEqual(expect.objectContaining({ id: loan.id, status: 'active' }));
    expect((await returnLoan(api.admin, loan.id)).body).toMatchObject({ success: true, processed: 1, errors: [] });
    await expect.poll(() => api.db.snapshot(api.fixture)).toMatchObject({ available: 2, activeCount: 0 });
    const after = await api.db.snapshot(api.fixture);
    expect(after.transactions).toHaveLength(2);
    expect(after.transactions.find(t => t.id === loan.id)).toMatchObject({ status: 'completed', completed_by_id: loan.pic_id });
    expect(after.transactions.find(t => t.type === 'return')).toMatchObject({ status: 'completed', book_condition: 'baik', completed_by_id: loan.pic_id });
    const refreshed = await api.admin.get('/transaction/borrowings');
    expect((await refreshed.json()).borrowings.some(t => t.id === loan.id)).toBe(false);
    const returned = await api.admin.get('/transaction/returns-all', { params: { all: '1' } });
    expect((await returned.json()).returns).toContainEqual(expect.objectContaining({ user_id: api.fixture.borrowerId, book_id: api.fixture.bookId, status: 'completed' }));
  });

  test('uses a one-day due date across the year boundary', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { is_one_day_book: true });
    expect((await borrow(api.admin, api.fixture, { tanggal: '2026-12-31' })).body.success).toBe(true);
    expect((await activeLoan(api)).due_date).toBe('2027-01-01');
    await expect.poll(() => api.db.snapshot(api.fixture)).toMatchObject({ available: 1, activeCount: 1 });
  });

  test('rejects an unavailable book without changing state', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { quantity: 0, available: 0 });
    const before = await api.db.snapshot(api.fixture);
    const result = await borrow(api.admin, api.fixture);
    expect(result.body.success).toBe(false);
    expect(result.body.message).toMatch(/stok/i);
    await expectUnchanged(api, before);
  });

  test('rejects borrowing beyond the borrower limit', async ({ apiFixture: api }) => {
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { max_borrow: 1 });
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const before = await api.db.snapshot(api.fixture);
    expect(before).toMatchObject({ available: 1, activeCount: 1 });
    const result = await borrow(api.admin, api.fixture);
    expect(result.body.success).toBe(false);
    expect(result.body.message).toMatch(/batas maksimal/i);
    await expectUnchanged(api, before);
  });

  test('does not duplicate returns or restore stock twice on replay', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await activeLoan(api);
    expect((await returnLoan(api.admin, loan.id)).body).toMatchObject({ processed: 1, errors: [] });
    const before = await api.db.snapshot(api.fixture);
    expect(before).toMatchObject({ available: 2, activeCount: 0 });
    expect(before.transactions).toHaveLength(2);
    const replay = await returnLoan(api.admin, loan.id);
    // The current API may use HTTP 200 / success:true with processed:0 and errors.
    expect(replay.body.success === false || (replay.body.processed === 0 && replay.body.errors?.length > 0)).toBe(true);
    await expectUnchanged(api, before);
  });

  for (const [label, user, book] of [
    ['missing borrower', '', 'fixture'],
    ['missing book', 'fixture', ''],
    ['invalid borrower ID', 'not-a-user-id', 'fixture'],
    ['invalid book ID', 'fixture', 'not-a-book-id'],
  ]) {
    test(`rejects ${label} without partial writes`, async ({ apiFixture: api }) => {
      const before = await api.db.snapshot(api.fixture);
      const result = await postJson(api.admin, BORROW_PATH, {
        user_id: user === 'fixture' ? String(api.fixture.borrowerId) : user,
        book_id: book === 'fixture' ? String(api.fixture.bookId) : book,
      });
      expect(result.body.success).toBe(false);
      expect(result.body.message).toEqual(expect.any(String));
      await expectUnchanged(api, before);
    });
  }

  for (const [label, form] of [
    ['empty return selection', { selectedLoans: '[]' }],
    ['invalid loan ID', { selectedLoans: JSON.stringify([{ loanId: 'not-a-loan-id', status: 'baik' }]) }],
  ]) {
    test(`rejects ${label} without changing an existing loan`, async ({ apiFixture: api }) => {
      expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
      const before = await api.db.snapshot(api.fixture);
      const result = await postJson(api.admin, RETURN_PATH, form);
      expect(result.body.success === false || (result.body.processed === 0 && result.body.errors?.length > 0)).toBe(true);
      await expectUnchanged(api, before);
    });
  }

  test('allows only one of two competing requests to borrow the last copy', async ({ apiFixture: api }) => {
    const other = await api.createFixture();
    const otherSession = await api.newClient();
    await api.db.request('PATCH', 'books', { id: `eq.${api.fixture.bookId}` }, { quantity: 1, available: 1 });
    // Independent sessions avoid serializing the requests on the PHP session lock.
    const results = await Promise.all([
      borrow(api.admin, api.fixture),
      borrow(otherSession, { ...other, bookId: api.fixture.bookId }),
    ]);
    expect(results.filter(result => result.body.success === true)).toHaveLength(1);
    expect(results.filter(result => result.body.success === false)).toHaveLength(1);
    const [first, second] = await Promise.all([
      api.db.snapshot(api.fixture), api.db.snapshot({ ...other, bookId: api.fixture.bookId }),
    ]);
    expect(first.available).toBe(0);
    expect(first.activeCount + second.activeCount).toBe(1);
    const loans = await api.db.request('GET', 'transactions', { book_id: `eq.${api.fixture.bookId}`, select: 'id,type,status,user_id' });
    expect(loans).toHaveLength(1);
    expect(loans[0]).toMatchObject({ type: 'borrow', status: 'active' });
    expect([api.fixture.borrowerId, other.borrowerId]).toContain(loans[0].user_id);
  });

  test('denies unauthenticated borrowing without mutation', async ({ apiFixture: api }) => {
    const anonymous = await api.newClient({ authenticated: false });
    const before = await api.db.snapshot(api.fixture);
    await assertAccessDenied(anonymous, BORROW_PATH, {
      user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId),
    }, api, before);
  });

  test('denies unauthenticated returning without mutation', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await activeLoan(api);
    const before = await api.db.snapshot(api.fixture);
    const anonymous = await api.newClient({ authenticated: false });
    await assertAccessDenied(anonymous, RETURN_PATH, {
      selectedLoans: JSON.stringify([{ loanId: loan.id, status: 'baik' }]),
    }, api, before);
  });

  test('denies student access to the staff borrowing endpoint', async ({ apiFixture: api }) => {
    const student = await api.newClient({ username: 'qa', password: api.fixture.nisn });
    const before = await api.db.snapshot(api.fixture);
    await assertAccessDenied(student, BORROW_PATH, {
      user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId),
    }, api, before, 403);
  });

  test('denies student access to the staff returning endpoint', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await activeLoan(api);
    const before = await api.db.snapshot(api.fixture);
    const student = await api.newClient({ username: 'qa', password: api.fixture.nisn });
    await assertAccessDenied(student, RETURN_PATH, {
      selectedLoans: JSON.stringify([{ loanId: loan.id, status: 'baik' }]),
    }, api, before, 403);
  });

  for (const operation of ['borrow', 'return']) {
    test(`denies ${operation} after the operator logs out`, async ({ apiFixture: api }) => {
      let loan;
      if (operation === 'return') {
        expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
        loan = await activeLoan(api);
      }
      const before = await api.db.snapshot(api.fixture);
      const loggedOut = await api.admin.get('/logout', { maxRedirects: 0 });
      expect([302, 303]).toContain(loggedOut.status());
      await assertAccessDenied(api.admin, operation === 'borrow' ? BORROW_PATH : RETURN_PATH,
        operation === 'borrow'
          ? { user_id: String(api.fixture.borrowerId), book_id: String(api.fixture.bookId) }
          : { selectedLoans: JSON.stringify([{ loanId: loan.id, status: 'baik' }]) },
        api, before);
    });
  }

  test('allows an authenticated guru to borrow and return a book', async ({ apiFixture: api }) => {
    // Keep the synthetic staff account consistent with the normalized role tables.
    await api.db.request('DELETE', 'students', { user_id: `eq.${api.fixture.borrowerId}` });
    await api.db.request('POST', 'teachers', {}, {
      user_id: api.fixture.borrowerId, nip: api.fixture.nisn.slice(0, 7),
      jabatan: 'Guru QA', class_id: api.fixture.classId,
    });
    await api.db.request('PATCH', 'users', { id: `eq.${api.fixture.borrowerId}` }, { role: 'guru' });
    const staff = await api.newClient({ username: 'qa', password: api.fixture.nisn });
    expect((await borrow(staff, api.fixture)).body.success).toBe(true);
    const loan = await activeLoan(api);
    expect(loan.pic_id).toBe(api.fixture.borrowerId);
    expect((await returnLoan(staff, loan.id)).body).toMatchObject({ success: true, processed: 1, errors: [] });
    await expect.poll(() => api.db.snapshot(api.fixture)).toMatchObject({ available: 2, activeCount: 0 });
    const after = await api.db.snapshot(api.fixture);
    expect(after.transactions).toHaveLength(2);
    expect(after.transactions.every(t => t.status === 'completed' && t.completed_by_id === api.fixture.borrowerId)).toBe(true);
  });
});
