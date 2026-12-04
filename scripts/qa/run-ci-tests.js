import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:net';
import {
  closeSync, cpSync, existsSync, mkdirSync, mkdtempSync, openSync,
  readFileSync, readdirSync, rmSync, symlinkSync, writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';
import { loadQaEnvFile, readCiConfiguration, redactSensitiveText } from './ci-environment.js';
import { QaDatabase } from '../../tests/e2e/support/qa-database.js';

const root = fileURLToPath(new URL('../../', import.meta.url));
const scope = process.argv[2];
if (!['integration', 'chromium', 'firefox', 'webkit'].includes(scope)) {
  throw new Error('Usage: node scripts/qa/run-ci-tests.js integration|chromium|firefox|webkit');
}
loadQaEnvFile();
const config = readCiConfiguration();
const runtimeParent = join(root, 'build/qa-runtime');
const diagnostics = join(root, 'build/qa-ci', scope);
mkdirSync(runtimeParent, { recursive: true });
mkdirSync(diagnostics, { recursive: true });
const runtime = mkdtempSync(join(runtimeParent, `${scope}-`));
let server;
let tests;
let interrupted = false;

function stopServer() {
  if (server?.pid && server.exitCode === null && server.signalCode === null) {
    try { process.kill(-server.pid, 'SIGTERM'); } catch (error) {
      if (error.code !== 'ESRCH') throw error;
    }
  }
}

function interrupt() {
  interrupted = true;
  if (tests?.pid) tests.kill('SIGINT');
  else stopServer();
}
process.on('SIGINT', interrupt);
process.on('SIGTERM', interrupt);

try {
  try {
    await new QaDatabase().request('GET', 'library_borrow_requests', { select: 'transaction_id', limit: 0 });
  } catch {
    throw new Error('QA library migration preflight failed. Check QA connectivity and apply supabase/migrations/20261204000100_atomic_library_loans.sql before running this source.');
  }
  // Each invocation gets fresh configuration, cache, sessions and logs. Never copy
  // the source .env or writable directory into the app running these QA tests.
  for (const item of ['app', 'public', 'spark']) cpSync(join(root, item), join(runtime, item), { recursive: true });
  symlinkSync(join(root, 'vendor'), join(runtime, 'vendor'), 'dir');
  for (const folder of ['cache', 'logs', 'session', 'uploads', 'debugbar']) {
    mkdirSync(join(runtime, 'writable', folder), { recursive: true });
  }
  const portCheck = createServer();
  portCheck.listen(Number(config.port), '127.0.0.1');
  await once(portCheck, 'listening');
  await new Promise((resolveClose, reject) => portCheck.close(error => error ? reject(error) : resolveClose()));

  const appEnv = {
    ...process.env,
    CI_ENVIRONMENT: 'production', APP_ENV: 'qa', CI_BASE_URL: `${config.baseURL}/`,
    SUPABASE_URL: process.env.QA_SUPABASE_URL,
    SUPABASE_SERVICE_ROLE_KEY: process.env.QA_SUPABASE_SERVICE_ROLE_KEY,
    SUPABASE_API_KEY: process.env.QA_SUPABASE_SERVICE_ROLE_KEY,
    'session.cookieName': 'qa_ci_session', XDEBUG_MODE: 'off',
  };
  // Ordinary tests use one worker; @race starts two separate PHP instances.
  delete appEnv.PHP_CLI_SERVER_WORKERS;
  const log = openSync(join(runtime, 'server.log'), 'w');
  server = spawn('php', ['spark', 'serve', '--host', '127.0.0.1', '--port', config.port], {
    cwd: runtime, env: appEnv, detached: true, stdio: ['ignore', log, log],
  });
  closeSync(log);
  let serverError;
  server.on('error', error => { serverError = error; });
  const deadline = Date.now() + 30000;
  let ready = false;
  while (Date.now() < deadline && !interrupted) {
    if (serverError) throw serverError;
    if (server.exitCode !== null || server.signalCode !== null) throw new Error('QA PHP server exited before readiness. Check the sanitized server log.');
    try {
      const response = await fetch(`${config.baseURL}/login`, { signal: AbortSignal.timeout(1500), redirect: 'error' });
      ready = response.ok && (await response.text()).includes('id="loginForm"');
    } catch { /* A bounded readiness probe retries until the PHP server is ready. */ }
    if (ready) break;
    await delay(250);
  }
  if (!ready) throw new Error('QA app did not become ready within 30 seconds. Check the sanitized server log.');
  console.log(`QA app ready at ${config.baseURL}; running ${scope} against the checked-out source.`);
  const args = [join(root, 'node_modules/@playwright/test/cli.js'), 'test', `--project=${scope}`];
  if (scope !== 'integration') args.push('--grep', '@smoke');
  tests = spawn(process.execPath, args, {
    cwd: root, env: { ...process.env, QA_BASE_URL: config.baseURL }, stdio: 'inherit',
  });
  const [code] = await once(tests, 'exit');
  process.exitCode = interrupted ? 130 : (code ?? 1);
} catch (error) {
  console.error(redactSensitiveText(error.message));
  process.exitCode = interrupted ? 130 : 1;
} finally {
  stopServer();
  for (const relative of ['server.log', 'writable/logs']) {
    const source = join(runtime, relative);
    const files = existsSync(source)
      ? (relative.endsWith('logs') ? readdirSync(source).map(name => join(source, name)) : [source])
      : [];
    for (const file of files) {
      writeFileSync(join(diagnostics, file.split('/').at(-1)), redactSensitiveText(readFileSync(file, 'utf8')));
    }
  }
  rmSync(runtime, { recursive: true, force: true });
  process.removeListener('SIGINT', interrupt);
  process.removeListener('SIGTERM', interrupt);
}
