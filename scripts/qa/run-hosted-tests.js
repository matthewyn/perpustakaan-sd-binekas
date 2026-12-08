import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { fileURLToPath } from 'node:url';
import { mkdirSync, writeFileSync } from 'node:fs';
import { loadQaEnvFile, readHostedConfiguration, redactSensitiveText } from './ci-environment.js';
import { QaDatabase } from '../../tests/e2e/support/qa-database.js';
import { HOSTED_QA_ORIGIN } from '../../tests/e2e/support/qa-target.js';
import { expectedRelease, verifyRelease } from './release-proof.js';

loadQaEnvFile();
if (process.argv.length > 2) throw new Error('Usage: node scripts/qa/run-hosted-tests.js');
const root = fileURLToPath(new URL('../../', import.meta.url));
let tests;
let interrupted = false;
let evidence;
const evidencePath = new URL('../../build/qa-hosted/readiness.json', import.meta.url);
const interrupt = () => { interrupted = true; tests?.kill('SIGINT'); };
process.on('SIGINT', interrupt);
process.on('SIGTERM', interrupt);

try {
  const { baseURL } = readHostedConfiguration({ ...process.env, QA_BASE_URL: HOSTED_QA_ORIGIN });
  const expected = expectedRelease();
  // No credentials are sent in this readiness probe. Never follow a redirect to another host.
  const response = await fetch(`${baseURL}/login`, { redirect: 'manual', signal: AbortSignal.timeout(15000) });
  if (response.status !== 200 || !(await response.text()).includes('id="loginForm"')) {
    throw new Error('Hosted QA login readiness failed: require HTTP 200 and the expected login form without redirects.');
  }
  await new QaDatabase().request('GET', 'library_borrow_requests', { select: 'transaction_id', limit: 0 });
  mkdirSync(new URL('../../build/qa-hosted', import.meta.url), { recursive: true });
  evidence = {
    origin: baseURL, loginReady: true, migrationReady: true,
    testRevision: process.env.GITHUB_SHA || null, deployedRevisionVerified: false,
    releaseVerificationRequired: expected !== null, postTestRevisionVerified: false,
    checkedAt: new Date().toISOString(),
  };
  writeFileSync(evidencePath, JSON.stringify(evidence, null, 2));
  if (expected) {
    evidence.releaseBefore = await verifyRelease(expected);
    writeFileSync(evidencePath, JSON.stringify(evidence, null, 2));
  }
  if (interrupted) throw new Error('Hosted QA validation interrupted before testing.');
  console.log(`Testing ${baseURL}: hosted API cases and three-browser smoke; controlled @race cases remain in local CI.`);
  tests = spawn(process.execPath, [
    fileURLToPath(new URL('../../node_modules/@playwright/test/cli.js', import.meta.url)), 'test',
    '--project=integration', '--project=chromium', '--project=firefox', '--project=webkit',
    '--grep=@integration|@smoke', '--grep-invert=@race',
  ], { cwd: root, stdio: 'inherit', env: { ...process.env, QA_BASE_URL: baseURL } });
  const [code] = await once(tests, 'exit');
  if (expected && !interrupted) {
    evidence.releaseAfter = await verifyRelease(expected);
    evidence.deployedRevisionVerified = true;
    evidence.postTestRevisionVerified = true;
    writeFileSync(evidencePath, JSON.stringify(evidence, null, 2));
  }
  process.exitCode = interrupted ? 130 : (code ?? 1);
} catch (error) {
  if (evidence) {
    evidence.deployedRevisionVerified = false;
    writeFileSync(evidencePath, JSON.stringify(evidence, null, 2));
  }
  console.error(redactSensitiveText(error.message));
  process.exitCode = interrupted ? 130 : 1;
} finally {
  process.removeListener('SIGINT', interrupt);
  process.removeListener('SIGTERM', interrupt);
}
