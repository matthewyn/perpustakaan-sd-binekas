import { test, expect, borrow, returnLoan, postJson, RETURN_PATH } from './support/api-fixture.js';
import { snapshot, loanFor, rejectedWithoutMutation } from './support/assertions.js';

test.setTimeout(90000);

test.describe('@integration return batches and malformed payloads', () => {
  test('returns two books in one batch and restores each inventory independently', async ({ apiFixture: api }) => {
    const other = await api.createFixture();
    const second = { ...api.fixture, bookId: other.bookId };
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    expect((await borrow(api.admin, second)).body.success).toBe(true);
    const loans = [await loanFor(api), await loanFor(api, second)];
    const result = await postJson(api.admin, RETURN_PATH, { selectedLoans: JSON.stringify(loans.map(loan => ({ loanId: loan.id, status: 'baik' }))) });
    expect(result.body).toMatchObject({ success: true, processed: 2, errors: [] });
    for (const fixture of [api.fixture, second]) {
      const state = await snapshot(api, fixture);
      expect(state).toMatchObject({ available: 2, activeCount: 0 });
      expect(state.transactions).toHaveLength(2);
      expect(state.transactions.every(t => t.status === 'completed')).toBe(true);
    }
  });

  for (const array of [false, true]) {
    test(`supports the legacy loan_id ${array ? 'array' : 'scalar'} payload`, async ({ apiFixture: api }) => {
      expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
      const loan = await loanFor(api);
      const form = array ? { 'loan_id[]': String(loan.id) } : { loan_id: String(loan.id) };
      expect((await postJson(api.admin, RETURN_PATH, form)).body).toMatchObject({ processed: 1, errors: [] });
      expect(await snapshot(api)).toMatchObject({ available: 2, activeCount: 0 });
    });
  }

  for (const condition of ['rusak', 'hilang']) {
    test(`records the supported ${condition} condition without leaving an active loan`, async ({ apiFixture: api }) => {
      expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
      const loan = await loanFor(api);
      expect((await postJson(api.admin, RETURN_PATH, { selectedLoans: JSON.stringify([{ loanId: loan.id, status: condition }]) })).body.processed).toBe(1);
      const state = await snapshot(api);
      expect(state.activeCount).toBe(0);
      expect(state.transactions).toHaveLength(2);
      expect(state.transactions.find(t => t.type === 'return')).toMatchObject({ status: 'completed', book_condition: condition });
      // Lost/damaged stock disposition needs a separate business contract; assert bounds only.
      expect(state.available).toBeGreaterThanOrEqual(0);
      expect(state.available).toBeLessThanOrEqual(state.quantity);
    });
  }

  test('deduplicates a loan repeated within the same return batch', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await loanFor(api);
    const result = await postJson(api.admin, RETURN_PATH, { selectedLoans: JSON.stringify([{ loanId: loan.id }, { loanId: loan.id }]) });
    expect(result.body.processed).toBe(1);
    const state = await snapshot(api);
    expect(state).toMatchObject({ available: 2, activeCount: 0 });
    expect(state.transactions.filter(t => t.type === 'return')).toHaveLength(1);
    expect(state.transactions).toHaveLength(2);
  });

  for (const validFirst of [true, false]) {
    test(`reports partial results for mixed valid/invalid IDs (${validFirst ? 'valid first' : 'invalid first'})`, async ({ apiFixture: api }) => {
      expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
      const loan = await loanFor(api);
      const selection = [{ loanId: loan.id }, { loanId: 'not-a-loan-id' }];
      if (!validFirst) selection.reverse();
      const result = await postJson(api.admin, RETURN_PATH, { selectedLoans: JSON.stringify(selection) });
      expect(result.body.processed).toBe(1);
      expect(result.body.errors).toHaveLength(1);
      const state = await snapshot(api);
      expect(state).toMatchObject({ available: 2, activeCount: 0 });
      expect(state.transactions).toHaveLength(2);
    });
  }

  for (const [label, selection] of [
    ['broken JSON', '{'], ['JSON null', 'null'], ['JSON string', '"text"'],
    ['number item', '[1]'], ['null item', '[null]'], ['object used as a loan ID', '[{"loanId":{"value":1}}]'],
  ]) {
    test(`rejects ${label} with a JSON error and no mutation`, async ({ apiFixture: api }) => {
      expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
      await rejectedWithoutMutation(api, RETURN_PATH, { selectedLoans: selection }, await snapshot(api));
    });
  }

  for (const [label, condition] of [['unknown condition', 'invalid'], ['empty condition', ''], ['array condition', ['baik']]]) {
    test(`rejects ${label} without closing the loan`, async ({ apiFixture: api }) => {
      expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
      const loan = await loanFor(api);
      await rejectedWithoutMutation(api, RETURN_PATH, {
        selectedLoans: JSON.stringify([{ loanId: loan.id, status: condition }]),
      }, await snapshot(api));
    });
  }

  test('defaults an omitted condition to baik', async ({ apiFixture: api }) => {
    expect((await borrow(api.admin, api.fixture)).body.success).toBe(true);
    const loan = await loanFor(api);
    expect((await postJson(api.admin, RETURN_PATH, { selectedLoans: JSON.stringify([{ loanId: loan.id }]) })).body.processed).toBe(1);
    expect((await snapshot(api)).transactions.find(t => t.type === 'return').book_condition).toBe('baik');
  });

  test('uses the stored loan identity rather than forged return user/book/operator fields', async ({ apiFixture: api }) => {
    const unrelated = await api.createFixture();
    const unrelatedBefore = await snapshot(api, unrelated);
    expect((await borrow(api.admin, api.fixture, { pic_id: String(unrelated.borrowerId) })).body.success).toBe(true);
    const loan = await loanFor(api);
    expect(loan.pic_id).not.toBe(unrelated.borrowerId);
    const result = await postJson(api.admin, RETURN_PATH, {
      selectedLoans: JSON.stringify([{ loanId: loan.id, userId: unrelated.borrowerId, bookId: unrelated.bookId }]),
      pic_id: String(unrelated.borrowerId), completed_by_id: String(unrelated.borrowerId),
    });
    expect(result.body.processed).toBe(1);
    expect((await snapshot(api)).transactions.find(t => t.type === 'return').completed_by_id).toBe(loan.pic_id);
    expect(await snapshot(api, unrelated)).toEqual(unrelatedBefore);
  });
});
