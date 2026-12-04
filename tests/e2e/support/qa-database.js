import { randomUUID } from 'node:crypto';

export function fixtureIdentity(browser) {
  const runId = `e2e-${browser}-${randomUUID()}`;
  return identityFromRunId(runId);
}

export function identityFromRunId(runId) {
  if (!/^e2e-(chromium|firefox|webkit|integration)-[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(runId)) {
    throw new Error('Expected an exact fixture run ID from fixture.json.');
  }
  return {
    runId,
    borrowerName: `QA Borrower ${runId}`,
    bookTitle: `QA Smoke ${runId}`,
    bookCode: runId,
    className: `QA Class ${runId}`,
  };
}

// Native Node fetch keeps the privileged key out of Playwright's API traces.
export class QaDatabase {
  constructor(env = process.env) {
    const ref = env.QA_SUPABASE_PROJECT_REF;
    const key = env.QA_SUPABASE_SERVICE_ROLE_KEY;
    if (env.QA_ENVIRONMENT !== 'qa' || !/^[a-z]{20}$/.test(ref || '') || !key) {
      throw new Error('Set QA_ENVIRONMENT=qa, QA_SUPABASE_PROJECT_REF and QA_SUPABASE_SERVICE_ROLE_KEY in .env.qa or the process environment.');
    }
    const url = new URL(env.QA_SUPABASE_URL || 'https://invalid.local');
    if (url.origin !== `https://${ref}.supabase.co` || url.pathname !== '/' || url.username || url.password || url.search || url.hash) {
      throw new Error('QA_SUPABASE_URL must match the explicitly configured QA project reference.');
    }
    this.url = url.origin;
    this.key = key;
  }

  async request(method, table, params = {}, data) {
    const url = new URL(`/rest/v1/${table}`, this.url);
    url.search = new URLSearchParams(params).toString();
    const response = await fetch(url, {
      method,
      headers: {
        apikey: this.key,
        Authorization: `Bearer ${this.key}`,
        'Content-Type': 'application/json',
        Prefer: 'return=representation',
      },
      body: data === undefined ? undefined : JSON.stringify(data),
      signal: AbortSignal.timeout(15000),
      redirect: 'error',
    });
    if (!response.ok) {
      // Avoid including request headers, credentials, or server response bodies.
      throw new Error(`QA fixture database ${method} ${table} failed (HTTP ${response.status}).`);
    }
    const text = await response.text();
    return text ? JSON.parse(text) : [];
  }

  async createResources(fixture) {
    // Known names allow recovery even if a response is lost after a committed write.
    const [book] = await this.request('POST', 'books', {}, {
      code: fixture.bookCode, title: fixture.bookTitle,
      quantity: 2, available: 2, is_one_day_book: false,
      is_in_class: false, is_test_data: false,
    });
    fixture.bookId = book.id;
    const [schoolClass] = await this.request('POST', 'classes', {}, { nama_kelas: fixture.className });
    fixture.classId = schoolClass.id;
    // A valid synthetic NISN; identity, isolation and cleanup use the unique name/IDs.
    fixture.nisn = String(BigInt(`0x${randomUUID().replaceAll('-', '').slice(0, 12)}`) % 10000000000n).padStart(10, '0');
  }

  async snapshot(fixture) {
    const [[book], [borrower], transactions] = await Promise.all([
      this.request('GET', 'books', { id: `eq.${fixture.bookId}`, select: 'id,quantity,available' }),
      this.request('GET', 'users', { id: `eq.${fixture.borrowerId}`, select: 'id,num_borrows' }),
      this.request('GET', 'transactions', {
        user_id: `eq.${fixture.borrowerId}`, book_id: `eq.${fixture.bookId}`,
        select: 'id,type,status,tanggal,due_date,book_condition,completed_at,pic_id,completed_by_id', order: 'id.asc',
      }),
    ]);
    if (!book || !borrower) throw new Error('QA fixture book or borrower is missing.');
    return { available: book.available, quantity: book.quantity, activeCount: borrower.num_borrows, transactions };
  }

  async cleanup(fixture) {
    // Re-resolve by exact run-owned identifiers, including partially created fixtures.
    const [books, users, classes] = await Promise.all([
      this.request('GET', 'books', { code: `eq.${fixture.bookCode}`, select: 'id' }),
      this.request('GET', 'users', { nama: `eq.${fixture.borrowerName}`, select: 'id' }),
      this.request('GET', 'classes', { nama_kelas: `eq.${fixture.className}`, select: 'id' }),
    ]);
    const filters = [
      ...books.map(book => `book_id.eq.${book.id}`),
      ...users.map(user => `user_id.eq.${user.id}`),
    ];
    if (filters.length) await this.request('DELETE', 'transactions', { or: `(${filters.join(',')})` });
    for (const user of users) {
      await this.request('DELETE', 'students', { user_id: `eq.${user.id}` });
      await this.request('DELETE', 'users', { id: `eq.${user.id}`, nama: `eq.${fixture.borrowerName}` });
    }
    for (const book of books) await this.request('DELETE', 'books', { id: `eq.${book.id}`, code: `eq.${fixture.bookCode}` });
    for (const schoolClass of classes) await this.request('DELETE', 'classes', { id: `eq.${schoolClass.id}`, nama_kelas: `eq.${fixture.className}` });

    const remaining = await Promise.all([
      this.request('GET', 'books', { code: `eq.${fixture.bookCode}`, select: 'id' }),
      this.request('GET', 'users', { nama: `eq.${fixture.borrowerName}`, select: 'id' }),
      this.request('GET', 'classes', { nama_kelas: `eq.${fixture.className}`, select: 'id' }),
    ]);
    if (remaining.some(rows => rows.length)) throw new Error(`QA fixture cleanup incomplete for ${fixture.runId}.`);
  }
}
