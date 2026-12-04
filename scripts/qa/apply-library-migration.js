import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { loadQaEnvFile, readCiConfiguration } from './ci-environment.js';
import { QaDatabase } from '../../tests/e2e/support/qa-database.js';

const check = process.argv[2] === '--check';
if (process.argv.length > 3 || (process.argv[2] && !check)) throw new Error('Usage: node scripts/qa/apply-library-migration.js [--check]');
loadQaEnvFile();
readCiConfiguration();
const qa = new QaDatabase();
const sourceEnv = fileURLToPath(new URL('../../.env', import.meta.url));
let source;
try { source = readFileSync(sourceEnv, 'utf8'); }
catch (error) { if (error.code !== 'ENOENT') throw error; }
const sourceUrl = source?.match(/^\s*SUPABASE_URL\s*=\s*['"]?([^'"\s#]+)/m)?.[1];
if (sourceUrl && new URL(sourceUrl).origin === qa.url) {
  throw new Error('Refusing to migrate QA: its project matches the source .env project.');
}
const migration = fileURLToPath(new URL(check
  ? '../../supabase/tests/atomic_library_loans.sql'
  : '../../supabase/migrations/20261204000100_atomic_library_loans.sql', import.meta.url));
console.log(check ? 'Running rollback-only library SQL checks on the explicit QA project.'
  : 'Applying the reviewed library migration to the explicit QA project; the existing link is unchanged.');
const result = spawnSync('supabase', ['db', 'query', `--remote=${process.env.QA_SUPABASE_PROJECT_REF}`, '--file', migration, '--yes'], {
  stdio: 'inherit',
});
if (result.error) throw new Error('Could not start Supabase CLI. Install it and log in before applying the migration.');
process.exitCode = result.status ?? 1;
