import { test, expect } from './support/loan-fixture.js';

test.setTimeout(90000);
test.use({ actionTimeout: 15000 });

test('@smoke borrower can borrow and return a book with persisted inventory', async ({ page, loanFixture }) => {
  const fixture = loanFixture;
  const snapshot = () => fixture.db.snapshot(fixture);
  const modal = page.locator('#exampleModal');
  let loanId;

  async function loadLoanPage(reload = false) {
    const studentsReady = page.waitForResponse(r =>
      r.request().method() === 'GET' && new URL(r.url()).pathname.endsWith('/user/list/murid')
    ).then(response => response.json());
    const loansReady = page.waitForResponse(r =>
      r.request().method() === 'GET' && new URL(r.url()).pathname.endsWith('/transaction/borrowings')
    ).then(response => response.json());
    if (reload) await page.reload();
    else await page.goto('/peminjaman-perpustakaan');
    const students = await studentsReady;
    expect(students.success).toBe(true);
    expect(students.users.some(user => user.id === fixture.borrowerId && user.nama === fixture.borrowerName)).toBe(true);
    expect((await loansReady).success).toBe(true);
  }

  async function showHistory(kind) {
    const isBorrow = kind === 'Borrowings';
    await page.locator(`[data-bs-target="#collapse${isBorrow ? 'Peminjaman' : 'Pengembalian'}Example"]`).click();
    await page.locator(isBorrow ? '#searchPeminjaman' : '#searchPengembalian').fill(fixture.bookTitle);
    return page.locator(`#tbody${kind} tr`).filter({ hasText: fixture.bookTitle });
  }

  await test.step('Start with an available book and no loans', async () => {
    expect(await snapshot()).toMatchObject({ available: 2, quantity: 2, activeCount: 0, transactions: [] });
    await loadLoanPage();
    await expect(page.locator('#peminjaman')).toBeVisible();
  });

  await test.step('Borrow through autocomplete and the normal form', async () => {
    await page.locator('#peminjaman').click();
    await expect(modal).toBeVisible();
    await expect(modal).toBeFocused();
    await modal.getByLabel('Cari Nama Siswa', { exact: true }).first().fill(fixture.borrowerName);
    await page.locator('.ui-autocomplete:visible .ui-menu-item').filter({ hasText: fixture.borrowerName }).click();
    await expect(page.locator('#selectedUserId')).toHaveValue(String(fixture.borrowerId));
    await modal.getByLabel('Cari Judul Buku', { exact: true }).fill(fixture.bookTitle);
    await page.locator('.ui-autocomplete:visible .ui-menu-item').filter({ hasText: fixture.bookTitle }).click();
    await expect(page.locator('#selectedBookId')).toHaveValue(String(fixture.bookId));

    const response = page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/peminjaman-perpustakaan/add'));
    const refreshedLoans = page.waitForResponse(r => r.request().method() === 'GET' && new URL(r.url()).pathname.endsWith('/transaction/borrowings')).then(r => r.json());
    await modal.locator('#submitForm').click();
    expect((await (await response).json()).success).toBe(true);
    expect((await refreshedLoans).borrowings.some(loan => loan.user_id === fixture.borrowerId && loan.book_id === fixture.bookId)).toBe(true);
    await expect(modal).toBeHidden();
    await expect(page.locator('#liveToast')).toContainText('Peminjaman berhasil ditambahkan!');
  });

  await test.step('Reload and verify the active loan and database effects', async () => {
    await loadLoanPage(true);
    const row = await showHistory('Borrowings');
    await expect(row).toHaveCount(1);
    await expect(row).toContainText(fixture.borrowerName);
    await expect(row).toHaveClass(/table-danger/);
    const state = await snapshot();
    expect(state).toMatchObject({ available: 1, activeCount: 1 });
    expect(state.transactions).toHaveLength(1);
    const [loan] = state.transactions;
    expect(loan).toMatchObject({ type: 'borrow', status: 'active' });
    expect(loan.pic_id).not.toBeNull();
    const due = new Date(`${loan.tanggal}T00:00:00Z`);
    due.setUTCDate(due.getUTCDate() + 7);
    expect(loan.due_date).toBe(due.toISOString().slice(0, 10));
    loanId = loan.id;
  });

  await test.step('Return this loan in good condition through the checklist', async () => {
    await page.locator('#pengembalian').click();
    await expect(modal).toBeFocused();
    await modal.locator('#searchSiswaReturn').fill(fixture.borrowerName);
    const group = modal.locator('.siswa-group').filter({ hasText: fixture.borrowerName });
    await expect(group).toContainText(fixture.bookTitle);
    await group.locator(`#return_${loanId}`).check();
    await group.locator(`#baik_${loanId}`).check();
    const response = page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/peminjaman-perpustakaan/return-multiple'));
    const refreshedLoans = page.waitForResponse(r => r.request().method() === 'GET' && new URL(r.url()).pathname.endsWith('/transaction/borrowings')).then(r => r.json());
    await modal.locator('#submitForm').click();
    expect(await (await response).json()).toMatchObject({ success: true, processed: 1, errors: [] });
    expect((await refreshedLoans).borrowings.some(loan => loan.id === loanId)).toBe(false);
    await expect(modal).toBeHidden();
    await expect(page.locator('#liveToast')).toContainText('Pengembalian berhasil ditambahkan!');
  });

  await test.step('Reload and verify completed history and restored inventory', async () => {
    await loadLoanPage(true);
    const borrowing = await showHistory('Borrowings');
    await expect(borrowing).toHaveCount(1);
    await expect(borrowing).not.toHaveClass(/table-danger/);
    const returned = await showHistory('Returns');
    await expect(returned).toHaveCount(1);
    await expect(returned).toContainText(fixture.borrowerName);
    const state = await snapshot();
    expect(state).toMatchObject({ available: 2, quantity: 2, activeCount: 0 });
    expect(state.transactions).toHaveLength(2);
    const loan = state.transactions.find(t => t.id === loanId);
    const returnRecord = state.transactions.find(t => t.type === 'return');
    expect(loan).toMatchObject({ type: 'borrow', status: 'completed' });
    expect(returnRecord).toMatchObject({ status: 'completed', book_condition: 'baik' });
    expect(loan.completed_at).not.toBeNull();
    expect(returnRecord.completed_at).not.toBeNull();
    expect(returnRecord.completed_by_id).toBe(loan.pic_id);
    expect(loan.completed_by_id).toBe(loan.pic_id);
  });
});
