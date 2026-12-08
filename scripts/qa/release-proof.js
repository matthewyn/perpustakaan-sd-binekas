import { HOSTED_QA_ORIGIN } from '../../tests/e2e/support/qa-target.js';

export function expectedRelease(env = process.env) {
  const names = ['QA_EXPECTED_COMMIT', 'QA_EXPECTED_RELEASE_ID', 'QA_EXPECTED_ARCHIVE_SHA256', 'QA_EXPECTED_PHP'];
  if (!names.some(name => env[name])) return null;
  const [commit, releaseId, archiveSha256, phpVersion] = names.map(name => env[name] || '');
  if (!/^[a-f0-9]{40}$/.test(commit) || !new RegExp(`^${commit}-[1-9][0-9]*-[1-9][0-9]*$`).test(releaseId) ||
      !/^[a-f0-9]{64}$/.test(archiveSha256) || !/^\d+\.\d+$/.test(phpVersion) ||
      !/^[a-z]{20}$/.test(env.QA_SUPABASE_PROJECT_REF || '')) {
    throw new Error('Automated QA validation requires a complete valid expected release identity.');
  }
  return { commit, releaseId, archiveSha256, phpVersion, environment: 'qa',
    supabaseProjectRef: env.QA_SUPABASE_PROJECT_REF };
}

export async function verifyRelease(expected, fetcher = fetch) {
  const url = new URL('/health/release', HOSTED_QA_ORIGIN);
  url.searchParams.set('release', expected.releaseId);
  url.searchParams.set('probe', Date.now().toString());
  const response = await fetcher(url, { redirect: 'manual', signal: AbortSignal.timeout(15000),
    headers: { 'Cache-Control': 'no-cache' } });
  if (response.status !== 200) throw new Error('Deployed QA release endpoint is not ready (HTTP 200 required).');
  const actual = await response.json();
  if (actual.status !== 'ok' || Object.entries(expected).some(([key, value]) => actual[key] !== value)) {
    throw new Error('Deployed QA commit, artifact, PHP runtime or backend does not match the expected release.');
  }
  return Object.fromEntries(Object.keys(expected).map(key => [key, actual[key]]));
}
