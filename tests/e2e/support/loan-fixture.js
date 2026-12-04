import { test as base, expect } from '@playwright/test';
import { writeFile } from 'node:fs/promises';
import { fixtureIdentity, QaDatabase } from './qa-database.js';

export const test = base.extend({
  loanFixture: async ({ page, baseURL }, use, testInfo) => {
    if (!baseURL || !['127.0.0.1', 'localhost'].includes(new URL(baseURL).hostname)) {
      throw new Error('Borrow/return smoke currently requires a local QA application URL.');
    }
    const username = process.env.QA_USERNAME;
    const password = process.env.QA_PASSWORD;
    if (!username || !password) throw new Error('Set QA_USERNAME and QA_PASSWORD.');
    const db = new QaDatabase();
    const fixture = fixtureIdentity(testInfo.project.name);
    const manifestPath = testInfo.outputPath('fixture.json');
    await writeFile(manifestPath, JSON.stringify(fixture, null, 2));
    await testInfo.attach('QA fixture identity', { path: manifestPath, contentType: 'application/json' });

    try {
      await db.createResources(fixture);
      await page.goto('/login');
      await page.getByLabel('Username', { exact: true }).fill(username);
      await page.getByLabel('Password', { exact: true }).fill(password);
      await page.locator('#loginForm button[type="submit"]').click();
      await expect(page.locator('a[href$="/logout"]')).toHaveCount(1);

      // Establish that the UI is connected to the same backend before app writes.
      const probe = await page.request.get('/books/search-autocomplete', { params: { search: fixture.bookTitle } });
      expect(probe.ok(), 'QA backend identity probe').toBeTruthy();
      const result = await probe.json();
      expect(result.books?.some(book => book.id === fixture.bookId && book.title === fixture.bookTitle),
        'QA app must see the exact book created in the configured QA backend').toBe(true);

      // Normal application writes invalidate its cached borrower directory.
      const created = await page.request.post('/user/add', { form: {
        nama: fixture.borrowerName, nisn: fixture.nisn, class_id: String(fixture.classId),
        maxBorrow: '3', isFreezed: '0', uid: '',
      } });
      expect(created.ok(), 'Create synthetic QA borrower').toBeTruthy();
      expect((await created.json()).success, 'Application must create the QA borrower').toBe(true);
      const [borrower] = await db.request('GET', 'users', { nama: `eq.${fixture.borrowerName}`, select: 'id' });
      expect(borrower, 'New borrower must exist in the configured QA database').toBeTruthy();
      fixture.borrowerId = borrower.id;
      await writeFile(manifestPath, JSON.stringify(fixture, null, 2));

      await use({ ...fixture, db });
    } finally {
      // Executes on test failure and partial setup failure; errors fail the test.
      await db.cleanup(fixture);
    }
  },
});

export { expect };
