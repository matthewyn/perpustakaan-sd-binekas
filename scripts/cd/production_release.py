"""Bind a promotion to a successful trusted QA run, its artifacts and human approval."""
import argparse
import json
import os
from pathlib import Path
import re
import tempfile
import urllib.request
from check_default_head import release_context
from production_db import migration_plan
from release_lib import SHA, RELEASE_ID, PHP_MINOR, QA_ORIGIN, json_write, safe_extract, sha256, validate_manifest


class GitHub:
    def __init__(self, repository, token):
        self.repository, self.token = repository, token

    def get(self, path):
        request = urllib.request.Request(f'https://api.github.com/repos/{self.repository}/' + path,
            headers={'Accept': 'application/vnd.github+json', 'Authorization': 'Bearer ' + self.token,
                     'User-Agent': 'perpus-production-release'})
        with urllib.request.urlopen(request, timeout=30) as response:
            return json.load(response)


def positive(value):
    if not re.fullmatch(r'[1-9][0-9]*', value or ''):
        raise ValueError('Run IDs and attempts must be positive integers')
    return value


def require_reviewers(environment):
    if environment.get('name') != 'production' or not isinstance(environment.get('id'), int) or not any(
            rule.get('type') == 'required_reviewers' and rule.get('reviewers')
            for rule in environment.get('protection_rules', [])):
        raise ValueError('Configure required reviewers on the production environment before deployment')


def require_approval(environment, reviews):
    require_reviewers(environment)
    if not any(review.get('state') == 'approved' and
               any(item.get('id') == environment.get('id') and item.get('name') == 'production'
                   for item in review.get('environments', [])) for review in reviews):
        raise ValueError('This workflow run has no recorded production environment approval')


def trusted_run(run, jobs, repository, branch, run_id, attempt):
    if (run.get('id') != int(run_id) or run.get('run_attempt') != int(attempt) or
            run.get('repository', {}).get('full_name') != repository or
            run.get('head_repository', {}).get('full_name') != repository or
            run.get('path', '').split('@')[0] != '.github/workflows/ci.yml' or
            run.get('event') not in ('push', 'workflow_dispatch') or run.get('head_branch') != branch or
            run.get('status') != 'completed' or run.get('conclusion') != 'success' or
            not SHA.fullmatch(run.get('head_sha', ''))):
        raise ValueError('Choose a completed successful default-branch QA CI run from this repository')
    for name in ('QA gate', 'Package tested release', 'Deploy and validate QA release'):
        matching = [job for job in jobs if job.get('name') == name]
        if len(matching) != 1 or matching[0].get('conclusion') != 'success':
            raise ValueError(f'Required QA job did not succeed: {name}')
    return run['head_sha']


def inspect_request(env, github):
    repository, branch, _ = release_context(env)
    if env.get('GITHUB_EVENT_NAME') != 'workflow_dispatch':
        raise ValueError('Production delivery requires an explicit manual workflow dispatch')
    require_reviewers(github.get('environments/production'))
    action = env.get('PROD_ACTION', '')
    if action == 'rollback':
        candidate = env.get('PROD_CANDIDATE_RELEASE_ID', '')
        if not RELEASE_ID.fullmatch(candidate):
            raise ValueError('Rollback requires the full currently deployed candidate release ID')
        return {'action': action, 'releaseId': candidate}
    if action != 'promote' or env.get('PROD_MIGRATION_MODE') not in ('verify', 'apply'):
        raise ValueError('Choose promote/rollback and a supported migration mode')
    run_id, attempt = positive(env.get('PROD_QA_RUN_ID')), positive(env.get('PROD_QA_RUN_ATTEMPT'))
    run = github.get(f'actions/runs/{run_id}')
    jobs = []
    page = 1
    while True:
        batch = github.get(f'actions/runs/{run_id}/attempts/{attempt}/jobs?per_page=100&page={page}')['jobs']
        jobs.extend(batch)
        if len(batch) < 100:
            break
        page += 1
    commit = trusted_run(run, jobs, repository, branch, run_id, attempt)
    release_id = f'{commit}-{run_id}-{attempt}'
    return {'action': action, 'repository': repository, 'commit': commit, 'releaseId': release_id,
            'qaRunId': run_id, 'qaRunAttempt': attempt, 'migrationMode': env['PROD_MIGRATION_MODE'],
            'releaseArtifact': 'release-' + release_id, 'qaArtifact': f'qa-deployment-{run_id}-{attempt}'}


def verify_artifacts(request, artifact, evidence):
    artifact, evidence = Path(artifact), Path(evidence)
    manifest = json.loads((artifact / 'manifest.json').read_text())
    archive_digest = sha256(artifact / 'release.tar.gz')
    manifest_digest = sha256(artifact / 'manifest.json')
    validate_manifest(manifest, request['releaseId'], request['commit'], archive_digest)
    if (manifest.get('repository') != request['repository'] or manifest.get('ciRunId') != request['qaRunId'] or
            manifest.get('ciRunAttempt') != request['qaRunAttempt']):
        raise ValueError('Release manifest belongs to another repository/run/attempt')
    deployment = json.loads((evidence / 'qa-deployment/deploy.json').read_text())
    finalized = json.loads((evidence / 'qa-deployment/finalize.json').read_text())
    validation = json.loads((evidence / 'qa-hosted/public/validation.json').read_text())
    identity = {'commit': request['commit'], 'releaseId': request['releaseId'], 'archiveSha256': archive_digest}
    if (any(deployment.get(key) != value for key, value in identity.items()) or
            deployment.get('manifestSha256') != manifest_digest or
            finalized != {'releaseId': request['releaseId'], 'state': 'validated'}):
        raise ValueError('QA activation/finalization does not match the downloaded artifact')
    if (validation.get('target') != QA_ORIGIN or validation.get('valid') is not True or
            validation.get('deployedRevisionVerified') is not True or
            validation.get('tests') != 71 or validation.get('passed') != 71 or
            validation.get('failed') != 0 or validation.get('skipped') != 0 or
            validation.get('cleanup', {}).get('failed') != 0 or
            not isinstance(validation.get('cleanup', {}).get('checked'), int) or validation['cleanup']['checked'] < 1 or
            any(validation.get('release', {}).get(key) != value for key, value in identity.items()) or
            validation.get('release', {}).get('environment') != 'qa' or
            validation.get('release', {}).get('phpVersion') != PHP_MINOR):
        raise ValueError('QA hosted tests, release proof or fixture recovery are incomplete')
    qa_ref = validation.get('release', {}).get('supabaseProjectRef', '')
    if not re.fullmatch(r'[a-z]{20}', qa_ref):
        raise ValueError('QA backend identity is missing')
    with tempfile.TemporaryDirectory(prefix='promotion-package-') as temporary:
        safe_extract(artifact / 'release.tar.gz', temporary)
        if sha256(Path(temporary) / 'composer.lock') != manifest.get('composerLockSha256'):
            raise ValueError('Packaged Composer lock checksum mismatch')
        migration_plan(temporary, manifest)
    return {**request, 'archiveSha256': archive_digest, 'manifestSha256': manifest_digest,
            'qaSupabaseProjectRef': qa_ref}


def outputs(values):
    if os.environ.get('GITHUB_OUTPUT'):
        with open(os.environ['GITHUB_OUTPUT'], 'a') as stream:
            for key, value in values.items():
                stream.write(f'{key}={value}\n')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('command', choices=['inspect', 'verify', 'approval'])
    args = parser.parse_args()
    repository, _, _ = release_context(os.environ)
    github = GitHub(repository, os.environ['GITHUB_TOKEN'])
    output = Path('build/production')
    output.mkdir(parents=True, exist_ok=True)
    if args.command == 'approval':
        require_approval(github.get('environments/production'),
                         github.get(f"actions/runs/{positive(os.environ.get('GITHUB_RUN_ID'))}/approvals"))
        print('Recorded production environment approval verified.')
        return
    if args.command == 'inspect':
        request = inspect_request(os.environ, github)
        json_write(output / 'request.json', request)
    else:
        request = json.loads((output / 'request.json').read_text())
        request = verify_artifacts(request, output / 'release', output / 'qa-evidence')
        for field, setting in [('releaseId', 'PREPARED_RELEASE_ID'), ('archiveSha256', 'PREPARED_ARCHIVE_SHA256'),
                               ('manifestSha256', 'PREPARED_MANIFEST_SHA256')]:
            if os.environ.get(setting) and os.environ[setting] != request[field]:
                raise ValueError('Selected release changed after the approval request was prepared')
        json_write(output / 'verified-release.json', request)
    outputs(request)
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'], 'a') as summary:
            summary.write('## Production release request\n\n```json\n' + json.dumps(request, indent=2) + '\n```\n')
    print(json.dumps(request))


if __name__ == '__main__':
    main()
