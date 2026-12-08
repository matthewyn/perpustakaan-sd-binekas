import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { QaDatabase } from '../../tests/e2e/support/qa-database.js';
import { HOSTED_QA_ORIGIN, validateQaApplicationUrl } from '../../tests/e2e/support/qa-target.js';

export function loadQaEnvFile() {
  const file = fileURLToPath(new URL('../../.env.qa', import.meta.url));
  if (existsSync(file)) process.loadEnvFile(file);
}

export function readCiConfiguration(env = process.env) {
  // Reuse the same explicit QA project allowlist as all fixture operations.
  new QaDatabase(env);
  if (!env.QA_USERNAME || !env.QA_PASSWORD) throw new Error('Set QA_USERNAME and QA_PASSWORD for the synthetic QA administrator.');
  const url = new URL(env.QA_BASE_URL || 'http://127.0.0.1:8081');
  if (url.protocol !== 'http:' || url.hostname !== '127.0.0.1' ||
      url.username || url.password || url.pathname !== '/' || url.search || url.hash ||
      Number(url.port || 80) < 1024) {
    throw new Error('CI tests require an unprivileged local QA URL such as http://127.0.0.1:8081.');
  }
  return { baseURL: url.origin, port: url.port };
}

export function readHostedConfiguration(env = process.env) {
  new QaDatabase(env);
  if (!env.QA_USERNAME || !env.QA_PASSWORD) throw new Error('Set QA_USERNAME and QA_PASSWORD for the synthetic QA administrator.');
  const baseURL = validateQaApplicationUrl(env.QA_BASE_URL || HOSTED_QA_ORIGIN, env);
  if (baseURL !== HOSTED_QA_ORIGIN) throw new Error('Hosted QA validation requires the exact deployed QA origin.');
  return { baseURL };
}

export function redactSensitiveText(text, env = process.env) {
  const secrets = new Set([
    env.QA_PASSWORD, env.QA_SUPABASE_SERVICE_ROLE_KEY,
    env.SUPABASE_SERVICE_ROLE_KEY, env.SUPABASE_API_KEY,
  ].filter(Boolean));
  for (const secret of [...secrets].sort((a, b) => b.length - a.length)) {
    text = text.split(secret).join('[REDACTED]');
  }
  return text;
}
