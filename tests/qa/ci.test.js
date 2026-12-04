import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, mkdir, writeFile, symlink, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { readCiConfiguration, redactSensitiveText } from '../../scripts/qa/ci-environment.js';
import { collectFixtureIdentities } from '../../scripts/qa/cleanup-ci-fixtures.js';

const ref = 'a'.repeat(20);
const qa = {
  QA_ENVIRONMENT: 'qa', QA_BASE_URL: 'http://127.0.0.1:8081',
  QA_USERNAME: 'qaadmin', QA_PASSWORD: 'test-password',
  QA_SUPABASE_PROJECT_REF: ref, QA_SUPABASE_URL: `https://${ref}.supabase.co`,
  QA_SUPABASE_SERVICE_ROLE_KEY: 'test-service-key',
};
const runId = 'e2e-integration-12345678-1234-4234-8234-123456789012';

test('CI preflight accepts explicit QA configuration and rejects unsafe targets', () => {
  assert.deepEqual(readCiConfiguration(qa), { baseURL: qa.QA_BASE_URL, port: '8081' });
  for (const invalid of [
    { QA_ENVIRONMENT: 'production' }, { QA_SUPABASE_URL: 'https://other.supabase.co' },
    { QA_SUPABASE_SERVICE_ROLE_KEY: '' }, { QA_PASSWORD: '' },
    { QA_BASE_URL: 'https://production.example.com' }, { QA_BASE_URL: 'http://127.0.0.1:80' },
    { QA_BASE_URL: 'http://127.0.0.1:8081/path' },
  ]) assert.throws(() => readCiConfiguration({ ...qa, ...invalid }));
});

test('artifact log redaction removes both QA credentials and mapped app keys', () => {
  const env = { ...qa, SUPABASE_API_KEY: 'mapped-app-key' };
  assert.equal(redactSensitiveText('test-password test-service-key mapped-app-key test-password', env),
    '[REDACTED] [REDACTED] [REDACTED] [REDACTED]');
});

test('redaction removes complete keys when the password is a substring of a key', () => {
  assert.equal(redactSensitiveText('long-secret-key secret', {
    QA_PASSWORD: 'secret', QA_SUPABASE_SERVICE_ROLE_KEY: 'long-secret-key',
  }), '[REDACTED] [REDACTED]');
});

test('cleanup recovers unique run identities and ignores manifest-supplied selectors and symlinks', async t => {
  const root = await mkdtemp(join(tmpdir(), 'qa-ci-test-'));
  t.after(() => rm(root, { recursive: true, force: true }));
  const output = join(root, 'test-results');
  await mkdir(join(output, 'nested'), { recursive: true });
  await writeFile(join(output, 'fixture.json'), JSON.stringify({ runId, borrowerName: 'unrelated-user', bookId: 1 }));
  await writeFile(join(output, 'nested', `${runId}.json`), JSON.stringify({ runId }));
  await writeFile(join(root, 'outside.json'), JSON.stringify({ runId: 'not-a-run' }));
  await symlink(join(root, 'outside.json'), join(output, 'nested', 'fixture.json'));
  await writeFile(join(output, 'cleanup-summary.json'), '{}');
  const identities = await collectFixtureIdentities(output);
  assert.equal(identities.length, 1);
  assert.equal(identities[0].borrowerName, `QA Borrower ${runId}`);
  assert.equal(identities[0].bookId, undefined);
});

test('cleanup refuses invalid run IDs before any database request', async t => {
  const root = await mkdtemp(join(tmpdir(), 'qa-ci-test-'));
  t.after(() => rm(root, { recursive: true, force: true }));
  await writeFile(join(root, 'fixture.json'), JSON.stringify({ runId: 'all-records' }));
  await assert.rejects(collectFixtureIdentities(root), /exact fixture run ID/);
});

test('cleanup handles a job that failed before creating test output', async () => {
  assert.deepEqual(await collectFixtureIdentities(join(tmpdir(), `absent-qa-${process.pid}`)), []);
});
