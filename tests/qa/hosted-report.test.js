import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, writeFile, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';

const escapeXml = value => value.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');

test('published hosted reports redact credentials, escape HTML and fail on failing cases', async t => {
  const directory = await mkdtemp(join(tmpdir(), 'qa-hosted-report-'));
  t.after(() => rm(directory, { recursive: true, force: true }));
  const secret = 'qa-secret&<"value';
  const source = join(directory, 'input.xml');
  const output = join(directory, 'public');
  await writeFile(source, `<testsuites><testsuite><testcase name="&lt;script&gt;unsafe&lt;/script&gt;" time="1"><failure>${escapeXml(secret)} failed</failure><system-out>private attachment path</system-out></testcase></testsuite></testsuites>`);
  const result = spawnSync('python3', ['scripts/qa/publish-hosted-report.py', '--input', source, '--output', output, '--expected-tests', '1'], {
    env: { ...process.env, QA_PASSWORD: secret, GITHUB_STEP_SUMMARY: join(directory, 'summary.md') }, encoding: 'utf8',
  });
  assert.equal(result.status, 1, result.stderr);
  const html = await readFile(join(output, 'index.html'), 'utf8');
  const xml = await readFile(join(output, 'junit.xml'), 'utf8');
  assert.equal(html.includes(secret), false);
  assert.equal(xml.includes(escapeXml(secret)), false);
  assert.equal(html.includes('[REDACTED]'), true);
  assert.equal(html.includes('<script>unsafe'), false);
  assert.equal(html.includes('&lt;script&gt;unsafe'), true);
  assert.equal(xml.includes('private attachment path'), false);
});

test('hosted report success requires complete passing coverage and rejects missing output', async t => {
  const directory = await mkdtemp(join(tmpdir(), 'qa-hosted-report-'));
  t.after(() => rm(directory, { recursive: true, force: true }));
  const source = join(directory, 'input.xml');
  const args = ['scripts/qa/publish-hosted-report.py', '--input', source, '--output', join(directory, 'public'), '--expected-tests', '2'];
  const options = { env: { ...process.env, GITHUB_STEP_SUMMARY: join(directory, 'summary.md') }, encoding: 'utf8' };
  assert.equal(spawnSync('python3', args, options).status, 1);
  await writeFile(source, '<testsuites><testsuite><testcase name="first"/><testcase name="second"/></testsuite></testsuites>');
  assert.equal(spawnSync('python3', args, options).status, 0);
  assert.equal(spawnSync('python3', [...args.slice(0, -1), '3'], options).status, 1);
  await writeFile(source, '<testsuites errors="1"><testsuite><testcase name="first"/><testcase name="second"/></testsuite></testsuites>');
  assert.equal(spawnSync('python3', args, options).status, 1);
});

test('CD reports reject missing or changed deployed revision evidence even with passing tests', async t => {
  const directory = await mkdtemp(join(tmpdir(), 'qa-deployment-report-'));
  t.after(() => rm(directory, { recursive: true, force: true }));
  const source = join(directory, 'input.xml');
  const evidence = join(directory, 'evidence.json');
  const cleanup = join(directory, 'cleanup.json');
  await writeFile(source, '<testsuites><testsuite><testcase name="passing"/></testsuite></testsuites>');
  const args = ['scripts/qa/publish-hosted-report.py', '--input', source, '--output', join(directory, 'public'),
    '--expected-tests', '1', '--evidence', evidence, '--cleanup', cleanup, '--require-release-proof'];
  const options = { encoding: 'utf8', env: { ...process.env, GITHUB_STEP_SUMMARY: join(directory, 'summary.md') } };
  assert.equal(spawnSync('python3', args, options).status, 1);
  const release = { commit: 'a'.repeat(40), releaseId: `${'a'.repeat(40)}-42-1`, archiveSha256: 'b'.repeat(64) };
  const proof = { releaseVerificationRequired: true, deployedRevisionVerified: true,
    postTestRevisionVerified: true, releaseBefore: release, releaseAfter: release };
  await writeFile(evidence, JSON.stringify(proof));
  assert.equal(spawnSync('python3', args, options).status, 0);
  const published = JSON.parse(await readFile(join(directory, 'public/validation.json'), 'utf8'));
  assert.equal(published.deployedRevisionVerified, true);
  assert.equal(published.release.commit, release.commit);
  await writeFile(cleanup, JSON.stringify({ checked: 1, failures: [{ runId: 'private-fixture-id', error: 'private-cleanup-error' }] }));
  assert.equal(spawnSync('python3', args, options).status, 1);
  const cleanupReport = await readFile(join(directory, 'public/validation.json'), 'utf8');
  assert.equal(cleanupReport.includes('private-fixture-id'), false);
  assert.equal(cleanupReport.includes('private-cleanup-error'), false);
  await writeFile(cleanup, JSON.stringify({ checked: 1, failures: [] }));
  for (const changes of [{ postTestRevisionVerified: false }, { releaseAfter: { ...release, commit: 'c'.repeat(40) } },
    { releaseBefore: {}, releaseAfter: {} }]) {
    await writeFile(evidence, JSON.stringify({ ...proof, ...changes }));
    assert.equal(spawnSync('python3', args, options).status, 1);
  }
});
