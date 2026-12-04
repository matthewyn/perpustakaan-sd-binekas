import { readdir, readFile, writeFile } from 'node:fs/promises';
import { resolve, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadQaEnvFile } from './ci-environment.js';
import { identityFromRunId, QaDatabase } from '../../tests/e2e/support/qa-database.js';

export async function collectFixtureIdentities(directory) {
  let entries;
  try { entries = await readdir(directory, { withFileTypes: true }); } catch (error) {
    if (error.code === 'ENOENT') return [];
    throw error;
  }
  const identities = [];
  for (const entry of entries) {
    const path = join(directory, entry.name);
    if (entry.isDirectory()) identities.push(...await collectFixtureIdentities(path));
    else if (entry.isFile() && (entry.name === 'fixture.json' || /^e2e-(chromium|firefox|webkit|integration)-[0-9a-f-]+\.json$/.test(entry.name))) {
      const manifest = JSON.parse(await readFile(path, 'utf8'));
      // Reconstruct all selectors from a validated ID; never trust arbitrary names
      // or database IDs in a modified manifest. Symlinks are not followed.
      identities.push(identityFromRunId(manifest.runId));
    }
  }
  return [...new Map(identities.map(identity => [identity.runId, identity])).values()];
}

async function main() {
  loadQaEnvFile();
  const directory = resolve(process.argv[2] || 'test-results');
  const identities = await collectFixtureIdentities(directory);
  if (!identities.length) {
    console.log('No run fixture manifests to recover.');
    return;
  }
  const db = new QaDatabase();
  const failures = [];
  for (const identity of identities) {
    try { await db.cleanup(identity); } catch (error) {
      failures.push({ runId: identity.runId, error: error.message });
    }
  }
  await writeFile(join(directory, 'cleanup-summary.json'), JSON.stringify({ checked: identities.length, failures }, null, 2));
  console.log(`Verified cleanup for ${identities.length} run fixture identities.`);
  if (failures.length) throw new Error(`Cleanup failed for ${failures.length} fixtures. See cleanup-summary.json and recover by exact run ID.`);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  main().catch(error => { console.error(error.message); process.exitCode = 1; });
}
