import base64
import contextlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'scripts/cd'))
from release_lib import safe_extract, sha256, json_write, QA_ORIGIN, check_qa_environment
from package_release import snapshot, assemble
from qa_deploy import Deployer, dispatch
from ssh_qa import validate_known_hosts
from check_default_head import release_context
import bootstrap_qa

COMMIT = 'a' * 40
REF = 'b' * 20


def put(root, name, value='fixture'):
    path = root / name
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(value)
    return path


def app_fixture(root):
    for name in ['app/Config/Paths.php', 'public/index.php', 'spark', 'vendor/autoload.php']:
        put(root, name, '<?php // fixture')
    put(root, 'composer.json', '{"require":{}}')
    put(root, 'composer.lock', '{"packages":[]}')
    put(root, 'supabase/migrations/20261204000100_fixture.sql', '-- fixture')


class ReleaseTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='qa-release-test-')
        self.addCleanup(self.temporary.cleanup)
        self.base = Path(self.temporary.name)
        self.root = self.base / 'qa'
        self.root.mkdir()
        for name in ['shared/writable', 'shared/uploads', 'incoming', 'releases/bootstrap-fixture']:
            (self.root / name).mkdir(parents=True)
        self.env_text = f'APP_ENV=qa\nCI_ENVIRONMENT=production\nCI_BASE_URL={QA_ORIGIN}/\nSUPABASE_URL=https://{REF}.supabase.co\nSUPABASE_SERVICE_ROLE_KEY=server-only-key\n'
        put(self.root, 'shared/.env', self.env_text)
        put(self.root, 'shared/writable/keep.txt', 'session-and-cache-data')
        put(self.root, 'shared/uploads/keep.png', 'website-upload')
        put(self.root, 'shared/layout-v1.json', '{}')
        (self.root / 'current').symlink_to('releases/bootstrap-fixture')
        self.restarts = []
        self.platforms = []
        self.deployer = Deployer(self.root, restart=lambda: self.restarts.append(True),
                                 platform_check=lambda path: self.platforms.append(path))

    def artifact(self, commit=COMMIT, run='41'):
        stage = self.base / ('stage-' + run)
        stage.mkdir()
        app_fixture(stage)
        output = self.base / ('artifact-' + run)
        manifest = assemble(stage, output, commit, run, '1', 'owner/repository')
        release_id = manifest['releaseId']
        manifest_digest = sha256(output / 'manifest.json')
        for kind, name in [('manifest', 'manifest.json'), ('archive', 'release.tar.gz')]:
            self.deployer.upload(release_id, kind, sha256(output / name), io.BytesIO((output / name).read_bytes()))
        return release_id, commit, manifest['archiveSha256'], manifest_digest, REF

    def test_activate_finalize_and_preserve_server_owned_data(self):
        args = self.artifact()
        result = self.deployer.deploy(*args)
        release = self.deployer.current()
        self.assertEqual(result['state'], 'awaiting_validation')
        self.assertEqual(release.name, args[0])
        self.assertEqual((release / '.env').read_text(), self.env_text)
        self.assertEqual((release / 'writable/keep.txt').read_text(), 'session-and-cache-data')
        self.assertEqual((release / 'public/uploads/keep.png').read_text(), 'website-upload')
        self.assertEqual(release.stat().st_mode & 0o777, 0o755)
        self.assertEqual((release / 'deployment.json').stat().st_mode & 0o777, 0o644)
        self.assertEqual(len(self.restarts), 1)
        self.assertEqual(self.deployer.finalize(args[0])['state'], 'validated')
        # Lost-response/replayed deployment must retain the original rollback target.
        self.assertEqual(self.deployer.deploy(*args)['state'], 'already_current')
        self.deployer.rollback(args[0])
        self.assertEqual(self.deployer.current().name, 'bootstrap-fixture')

    def test_rollback_uses_compare_and_swap_to_preserve_a_newer_release(self):
        first = self.artifact()
        second = self.artifact('c' * 40, '42')
        self.deployer.deploy(*first)
        self.deployer.deploy(*second)
        self.assertFalse(self.deployer.rollback(first[0])['rolledBack'])
        self.assertEqual(self.deployer.current().name, second[0])
        self.deployer.rollback(second[0])
        self.assertEqual(self.deployer.current().name, first[0])

    def test_failed_restart_restores_previous_release(self):
        args = self.artifact()
        calls = []
        def restart():
            calls.append(True)
            if len(calls) == 1:
                raise RuntimeError('injected restart failure')
        self.deployer.restart = restart
        with self.assertRaisesRegex(RuntimeError, 'activation failed'):
            self.deployer.deploy(*args)
        self.assertEqual(len(calls), 2)
        self.assertEqual(self.deployer.current().name, 'bootstrap-fixture')
        self.assertEqual((self.root / 'shared/.env').read_text(), self.env_text)

    def test_platform_failure_never_activates_candidate(self):
        args = self.artifact()
        self.deployer.platform_check = lambda _: (_ for _ in ()).throw(RuntimeError('wrong PHP'))
        with self.assertRaisesRegex(RuntimeError, 'wrong PHP'):
            self.deployer.deploy(*args)
        self.assertEqual(self.deployer.current().name, 'bootstrap-fixture')
        self.assertFalse(self.restarts)

    def test_platform_check_uses_php84_without_changing_the_global_php_default(self):
        # This VPS has PHP 8.2 as /usr/bin/php. Both operations must select 8.4.
        with patch('qa_deploy.subprocess.run', side_effect=[
                SimpleNamespace(returncode=0, stdout='8.4'), SimpleNamespace(returncode=0)]) as run:
            Deployer.check_platform(self.root)
        calls = [call.args[0] for call in run.call_args_list]
        self.assertEqual([command[0] for command in calls], ['/usr/bin/php8.4', '/usr/bin/php8.4'])
        self.assertEqual(calls[1][1:], ['spark', 'cache:clear'])
        for version in ['8.2', '8.3', '8.5']:
            with patch('qa_deploy.subprocess.run', return_value=SimpleNamespace(returncode=0, stdout=version)) as run:
                with self.assertRaisesRegex(RuntimeError, '8.4'):
                    Deployer.check_platform(self.root)
                self.assertEqual(run.call_count, 1)  # Wrong runtime cannot clear the shared cache.

    def test_corrupt_archive_and_manifest_cannot_activate(self):
        for name in ['release.tar.gz', 'manifest.json']:
            with self.subTest(name=name):
                args = self.artifact(run='51' if name == 'manifest.json' else '50')
                (self.root / 'incoming' / args[0] / name).write_bytes(b'tampered')
                with self.assertRaisesRegex(ValueError, 'checksum mismatch'):
                    self.deployer.deploy(*args)
                self.assertEqual(self.deployer.current().name, 'bootstrap-fixture')

    def test_wrong_qa_environment_and_backend_are_rejected_before_activation(self):
        args = self.artifact()
        for old, new in [('APP_ENV=qa', 'APP_ENV=production'), (REF, 'z' * 20), (QA_ORIGIN, 'https://production.example.com')]:
            put(self.root, 'shared/.env', self.env_text.replace(old, new))
            with self.assertRaises(ValueError):
                self.deployer.deploy(*args)
            self.assertEqual(self.deployer.current().name, 'bootstrap-fixture')

    def test_upload_checksums_and_release_identity_are_immutable(self):
        args = self.artifact()
        with self.assertRaisesRegex(ValueError, 'checksum mismatch'):
            self.deployer.upload(args[0], 'archive', '0' * 64, io.BytesIO(b'wrong'))
        with self.assertRaisesRegex(ValueError, 'overwritten'):
            import hashlib
            self.deployer.upload(args[0], 'archive', hashlib.sha256(b'different').hexdigest(), io.BytesIO(b'different'))

    def test_forced_ssh_commands_reject_shell_and_path_injection(self):
        for args in [['sh'], ['status', '; rm'], ['upload', '../production', 'archive', 'a' * 64],
                     ['deploy', '../production', COMMIT, '0' * 64, '1' * 64, REF], []]:
            with self.assertRaises(ValueError):
                dispatch(self.deployer, args, io.BytesIO())
        self.assertEqual(dispatch(self.deployer, ['status'], io.BytesIO())['releaseId'], 'bootstrap-fixture')

    def test_archive_rejects_traversal_links_duplicates_and_mutable_paths(self):
        cases = [('../outside', 'file'), ('/outside', 'file'), ('.env', 'file'), ('app/.env.qa', 'file'),
                 ('public/uploads/overwrite.png', 'file'), ('app/link', 'symlink'), ('app/link', 'hardlink')]
        for i, (name, kind) in enumerate(cases):
            archive = self.base / f'unsafe-{i}.tar'
            with tarfile.open(archive, 'w') as target:
                info = tarfile.TarInfo(name)
                if kind != 'file':
                    info.type = tarfile.SYMTYPE if kind == 'symlink' else tarfile.LNKTYPE
                    info.linkname = '/tmp/outside'
                target.addfile(info)
            with self.assertRaises(ValueError):
                safe_extract(archive, self.base / f'out-{i}')
        duplicate = self.base / 'duplicate.tar'
        with tarfile.open(duplicate, 'w') as target:
            target.addfile(tarfile.TarInfo('app/repeated'))
            target.addfile(tarfile.TarInfo('app/repeated'))
        with self.assertRaises(ValueError):
            safe_extract(duplicate, self.base / 'duplicate-out')
        oversized = self.base / 'oversized.tar'
        with tarfile.open(oversized, 'w') as target:
            member = tarfile.TarInfo('app/large')
            member.size = 2
            target.addfile(member, io.BytesIO(b'xx'))
        with self.assertRaisesRegex(ValueError, 'extraction limits'):
            safe_extract(oversized, self.base / 'oversized-out', max_size=1)

    def test_package_is_deterministic_and_contains_no_runtime_configuration(self):
        stage = self.base / 'source'
        stage.mkdir()
        app_fixture(stage)
        first = assemble(stage, self.base / 'one', COMMIT, '71', '1', 'owner/repository')
        second = assemble(stage, self.base / 'two', COMMIT, '71', '1', 'owner/repository')
        self.assertEqual(first['archiveSha256'], second['archiveSha256'])
        self.assertIn('supabase/migrations/20261204000100_fixture.sql', first['migrations'])
        with tarfile.open(self.base / 'one/release.tar.gz') as source:
            names = source.getnames()
            self.assertNotIn('.env', names)
            self.assertNotIn('writable', names)
            self.assertNotIn('public/uploads', names)
        put(stage, '.env', 'secret')
        with self.assertRaises(ValueError):
            assemble(stage, self.base / 'bad', COMMIT, '71', '1', 'owner/repository')

    def test_git_snapshot_uses_tested_blobs_instead_of_dirty_or_untracked_files(self):
        repo = self.base / 'repo'
        repo.mkdir()
        app_fixture(repo)
        put(repo, '.env', 'never-package-this')
        put(repo, 'public/uploads/picture.png', 'server-upload')
        subprocess.run(['git', 'init', '-q', str(repo)], check=True)
        subprocess.run(['git', '-C', str(repo), 'add', '.'], check=True)
        subprocess.run(['git', '-C', str(repo), '-c', 'user.name=QA Test', '-c', 'user.email=qa@example.invalid',
                        '-c', 'core.hooksPath=/dev/null', 'commit', '-qm', 'fixture'], check=True)
        commit = subprocess.check_output(['git', '-C', str(repo), 'rev-parse', 'HEAD'], text=True).strip()
        put(repo, 'app/Config/Paths.php', 'uncommitted')
        put(repo, 'app/untracked.php', 'untracked')
        stage = self.base / 'snapshot'
        stage.mkdir()
        snapshot(repo, commit, stage)
        self.assertEqual((stage / 'app/Config/Paths.php').read_text(), '<?php // fixture')
        self.assertFalse((stage / 'app/untracked.php').exists())
        self.assertFalse((stage / '.env').exists())
        self.assertFalse((stage / 'public/uploads').exists())
        self.assertFalse((stage / 'vendor').exists())

    def test_host_key_pin_rejects_wildcards_other_hosts_and_other_ports(self):
        key = 'ssh-ed25519 ' + base64.b64encode(b'fixture-public-key').decode()
        validate_known_hosts('148.135.137.184 ' + key)
        for host in ['*', 'production.example.com', '[148.135.137.184]:23', '@cert-authority *']:
            with self.assertRaises(ValueError):
                validate_known_hosts(host + ' ' + key)

    def test_release_context_rejects_prs_and_nondefault_branches(self):
        event = put(self.base, 'event.json', json.dumps({'repository': {'default_branch': 'master'}}))
        env = {'GITHUB_EVENT_PATH': str(event), 'GITHUB_REPOSITORY': 'owner/repo', 'GITHUB_SHA': COMMIT,
               'GITHUB_REF': 'refs/heads/master', 'GITHUB_EVENT_NAME': 'push'}
        self.assertEqual(release_context(env), ('owner/repo', 'master', COMMIT))
        for invalid in [{'GITHUB_EVENT_NAME': 'pull_request'}, {'GITHUB_REF': 'refs/heads/feature'},
                        {'GITHUB_SHA': 'HEAD'}, {'GITHUB_REPOSITORY': '../../other'}]:
            with self.assertRaises(ValueError):
                release_context({**env, **invalid})

    def test_bootstrap_preserves_legacy_data_and_is_idempotent(self):
        legacy = self.base / 'legacy'
        legacy.mkdir()
        app_fixture(legacy)
        put(legacy, '.env', self.env_text)
        put(legacy, 'writable/keep.txt', 'runtime')
        put(legacy, 'public/uploads/keep.png', 'image')
        installed = self.base / 'installed-helper'
        with patch.object(bootstrap_qa, 'QA_ROOT', legacy), patch.object(bootstrap_qa, 'INSTALL_ROOT', installed), \
             patch.object(bootstrap_qa.os, 'geteuid', return_value=0), \
             patch.object(bootstrap_qa.os, 'chown'), patch.object(bootstrap_qa.os, 'lchown'), \
             patch.object(bootstrap_qa.pwd, 'getpwnam', return_value=SimpleNamespace(pw_uid=os.getuid())), \
             patch.object(bootstrap_qa.grp, 'getgrnam', return_value=SimpleNamespace(gr_gid=os.getgid())), \
             patch.object(bootstrap_qa.shutil, 'which', return_value='/usr/bin/setfacl'), \
             patch.object(bootstrap_qa.subprocess, 'check_output', return_value=COMMIT + '\n'), \
             patch.object(bootstrap_qa.subprocess, 'run'), \
             patch.object(sys, 'argv', ['bootstrap_qa.py', '--qa-project-ref', REF]), \
             contextlib.redirect_stdout(io.StringIO()):
            bootstrap_qa.main()
            self.assertEqual((legacy / 'current/.env').read_text(), self.env_text)
            self.assertEqual((legacy / 'current/writable/keep.txt').read_text(), 'runtime')
            self.assertEqual((legacy / 'current/public/uploads/keep.png').read_text(), 'image')
            self.assertEqual((legacy / 'public/uploads/keep.png').read_text(), 'image')
            put(legacy, 'shared/uploads/new.png', 'new-data')
            bootstrap_qa.main()
            self.assertEqual((legacy / 'shared/uploads/new.png').read_text(), 'new-data')


if __name__ == '__main__':
    unittest.main()
