import { test } from 'node:test';
import assert from 'node:assert/strict';
import { expectedRelease, verifyRelease } from '../../scripts/qa/release-proof.js';

const env = {
  QA_EXPECTED_COMMIT: 'a'.repeat(40), QA_EXPECTED_RELEASE_ID: `${'a'.repeat(40)}-42-1`,
  QA_EXPECTED_ARCHIVE_SHA256: 'b'.repeat(64), QA_EXPECTED_PHP: '8.4',
  QA_SUPABASE_PROJECT_REF: 'c'.repeat(20),
};

test('automated release verification requires complete valid identity and backend', () => {
  assert.equal(expectedRelease({}), null);
  for (const key of Object.keys(env)) {
    assert.throws(() => expectedRelease({ ...env, [key]: '' }), /complete valid/);
  }
  assert.throws(() => expectedRelease({ ...env, QA_EXPECTED_RELEASE_ID: `${'d'.repeat(40)}-42-1` }));
});

test('release probe pins QA, refuses redirects, and compares every deployed identity field', async () => {
  const expected = expectedRelease(env);
  const actual = { status: 'ok', ...expected };
  const fetcher = async (url, options) => {
    assert.equal(url.origin, 'https://perpus-qa.sekolahbinekas.sch.id');
    assert.equal(url.pathname, '/health/release');
    assert.equal(options.redirect, 'manual');
    assert.equal(options.headers['Cache-Control'], 'no-cache');
    return { status: 200, json: async () => actual };
  };
  assert.deepEqual(await verifyRelease(expected, fetcher), expected);
  for (const key of ['status', ...Object.keys(expected)]) {
    await assert.rejects(verifyRelease(expected, async () => ({
      status: 200, json: async () => ({ ...actual, [key]: 'wrong' }),
    })), /does not match/);
  }
  for (const status of [301, 302, 404, 503]) {
    await assert.rejects(verifyRelease(expected, async () => ({ status })), /HTTP 200/);
  }
});
