import copy
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch
import contextlib

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'scripts/cd'))
from package_release import assemble
from release_lib import json_write, sha256
from prod_deploy import ProductionDeployer, dispatch
from production_config import PROD_ORIGIN, check_production_environment
from production_db import database_environment, migration_plan
from production_release import trusted_run, require_approval, require_reviewers, verify_artifacts, inspect_request
from production_checks import check, get, NoRedirect
from ssh_qa import Transport

REPO = Path(__file__).resolve().parents[2]
COMMIT = 'a' * 40
REF = 'c' * 20
BASELINE = 'bootstrap-' + 'b' * 12 + '-20261211000000'


def put(root, name, value):
    target = root / name
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(value)
    return target


def artifact(base, run='100', commit=COMMIT):
    stage = base / ('source-' + run)
    stage.mkdir()
    for name in ['app/Config/Paths.php', 'public/index.php', 'vendor/autoload.php', 'spark']:
        put(stage, name, '<?php // fixture')
    put(stage, 'composer.json', '{"require":{}}')
    put(stage, 'composer.lock', '{"packages":[]}')
    for name in ['20261204000100_atomic_library_loans.sql', 'cd-policy.json']:
        put(stage, 'supabase/migrations/' + name, (REPO / 'supabase/migrations' / name).read_text())
    output = base / ('artifact-' + run)
    manifest = assemble(stage, output, commit, run, '1', 'owner/repo')
    return stage, output, manifest


class ProductionTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='production-cd-test-')
        self.addCleanup(self.temporary.cleanup)
        self.base = Path(self.temporary.name)
        self.root = self.base / 'production'
        for name in ['releases/' + BASELINE, 'incoming', 'shared/writable', 'shared/uploads']:
            (self.root / name).mkdir(parents=True, exist_ok=True)
        put(self.root, 'shared/layout-v1.json', '{}')
        put(self.root, 'shared/.env', f'APP_ENV=production\nCI_ENVIRONMENT=production\nCI_BASE_URL={PROD_ORIGIN}/\nSUPABASE_URL=https://{REF}.supabase.co\n')
        put(self.root, 'shared/uploads/keep.png', 'original-production-upload')
        (self.root / 'current').symlink_to('releases/' + BASELINE)
        self.events = []
        self.database = SimpleNamespace(
            backup=lambda *args: self.events.append('backup') or {'archiveReadable': True, 'sha256': 'd' * 64},
            migrate=lambda *args: self.events.append('migration') or [{'state': 'verified'}])
        self.deployer = ProductionDeployer(self.root, restart=lambda: self.events.append('restart'),
            platform_check=lambda path: self.events.append('platform'), database_factory=lambda ref: self.database)

    def candidate(self, run='100', commit=COMMIT):
        _, output, manifest = artifact(self.base, run, commit)
        for kind, name in [('manifest', 'manifest.json'), ('archive', 'release.tar.gz')]:
            self.deployer.upload(manifest['releaseId'], kind, sha256(output / name), io.BytesIO((output / name).read_bytes()))
        return (manifest['releaseId'], commit, manifest['archiveSha256'], sha256(output / 'manifest.json'),
                REF, 'verify', self.deployer.current().name, run + '-1')

    def test_promote_backup_schema_activation_finalize_and_rollback_preserve_data(self):
        args = self.candidate()
        result = self.deployer.deploy(*args)
        self.assertEqual(self.events, ['platform', 'backup', 'migration', 'restart'])
        self.assertEqual(result['state'], 'awaiting_validation')
        self.assertEqual(self.deployer.status()['identity']['archiveSha256'], args[2])
        self.assertEqual((self.deployer.current() / 'public/uploads/keep.png').read_text(), 'original-production-upload')
        self.assertEqual(self.deployer.finalize(args[0])['state'], 'validated')
        # Retry after a lost response retains the original predecessor and takes no new backup.
        replay = (*args[:6], args[0], args[7])
        self.assertEqual(self.deployer.deploy(*replay)['state'], 'already_current')
        self.assertTrue(self.deployer.rollback(args[0])['rolledBack'])
        self.assertEqual(self.deployer.current().name, BASELINE)
        self.assertFalse(self.deployer.rollback(args[0])['rolledBack'])

    def test_backup_failure_or_unreadable_backup_never_runs_sql_or_activates(self):
        args = self.candidate()
        self.database.backup = lambda *args: {'archiveReadable': False}
        with self.assertRaises(ValueError):
            self.deployer.deploy(*args)
        self.assertEqual(self.events, ['platform'])
        self.assertEqual(self.deployer.current().name, BASELINE)
        self.database.backup = lambda *args: (_ for _ in ()).throw(RuntimeError('disk full'))
        with self.assertRaises(RuntimeError):
            self.deployer.deploy(*args)
        self.assertNotIn('migration', self.events)

    def test_sql_failure_keeps_previous_release_active(self):
        args = self.candidate()
        self.database.migrate = lambda *args: (_ for _ in ()).throw(RuntimeError('injected SQL failure'))
        with self.assertRaises(RuntimeError):
            self.deployer.deploy(*args)
        self.assertEqual(self.deployer.current().name, BASELINE)
        self.assertNotIn('restart', self.events)

    def test_restart_failure_restores_predecessor_and_restarts_it(self):
        args = self.candidate()
        calls = []
        def restart():
            calls.append(True)
            if len(calls) == 1:
                raise RuntimeError('injected service failure')
        self.deployer.restart = restart
        with self.assertRaisesRegex(RuntimeError, 'previous link restored'):
            self.deployer.deploy(*args)
        self.assertEqual(self.deployer.current().name, BASELINE)
        self.assertEqual(len(calls), 2)

    def test_stale_activation_and_late_rollback_preserve_newer_release(self):
        first, stale = self.candidate(), self.candidate('101', 'b' * 40)
        self.deployer.deploy(*first)
        with self.assertRaisesRegex(ValueError, 'stale'):
            self.deployer.deploy(*stale)
        second = (*stale[:6], first[0], stale[7])
        self.deployer.deploy(*second)
        self.assertFalse(self.deployer.rollback(first[0])['rolledBack'])
        self.assertEqual(self.deployer.current().name, second[0])
        older = (*first[:6], second[0], first[7])
        with self.assertRaisesRegex(ValueError, 'explicit rollback'):
            self.deployer.deploy(*older)

    def test_wrong_environment_backend_and_arbitrary_commands_are_rejected(self):
        args = self.candidate()
        path = self.root / 'shared/.env'
        path.write_text(path.read_text().replace('APP_ENV=production', 'APP_ENV=qa'))
        with self.assertRaises(ValueError):
            self.deployer.deploy(*args)
        self.assertFalse(self.events)
        for arguments in [[], ['bash'], ['status', 'extra'], ['deploy', '../qa'], ['rollback', '../../production']]:
            with self.assertRaises(ValueError):
                dispatch(self.deployer, arguments, io.BytesIO())

    def test_migrations_require_exact_artifact_and_installed_helper_approval(self):
        stage, _, manifest = artifact(self.base)
        self.assertEqual(len(migration_plan(stage, manifest)), 1)
        migration = stage / next(iter(manifest['migrations']))
        migration.write_text(migration.read_text() + '\n-- modified\n')
        with self.assertRaises(ValueError):
            migration_plan(stage, manifest)
        manifest['migrations'][migration.relative_to(stage).as_posix()] = sha256(migration)
        with self.assertRaisesRegex(ValueError, 'not approved'):
            migration_plan(stage, manifest)

    def test_database_configuration_rejects_other_projects_and_transaction_pooling(self):
        cert = put(self.base, 'certificate.crt', 'fixture-public-cert')
        binaries = self.base / 'pg-bin'
        for tool in ['psql', 'pg_dump', 'pg_restore']:
            put(binaries, tool, 'fixture')
        values = f'PGHOST=db.{REF}.supabase.co\nPGPORT=5432\nPGUSER=postgres\nPGDATABASE=postgres\nPGPASSWORD=private-test-password\nPGSSLMODE=verify-full\nPGSSLROOTCERT={cert}\nPG_BIN_DIR={binaries}\n'
        path = put(self.base, 'database.env', values)
        path.chmod(0o640)
        real_stat = Path.stat
        def as_root(file, *args, **kwargs):
            value = real_stat(file, *args, **kwargs)
            return SimpleNamespace(st_uid=0, st_gid=os.getgid(), st_mode=value.st_mode) if file == path else value
        with patch.object(Path, 'stat', as_root), patch('production_db.grp.getgrnam', return_value=SimpleNamespace(gr_gid=os.getgid())):
            environment, _ = database_environment(path, REF)
            self.assertEqual(environment['PGHOST'], f'db.{REF}.supabase.co')
            for old, new in [(REF, 'z' * 20), ('PGPORT=5432', 'PGPORT=6543'), ('verify-full', 'require')]:
                path.write_text(values.replace(old, new))
                with self.assertRaises(ValueError):
                    database_environment(path, REF)
            path.write_text(values)
            path.chmod(0o644)
            with self.assertRaises(ValueError):
                database_environment(path, REF)

    def test_production_bootstrap_installs_its_own_helpers_and_preserves_existing_app(self):
        import bootstrap_qa
        legacy = self.base / 'legacy-production'
        for name in ['app/Config/Paths.php', 'public/index.php', 'vendor/autoload.php', 'spark', 'composer.json', 'composer.lock']:
            put(legacy, name, 'existing production application')
        put(legacy, '.env', (self.root / 'shared/.env').read_text())
        put(legacy, 'writable/keep.txt', 'production runtime')
        put(legacy, 'public/uploads/keep.png', 'production image')
        installed = self.base / 'production-helpers'
        helpers = ['release_lib.py', 'qa_deploy.py', 'production_config.py', 'production_db.py', 'prod_deploy.py']
        with patch.object(bootstrap_qa.os, 'geteuid', return_value=0), \
             patch.object(bootstrap_qa.os, 'chown'), patch.object(bootstrap_qa.os, 'lchown'), \
             patch.object(bootstrap_qa.pwd, 'getpwnam', return_value=SimpleNamespace(pw_uid=os.getuid())), \
             patch.object(bootstrap_qa.grp, 'getgrnam', return_value=SimpleNamespace(gr_gid=os.getgid())), \
             patch.object(bootstrap_qa.shutil, 'which', return_value='/usr/bin/setfacl'), \
             patch.object(bootstrap_qa.subprocess, 'check_output', return_value=COMMIT + '\n'), \
             patch.object(bootstrap_qa.subprocess, 'run'), \
             patch.object(sys, 'argv', ['bootstrap_production.py', '--production-project-ref', REF]), \
             contextlib.redirect_stdout(io.StringIO()):
            bootstrap_qa.main(root=legacy, install_root=installed, environment_check=check_production_environment,
                              helper_files=helpers, project_option='--production-project-ref')
        self.assertTrue(all((installed / name).is_file() for name in helpers))
        self.assertEqual((legacy / 'current/writable/keep.txt').read_text(), 'production runtime')
        self.assertEqual((legacy / 'current/public/uploads/keep.png').read_text(), 'production image')
        self.assertEqual((legacy / 'app/Config/Paths.php').read_text(), 'existing production application')


class ProvenanceTests(unittest.TestCase):
    def test_dispatch_inspection_rejects_other_refs_and_malformed_run_ids(self):
        with tempfile.TemporaryDirectory() as temporary:
            event = put(Path(temporary), 'event.json', json.dumps({'repository': {'default_branch': 'master'}}))
            env = {'GITHUB_EVENT_PATH': str(event), 'GITHUB_REPOSITORY': 'owner/repo', 'GITHUB_SHA': COMMIT,
                   'GITHUB_REF': 'refs/heads/master', 'GITHUB_EVENT_NAME': 'workflow_dispatch',
                   'PROD_ACTION': 'promote', 'PROD_QA_RUN_ID': '100', 'PROD_QA_RUN_ATTEMPT': '1', 'PROD_MIGRATION_MODE': 'verify'}
            run = {'id': 100, 'run_attempt': 1, 'repository': {'full_name': 'owner/repo'},
                   'head_repository': {'full_name': 'owner/repo'}, 'path': '.github/workflows/ci.yml',
                   'event': 'push', 'head_branch': 'master', 'status': 'completed', 'conclusion': 'success', 'head_sha': COMMIT}
            jobs = {'jobs': [{'name': name, 'conclusion': 'success'} for name in
                    ['QA gate', 'Package tested release', 'Deploy and validate QA release']]}
            def api(path):
                if path == 'environments/production':
                    return {'id': 1, 'name': 'production', 'protection_rules': [{'type': 'required_reviewers', 'reviewers': ['operator']}]}
                return jobs if '/jobs?' in path else run
            github = SimpleNamespace(get=api)
            self.assertEqual(inspect_request(env, github)['releaseId'], COMMIT + '-100-1')
            for change in [{'GITHUB_REF': 'refs/heads/feature'}, {'GITHUB_EVENT_NAME': 'pull_request'},
                           {'PROD_QA_RUN_ID': '100;command'}, {'PROD_QA_RUN_ATTEMPT': '../1'},
                           {'PROD_ACTION': 'shell'}, {'PROD_MIGRATION_MODE': 'reset'}]:
                with self.assertRaises(ValueError):
                    inspect_request({**env, **change}, github)
            request = inspect_request({**env, 'PROD_ACTION': 'rollback', 'PROD_CANDIDATE_RELEASE_ID': COMMIT + '-100-1'}, github)
            self.assertEqual(request['action'], 'rollback')

    def test_trusted_run_rejects_forks_prs_skips_and_other_attempts(self):
        run = {'id': 100, 'run_attempt': 1, 'repository': {'full_name': 'owner/repo'},
               'head_repository': {'full_name': 'owner/repo'}, 'path': '.github/workflows/ci.yml',
               'event': 'push', 'head_branch': 'master', 'status': 'completed', 'conclusion': 'success', 'head_sha': COMMIT}
        jobs = [{'name': name, 'conclusion': 'success'} for name in
                ['QA gate', 'Package tested release', 'Deploy and validate QA release']]
        self.assertEqual(trusted_run(run, jobs, 'owner/repo', 'master', '100', '1'), COMMIT)
        for change in [{'event': 'pull_request'}, {'head_repository': {'full_name': 'fork/repo'}},
                       {'head_branch': 'feature'}, {'run_attempt': 2}, {'conclusion': 'failure'},
                       {'path': '.github/workflows/other.yml'}]:
            with self.assertRaises(ValueError):
                trusted_run({**run, **change}, jobs, 'owner/repo', 'master', '100', '1')
        with self.assertRaises(ValueError):
            trusted_run(run, [*jobs[:2], {**jobs[2], 'conclusion': 'skipped'}], 'owner/repo', 'master', '100', '1')

    def test_environment_and_actual_review_are_both_required(self):
        environment = {'id': 1, 'name': 'production', 'protection_rules': [
            {'type': 'required_reviewers', 'reviewers': [{'type': 'User', 'reviewer': {'login': 'reviewer'}}]}]}
        review = {'state': 'approved', 'environments': [{'id': 1, 'name': 'production'}]}
        require_approval(environment, [review])
        for changes in [{'protection_rules': []}, {'name': 'qa'}]:
            with self.assertRaises(ValueError):
                require_reviewers({**environment, **changes})
        for reviews in [[], [{**review, 'state': 'rejected'}],
                        [{**review, 'environments': [{'id': 2, 'name': 'qa'}]}]]:
            with self.assertRaises(ValueError):
                require_approval(environment, reviews)

    def test_promotion_requires_matching_qa_receipts_and_complete_passing_proof(self):
        with tempfile.TemporaryDirectory(prefix='provenance-test-') as temporary:
            base = Path(temporary)
            _, output, manifest = artifact(base)
            evidence = base / 'evidence'
            request = {'releaseId': manifest['releaseId'], 'commit': COMMIT, 'repository': 'owner/repo',
                       'qaRunId': '100', 'qaRunAttempt': '1'}
            identity = {key: manifest[key] for key in ['commit', 'releaseId', 'archiveSha256']}
            put(evidence, 'qa-deployment/deploy.json', json.dumps({**identity, 'manifestSha256': sha256(output / 'manifest.json')}))
            put(evidence, 'qa-deployment/finalize.json', json.dumps({'releaseId': manifest['releaseId'], 'state': 'validated'}))
            proof = {'target': 'https://perpus-qa.sekolahbinekas.sch.id', 'valid': True,
                     'deployedRevisionVerified': True, 'tests': 71, 'passed': 71, 'failed': 0, 'skipped': 0,
                     'cleanup': {'checked': 73, 'failed': 0},
                     'release': {**identity, 'environment': 'qa', 'phpVersion': '8.4', 'supabaseProjectRef': 'b' * 20}}
            path = put(evidence, 'qa-hosted/public/validation.json', json.dumps(proof))
            self.assertEqual(verify_artifacts(request, output, evidence)['archiveSha256'], manifest['archiveSha256'])
            for change in [{'deployedRevisionVerified': False}, {'passed': 70}, {'skipped': 1},
                           {'cleanup': {'checked': 73, 'failed': 1}}, {'release': {**proof['release'], 'commit': 'f' * 40}}]:
                path.write_text(json.dumps({**proof, **change}))
                with self.assertRaises(ValueError):
                    verify_artifacts(request, output, evidence)
            path.write_text(json.dumps(proof))
            with self.assertRaises(ValueError):
                verify_artifacts({**request, 'repository': 'other/repo'}, output, evidence)
            (output / 'release.tar.gz').write_bytes(b'tampered')
            with self.assertRaises(ValueError):
                verify_artifacts(request, output, evidence)

    def test_readonly_checks_pin_identity_backend_runtime_and_allowed_paths(self):
        identity = {'commit': COMMIT, 'releaseId': COMMIT + '-100-1', 'archiveSha256': 'd' * 64}
        metadata = {**identity, 'status': 'ok', 'environment': 'production', 'phpVersion': '8.4', 'supabaseProjectRef': REF}
        calls = []
        def fetch(path, limit):
            calls.append(path)
            return json.dumps(metadata).encode() if path == '/health/release' else b'<form id="loginForm">'
        self.assertTrue(check(identity, REF, fetch)['passed'])
        self.assertEqual(calls, ['/health/release', '/login'])
        for key in ['commit', 'releaseId', 'archiveSha256', 'environment', 'phpVersion', 'supabaseProjectRef']:
            value = metadata[key]
            metadata[key] = 'wrong'
            with self.assertRaises(ValueError):
                check(identity, REF, fetch)
            metadata[key] = value
        with self.assertRaises(ValueError):
            get('/peminjaman-perpustakaan/add', 100)
        self.assertIsNone(NoRedirect().redirect_request(None, None, 302, '', {}, 'https://other.example'))
        self.assertFalse(check(None, REF, fetch)['releaseIdentityVerified'])  # Legacy bootstrap rollback.

    def test_ssh_transport_ignores_other_identities_and_hides_remote_failure_output(self):
        import base64
        with tempfile.TemporaryDirectory() as temporary:
            transport = Transport(temporary, '-----BEGIN OPENSSH PRIVATE KEY-----\nfixture\n-----END OPENSSH PRIVATE KEY-----',
                '148.135.137.184 ssh-ed25519 ' + base64.b64encode(b'fixture').decode(), label='Production')
            with patch('ssh_qa.subprocess.run', return_value=SimpleNamespace(returncode=1, stdout=b'private-record', stderr=b'private-password')) as run:
                with self.assertRaises(RuntimeError) as error:
                    transport.call(['status'])
                self.assertNotIn('private-', str(error.exception))
                arguments = run.call_args.args[0]
                self.assertIn('IdentityAgent=none', arguments)
                self.assertEqual(arguments[1:3], ['-F', '/dev/null'])

    def test_automatic_recovery_never_undoes_an_unchanged_previously_validated_release(self):
        import ssh_production
        with tempfile.TemporaryDirectory() as temporary:
            public = Path(temporary)
            json_write(public / 'intent.json', {'releaseId': COMMIT + '-100-1', 'rollbackOnFailure': False})
            with patch.object(ssh_production, 'PUBLIC', public), \
                 patch.object(ssh_production, 'Transport') as transport, \
                 patch.dict(os.environ, {'PROD_SUPABASE_PROJECT_REF': REF}), \
                 patch.object(sys, 'argv', ['ssh_production.py', 'rollback', '--release-id', COMMIT + '-100-1', '--automatic']), \
                 contextlib.redirect_stdout(io.StringIO()):
                ssh_production.main()
            transport.assert_not_called()
            self.assertEqual(json.loads((public / 'rollback.json').read_text())['reason'],
                             'previously_validated_release_was_unchanged')
