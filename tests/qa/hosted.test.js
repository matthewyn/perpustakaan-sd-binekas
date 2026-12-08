import { test } from 'node:test';
import assert from 'node:assert/strict';
import { HOSTED_QA_ORIGIN, validateQaApplicationUrl, allowQaBrowserRequest } from '../e2e/support/qa-target.js';
import { readHostedConfiguration, readCiConfiguration } from '../../scripts/qa/ci-environment.js';

const qa = {
  QA_ENVIRONMENT: 'qa', QA_USERNAME: 'qaadmin', QA_PASSWORD: 'synthetic-password',
  QA_SUPABASE_PROJECT_REF: 'a'.repeat(20), QA_SUPABASE_URL: `https://${'a'.repeat(20)}.supabase.co`,
  QA_SUPABASE_SERVICE_ROLE_KEY: 'synthetic-service-key',
};

test('the exact HTTPS QA origin and local harness ports are accepted', () => {
  assert.equal(validateQaApplicationUrl(`${HOSTED_QA_ORIGIN}/`, qa), HOSTED_QA_ORIGIN);
  assert.equal(validateQaApplicationUrl(`${HOSTED_QA_ORIGIN}:443/`, qa), HOSTED_QA_ORIGIN);
  assert.equal(validateQaApplicationUrl('http://127.0.0.1:8081/', qa), 'http://127.0.0.1:8081');
  assert.equal(validateQaApplicationUrl('http://localhost:54321', qa), 'http://localhost:54321');
});

test('production, lookalike hosts and credential/path overrides are rejected', () => {
  for (const value of [
    'https://sekolahbinekas.sch.id', 'https://perpus.sekolahbinekas.sch.id',
    `${HOSTED_QA_ORIGIN}.attacker.example`, 'https://sub.perpus-qa.sekolahbinekas.sch.id',
    `${HOSTED_QA_ORIGIN}:444/`, `${HOSTED_QA_ORIGIN}/login`, `${HOSTED_QA_ORIGIN}/?next=production`,
    `${HOSTED_QA_ORIGIN}/#production`, 'https://user:password@perpus-qa.sekolahbinekas.sch.id/',
    'http://perpus-qa.sekolahbinekas.sch.id/', 'http://127.0.0.1:80/', 'file:///tmp/qa',
  ]) assert.throws(() => validateQaApplicationUrl(value, qa), value);
});

test('URL permission requires an explicit QA environment', () => {
  assert.throws(() => validateQaApplicationUrl(HOSTED_QA_ORIGIN, {}));
  assert.throws(() => validateQaApplicationUrl(HOSTED_QA_ORIGIN, { QA_ENVIRONMENT: 'production' }));
});

test('browser navigation, form submission and API traffic cannot leave QA', () => {
  const request = { url: `${HOSTED_QA_ORIGIN}/login`, method: 'POST', navigation: true, resourceType: 'document' };
  assert.equal(allowQaBrowserRequest(request, HOSTED_QA_ORIGIN), true);
  for (const method of ['GET', 'POST', 'PUT', 'DELETE']) {
    for (const resourceType of ['document', 'fetch', 'xhr']) {
      assert.equal(allowQaBrowserRequest({ ...request, url: 'https://production.example.com/login', method, resourceType }, HOSTED_QA_ORIGIN), false);
    }
  }
});

test('static HTTPS assets may load without allowing cross-origin writes', () => {
  const asset = { url: 'https://cdn.example.com/ui.js', method: 'GET', resourceType: 'script', navigation: false };
  assert.equal(allowQaBrowserRequest(asset, HOSTED_QA_ORIGIN), true);
  assert.equal(allowQaBrowserRequest({ ...asset, method: 'POST' }, HOSTED_QA_ORIGIN), false);
  assert.equal(allowQaBrowserRequest({ ...asset, navigation: true }, HOSTED_QA_ORIGIN), false);
  assert.equal(allowQaBrowserRequest({ ...asset, url: 'http://cdn.example.com/ui.js' }, HOSTED_QA_ORIGIN), false);
});

test('hosted preflight requires QA credentials/backend and cannot target a local app', () => {
  assert.deepEqual(readHostedConfiguration(qa), { baseURL: HOSTED_QA_ORIGIN });
  for (const invalid of [
    { QA_PASSWORD: '' }, { QA_ENVIRONMENT: 'production' },
    { QA_SUPABASE_URL: 'https://different.supabase.co' },
    { QA_BASE_URL: 'http://127.0.0.1:8081' }, { QA_BASE_URL: 'https://production.example.com' },
  ]) assert.throws(() => readHostedConfiguration({ ...qa, ...invalid }));
  assert.throws(() => readCiConfiguration({ ...qa, QA_BASE_URL: HOSTED_QA_ORIGIN }));
});
