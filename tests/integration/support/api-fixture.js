import { test as base, expect } from '@playwright/test';
import { writeFile } from 'node:fs/promises';
import { fixtureIdentity, QaDatabase } from '../../e2e/support/qa-database.js';

export const BORROW_PATH = '/peminjaman-perpustakaan/add';
export const RETURN_PATH = '/peminjaman-perpustakaan/return-multiple';

export async function postJson(client, path, form, options = {}) {
  const response = await client.post(path, { ...options, form, maxRedirects: 0 });
  expect(response.status(), `${path} must not return a server error`).toBeLessThan(500);
  expect(response.headers()['content-type'], `${path} must return JSON`).toContain('application/json');
  return { response, body: await response.json() };
}

export async function borrow(client, fixture, extra = {}, options = {}) {
  return postJson(client, BORROW_PATH, {
    user_id: String(fixture.borrowerId), book_id: String(fixture.bookId), ...extra,
  }, options);
}

export async function returnLoan(client, loanId) {
  return postJson(client, RETURN_PATH, {
    selectedLoans: JSON.stringify([{ loanId, status: 'baik' }]),
  });
}

async function logIn(client, baseURL, username, password) {
  const loginPage = await client.get('/login');
  expect(loginPage.ok(), 'QA login page').toBe(true);
  const html = await loginPage.text();
  // Preserve the existing login form's CSRF token, even though CSRF is currently disabled.
  const form = { username, password };
  const token = html.match(/<input\b[^>]*name="([^"]*csrf[^"]*)"[^>]*value="([^"]*)"/i);
  if (token) form[token[1]] = token[2];
  const response = await client.post('/login', { form, maxRedirects: 0 });
  expect([302, 303], 'Login should establish a session and redirect home').toContain(response.status());
  const redirect = new URL(response.headers().location, baseURL);
  expect(redirect.origin).toBe(new URL(baseURL).origin);
  expect(redirect.pathname).toMatch(/^\/(?:index\.php\/?)?$/);
  const home = await client.get('/');
  expect(home.ok()).toBe(true);
  expect(await home.text(), 'Authenticated home must include the logout link').toMatch(/href="[^"<>]*\/logout"/);
}

export const test = base.extend({
  apiBaseURL: [undefined, { option: true }],
  apiRequestTimeout: [15000, { option: true }],
  apiFixture: async ({ playwright, baseURL: defaultBaseURL, apiBaseURL, apiRequestTimeout }, use, testInfo) => {
    const baseURL = apiBaseURL || defaultBaseURL;
    if (!baseURL || !['127.0.0.1', 'localhost'].includes(new URL(baseURL).hostname)) {
      throw new Error('API integration tests currently require a local QA application URL.');
    }
    if (!process.env.QA_USERNAME || !process.env.QA_PASSWORD) throw new Error('Set QA_USERNAME and QA_PASSWORD.');
    const db = new QaDatabase();
    const clients = [];
    const resources = [];

    async function newClient({ authenticated = true, username = process.env.QA_USERNAME, password = process.env.QA_PASSWORD, origin = baseURL } = {}) {
      if (!['127.0.0.1', 'localhost'].includes(new URL(origin).hostname)) throw new Error('QA API clients require a local application origin.');
      // No browser, cookies, or storage state is shared between these HTTP clients.
      const client = await playwright.request.newContext({ baseURL: origin, timeout: apiRequestTimeout });
      clients.push(client);
      if (authenticated) await logIn(client, origin, username, password);
      return client;
    }

    try {
      const admin = await newClient();
      async function createFixture() {
        const fixture = fixtureIdentity('integration');
        resources.push(fixture);
        const manifest = testInfo.outputPath(`${fixture.runId}.json`);
        await writeFile(manifest, JSON.stringify(fixture, null, 2));
        await testInfo.attach('QA API fixture identity', { path: manifest, contentType: 'application/json' });
        await db.createResources(fixture);
        const probe = await admin.get('/books/search-autocomplete', { params: { search: fixture.bookTitle } });
        expect(probe.ok(), 'QA backend identity probe').toBe(true);
        expect((await probe.json()).books?.some(book => book.id === fixture.bookId && book.title === fixture.bookTitle),
          'The app must see the exact book in the explicitly configured QA backend').toBe(true);
        const created = await postJson(admin, '/user/add', {
          nama: fixture.borrowerName, nisn: fixture.nisn, class_id: String(fixture.classId),
          maxBorrow: '3', isFreezed: '0', uid: '',
        });
        expect(created.body.success, 'Create synthetic student through the app').toBe(true);
        const [borrower] = await db.request('GET', 'users', { nama: `eq.${fixture.borrowerName}`, select: 'id' });
        expect(borrower, 'Borrower must exist in the QA backend').toBeTruthy();
        fixture.borrowerId = borrower.id;
        await writeFile(manifest, JSON.stringify(fixture, null, 2));
        return fixture;
      }

      const fixture = await createFixture();
      await use({ admin, db, fixture, newClient, createFixture });
    } finally {
      const errors = [];
      // Reverse order also handles fixtures that borrow another fixture's book.
      for (const fixture of resources.reverse()) {
        try { await db.cleanup(fixture); } catch (error) { errors.push(error); }
      }
      for (const client of clients) {
        try { await client.dispose(); } catch (error) { errors.push(error); }
      }
      if (errors.length) throw new AggregateError(errors, 'QA API fixture teardown failed.');
    }
  },
});

export { expect };
