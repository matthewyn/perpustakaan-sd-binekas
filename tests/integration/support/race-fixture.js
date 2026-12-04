import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:net';
import { cpSync, mkdirSync, mkdtempSync, symlinkSync, openSync, closeSync, readFileSync, writeFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';
import { test as apiTest, expect } from './api-fixture.js';
import { QaDatabase } from '../../e2e/support/qa-database.js';
import { redactSensitiveText } from '../../../scripts/qa/ci-environment.js';
import { startOverlapProxy } from './overlap-proxy.js';

const root = fileURLToPath(new URL('../../../', import.meta.url));

async function startInstance(db, proxy) {
  const directory = join(root, 'build/qa-runtime');
  mkdirSync(directory, { recursive: true });
  const runtime = mkdtempSync(join(directory, 'race-'));
  const portCheck = createServer();
  portCheck.listen(0, '127.0.0.1');
  await once(portCheck, 'listening');
  const port = portCheck.address().port;
  await new Promise(resolve => portCheck.close(resolve));
  const baseURL = `http://127.0.0.1:${port}`;
  let server;

  async function stop() {
    if (server?.pid && server.exitCode === null && server.signalCode === null) {
      const exited = once(server, 'exit');
      try { process.kill(-server.pid, 'SIGTERM'); } catch (error) { if (error.code !== 'ESRCH') throw error; }
      await Promise.race([exited, delay(2000)]);
      if (server.exitCode === null && server.signalCode === null) {
        try { process.kill(-server.pid, 'SIGKILL'); } catch (error) { if (error.code !== 'ESRCH') throw error; }
        await exited;
      }
    }
    const diagnostics = join(root, 'build/qa-ci/races');
    mkdirSync(diagnostics, { recursive: true });
    try { writeFileSync(join(diagnostics, `server-${port}.log`), redactSensitiveText(readFileSync(join(runtime, 'server.log'), 'utf8'))); }
    catch (error) { if (error.code !== 'ENOENT') throw error; }
    rmSync(runtime, { recursive: true, force: true });
  }

  try {
    for (const item of ['app', 'public']) cpSync(join(root, item), join(runtime, item), { recursive: true });
    symlinkSync(join(root, 'vendor'), join(runtime, 'vendor'), 'dir');
    for (const folder of ['cache', 'logs', 'session', 'uploads', 'debugbar']) mkdirSync(join(runtime, 'writable', folder), { recursive: true });
    const log = openSync(join(runtime, 'server.log'), 'w');
    const env = {
      ...process.env, CI_ENVIRONMENT: 'production', APP_ENV: 'qa', CI_BASE_URL: `${baseURL}/`,
      SUPABASE_URL: proxy.origin, SUPABASE_SERVICE_ROLE_KEY: db.key, SUPABASE_API_KEY: db.key,
      'session.cookieName': 'qa_race_session', XDEBUG_MODE: 'off',
    };
    delete env.PHP_CLI_SERVER_WORKERS;
    server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', join(runtime, 'public'), join(root, 'vendor/codeigniter4/framework/system/rewrite.php')], {
      cwd: runtime, detached: true, stdio: ['ignore', log, log],
      env,
    });
    closeSync(log);
    let error;
    server.on('error', reason => { error = reason; });
    const deadline = Date.now() + 20000;
    while (Date.now() < deadline) {
      if (error) throw error;
      if (server.exitCode !== null || server.signalCode !== null) throw new Error('Isolated QA PHP server exited before readiness.');
      try {
        const response = await fetch(`${baseURL}/login`, { signal: AbortSignal.timeout(1000) });
        if (response.ok && (await response.text()).includes('id="loginForm"')) return { baseURL, proxy, stop };
      } catch { /* Bounded startup readiness probe. */ }
      await delay(100);
    }
    throw new Error('Isolated QA PHP server did not become ready in 20 seconds.');
  } catch (error) {
    await stop();
    throw error;
  }
}

async function startHarness() {
  if (process.platform === 'win32') throw new Error('The isolated PHP race harness requires Linux or macOS.');
  const db = new QaDatabase();
  const proxy = await startOverlapProxy(db.url, db.key);
  const instances = [];
  async function stop() {
    try {
      for (const instance of instances) await instance.stop();
    } finally { await proxy.close(); }
  }
  try {
    // Separate listening sockets guarantee competing requests cannot queue behind
    // one another inside a single PHP worker or share a file-session lock.
    instances.push(await startInstance(db, proxy));
    instances.push(await startInstance(db, proxy));
    return { baseURL: instances[0].baseURL, peerURL: instances[1].baseURL, proxy, stop };
  } catch (error) {
    await stop();
    throw error;
  }
}

export const test = apiTest.extend({
  raceHarness: [async ({}, use) => {
    const harness = await startHarness();
    try { await use(harness); } finally { await harness.stop(); }
  }, { scope: 'worker' }],
  apiBaseURL: async ({ raceHarness }, use) => use(raceHarness.baseURL),
  apiRequestTimeout: 45000,
  overlap: async ({ apiFixture, raceHarness }, use, testInfo) => {
    // Depending on apiFixture ensures in-flight proxy work settles before DB cleanup.
    void apiFixture;
    try { await use(raceHarness.proxy.barrier); }
    finally {
      raceHarness.proxy.barrier.disarm();
      await raceHarness.proxy.drain();
      await testInfo.attach('Verified overlap evidence', {
        body: JSON.stringify(raceHarness.proxy.barrier.evidence(), null, 2), contentType: 'application/json',
      });
    }
  },
});

export { expect };
