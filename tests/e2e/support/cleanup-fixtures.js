import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { identityFromRunId, QaDatabase } from './qa-database.js';

const envFile = fileURLToPath(new URL('../../../.env.qa', import.meta.url));
if (existsSync(envFile)) process.loadEnvFile(envFile);
const fixture = identityFromRunId(process.argv[2] || '');
await new QaDatabase().cleanup(fixture);
console.log(`Cleaned QA fixture ${fixture.runId}.`);
