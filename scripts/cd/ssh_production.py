"""Runner transport for approved production promotions and conditional rollbacks."""
import argparse
import json
import os
from pathlib import Path
import re
import tempfile
from release_lib import RELEASE_ID, json_write, sha256, validate_manifest
from ssh_qa import Transport
from production_checks import run as check_production

PUBLIC = Path('build/production/public')


def save(name, value):
    PUBLIC.mkdir(parents=True, exist_ok=True)
    json_write(PUBLIC / (name + '.json'), value)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('command', choices=['deploy', 'status', 'finalize', 'rollback'])
    parser.add_argument('--release-id')
    parser.add_argument('--strict', action='store_true')
    parser.add_argument('--automatic', action='store_true')
    args = parser.parse_args()
    os.umask(0o077)
    project_ref = os.environ.get('PROD_SUPABASE_PROJECT_REF', '')
    if not re.fullmatch(r'[a-z]{20}', project_ref):
        raise ValueError('Set the production Supabase reference')
    intent_path = PUBLIC / 'intent.json'
    if args.command == 'rollback' and args.automatic and intent_path.is_file():
        intent = json.loads(intent_path.read_text())
        if intent.get('rollbackOnFailure') is False:
            result = {'rolledBack': False, 'reason': 'previously_validated_release_was_unchanged'}
            save('rollback', result)
            print(json.dumps(result))
            return
    with tempfile.TemporaryDirectory(prefix='production-ssh-') as temporary:
        transport = Transport(temporary, os.environ.get('PROD_SSH_PRIVATE_KEY', ''),
                              os.environ.get('PROD_SSH_KNOWN_HOSTS', ''), timeout=1800, label='Production')
        if args.command == 'deploy':
            release = json.loads(Path('build/production/verified-release.json').read_text())
            if project_ref == release.get('qaSupabaseProjectRef'):
                raise ValueError('Production and QA must use different Supabase projects')
            folder = Path('build/production/release')
            manifest = json.loads((folder / 'manifest.json').read_text())
            validate_manifest(manifest, release['releaseId'], release['commit'], release['archiveSha256'])
            if (sha256(folder / 'release.tar.gz') != release['archiveSha256'] or
                    sha256(folder / 'manifest.json') != release['manifestSha256']):
                raise ValueError('Production release changed before SSH upload')
            before = transport.call(['status'])
            save('intent', {'releaseId': release['releaseId'], 'before': before,
                            'rollbackOnFailure': before['releaseId'] != release['releaseId'] or
                                                 before.get('validationState') != 'validated'})
            transport.call(['upload', release['releaseId'], 'manifest', release['manifestSha256']], folder / 'manifest.json')
            transport.call(['upload', release['releaseId'], 'archive', release['archiveSha256']], folder / 'release.tar.gz')
            operation = os.environ.get('GITHUB_RUN_ID', '') + '-' + os.environ.get('GITHUB_RUN_ATTEMPT', '')
            result = transport.call(['deploy', release['releaseId'], release['commit'], release['archiveSha256'],
                                     release['manifestSha256'], project_ref, release['migrationMode'], before['releaseId'], operation])
        elif args.command == 'status':
            result = transport.call(['status'])
        else:
            if not RELEASE_ID.fullmatch(args.release_id or ''):
                raise ValueError('A full candidate release ID is required')
            result = transport.call([args.command, args.release_id])
            if args.command == 'rollback':
                after = transport.call(['status'])
                intent = PUBLIC / 'intent.json'
                before = json.loads(intent.read_text())['before'] if intent.is_file() else None
                expected = result.get('previousRelease') or (before or {}).get('releaseId')
                if not expected or after['releaseId'] != expected:
                    save('rollback', {**result, 'restoredVerified': False})
                    raise ValueError('Production is not the recorded predecessor; inspect status without overriding a newer release')
                check_production(after.get('identity'), project_ref, 'rollback-checks')
                result.update(restoredVerified=True, status=after)
                if args.strict and not result.get('rolledBack') and result.get('reason') != 'candidate_not_current':
                    raise ValueError('Requested rollback did not have an activation journal')
        save(args.command, result)
        print(json.dumps(result))


if __name__ == '__main__':
    main()
