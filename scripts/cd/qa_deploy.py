"""Root-installed forced SSH command. Its only application target is QA_ROOT."""
import fcntl
import json
import os
from pathlib import Path
import re
import shlex
import shutil
import subprocess
import sys
import tempfile
import uuid
from release_lib import (QA_ROOT, QA_ORIGIN, PHP_MINOR, SHA, DIGEST, RELEASE_ID,
                         sha256, json_write, safe_extract, validate_manifest, check_qa_environment)

PHP_BIN = '/usr/bin/php8.4'


class Deployer:
    def __init__(self, root=QA_ROOT, restart=None, platform_check=None):
        if Path(root).is_symlink():
            raise ValueError('QA deployment root must not be a symlink')
        self.root = Path(root).resolve()
        self.restart = restart or self.restart_apache
        self.platform_check = platform_check or self.check_platform

    @staticmethod
    def restart_apache():
        result = subprocess.run(['sudo', '-n', '/usr/bin/systemctl', 'restart', 'apache2'], capture_output=True, timeout=90)
        if result.returncode:
            raise RuntimeError('Apache restart failed; inspect the VPS service logs')

    @staticmethod
    def check_platform(release, environment='qa', origin=QA_ORIGIN):
        env = {k: v for k, v in os.environ.items() if not k.startswith(('SUPABASE_', 'OPENAI_', 'GEMINI_'))}
        env.update(CI_ENVIRONMENT='production', APP_ENV=environment, CI_BASE_URL=origin + '/')
        code = ('foreach (["intl","mbstring","curl","fileinfo","openssl"] as $extension) '
                '{ if (!extension_loaded($extension)) exit(2); } '
                'require "vendor/autoload.php"; echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;')
        result = subprocess.run([PHP_BIN, '-r', code], cwd=release, env=env, capture_output=True, text=True, timeout=30)
        if result.returncode or result.stdout != PHP_MINOR:
            raise RuntimeError(f'{PHP_BIN} must match tested PHP {PHP_MINOR} and load the packaged dependencies')
        result = subprocess.run([PHP_BIN, 'spark', 'cache:clear'], cwd=release, env=env, capture_output=True, timeout=30)
        if result.returncode:
            raise RuntimeError('QA cache clear failed; inspect PHP and shared writable permissions')

    def check_layout(self):
        if self.root.is_symlink() or not (self.root / 'shared/layout-v1.json').is_file():
            raise ValueError('QA release layout has not been bootstrapped')
        for name in ['releases', 'incoming', 'shared']:
            path = self.root / name
            if path.is_symlink() or not path.is_dir():
                raise ValueError('Invalid QA release layout')

    def current(self):
        link = self.root / 'current'
        if not link.is_symlink():
            raise ValueError('QA current must be a release symlink')
        target = link.resolve(strict=True)
        if target.parent != (self.root / 'releases').resolve() or not target.is_dir():
            raise ValueError('QA current points outside the release directory')
        return target

    def switch(self, target):
        if target.parent != self.root / 'releases' or not target.is_dir():
            raise ValueError('Invalid activation target')
        temporary = self.root / ('.current-' + uuid.uuid4().hex)
        temporary.symlink_to('releases/' + target.name)
        temporary.replace(self.root / 'current')

    def upload(self, release_id, kind, digest, stream):
        if not RELEASE_ID.fullmatch(release_id) or kind not in ('archive', 'manifest') or not DIGEST.fullmatch(digest):
            raise ValueError('Invalid upload identity')
        folder = self.root / 'incoming' / release_id
        folder.mkdir(mode=0o750, exist_ok=True)
        if folder.is_symlink():
            raise ValueError('Upload directory must not be a symlink')
        limit = 128 * 1024 * 1024 if kind == 'archive' else 1024 * 1024
        destination = folder / ('release.tar.gz' if kind == 'archive' else 'manifest.json')
        temporary = folder / ('.upload-' + uuid.uuid4().hex)
        try:
            count = 0
            with open(temporary, 'xb') as target:
                temporary.chmod(0o600)
                while True:
                    chunk = stream.read(1024 * 1024)
                    if not chunk:
                        break
                    count += len(chunk)
                    if count > limit:
                        raise ValueError('Upload exceeds size limit')
                    target.write(chunk)
            if sha256(temporary) != digest:
                raise ValueError('Uploaded file checksum mismatch')
            if destination.exists() and sha256(destination) != digest:
                raise ValueError('A release identity cannot be overwritten with different bytes')
            temporary.replace(destination)
        finally:
            temporary.unlink(missing_ok=True)
        return {'uploaded': kind, 'releaseId': release_id, 'sha256': digest}

    def journal_path(self, release_id):
        return self.root / 'incoming' / release_id / 'deployment-state.json'

    def stage_release(self, release_id, commit, archive_digest, manifest_digest):
        if (not RELEASE_ID.fullmatch(release_id) or not SHA.fullmatch(commit) or
                not DIGEST.fullmatch(archive_digest) or not DIGEST.fullmatch(manifest_digest)):
            raise ValueError('Invalid deployment identity')
        folder = self.root / 'incoming' / release_id
        manifest_path, archive = folder / 'manifest.json', folder / 'release.tar.gz'
        if sha256(manifest_path) != manifest_digest or sha256(archive) != archive_digest:
            raise ValueError('Artifact checksum mismatch before activation')
        manifest = json.loads(manifest_path.read_text())
        validate_manifest(manifest, release_id, commit, archive_digest)
        release = self.root / 'releases' / release_id
        receipt = {'format': 1, 'commit': commit, 'releaseId': release_id,
                   'archiveSha256': archive_digest, 'manifestSha256': manifest_digest}
        if release.is_symlink():
            raise ValueError('Release directories must not be symlinks')
        if release.exists():
            if json.loads((release / 'deployment.json').read_text()) != receipt:
                raise ValueError('Existing release identity has different deployment metadata')
        else:
            stage = Path(tempfile.mkdtemp(prefix='.stage-', dir=self.root / 'releases'))
            try:
                safe_extract(archive, stage)
                expected = {'format': 1, 'commit': commit, 'releaseId': release_id, 'phpMinor': PHP_MINOR}
                if json.loads((stage / 'release.json').read_text()) != expected:
                    raise ValueError('Packaged metadata does not match the manifest')
                for name in ['app/Config/Paths.php', 'public/index.php', 'vendor/autoload.php', 'spark']:
                    if not (stage / name).is_file():
                        raise ValueError('Incomplete application release')
                stage.chmod(0o755)
                for directory in stage.rglob('*'):
                    if directory.is_dir():
                        directory.chmod(0o755)
                (stage / '.env').symlink_to(self.root / 'shared/.env')
                (stage / 'writable').symlink_to(self.root / 'shared/writable')
                (stage / 'public/uploads').symlink_to(self.root / 'shared/uploads')
                json_write(stage / 'deployment.json', receipt)
                (stage / 'deployment.json').chmod(0o644)
                stage.rename(release)
            finally:
                if stage.exists():
                    shutil.rmtree(stage)
        return release, receipt

    def deploy(self, release_id, commit, archive_digest, manifest_digest, project_ref):
        check_qa_environment(self.root / 'shared/.env', project_ref)
        previous = self.current()
        release, receipt = self.stage_release(release_id, commit, archive_digest, manifest_digest)
        if previous == release:
            # An SSH response may have been lost after activation. Keep the original rollback target.
            if not self.journal_path(release_id).exists():
                raise ValueError('Active candidate has no rollback journal')
            return {**receipt, 'state': 'already_current'}
        self.platform_check(release)
        state = {**receipt, 'previousRelease': previous.name, 'state': 'activating'}
        json_write(self.journal_path(release_id), state)
        try:
            self.switch(release)
            self.restart()
        except Exception:
            self.switch(previous)
            try:
                self.restart()
            finally:
                json_write(self.journal_path(release_id), {**state, 'state': 'rolled_back_after_restart_failure'})
            raise RuntimeError('QA activation failed; previous symlink restored. Check Apache status.')
        json_write(self.journal_path(release_id), {**state, 'state': 'awaiting_validation'})
        return {**receipt, 'previousRelease': previous.name, 'state': 'awaiting_validation'}

    def rollback(self, release_id):
        if self.current().name != release_id:
            return {'rolledBack': False, 'reason': 'candidate_not_current'}
        path = self.journal_path(release_id)
        state = json.loads(path.read_text())
        previous = self.root / 'releases' / state['previousRelease']
        if previous.resolve().parent != (self.root / 'releases').resolve():
            raise ValueError('Rollback target escapes release directory')
        self.switch(previous)
        self.restart()
        json_write(path, {**state, 'state': 'rolled_back'})
        return {'rolledBack': True, 'releaseId': previous.name}

    def finalize(self, release_id):
        if self.current().name != release_id:
            raise ValueError('Candidate changed before validation completed')
        path = self.journal_path(release_id)
        state = json.loads(path.read_text())
        json_write(path, {**state, 'state': 'validated'})
        return {'releaseId': release_id, 'state': 'validated'}


def dispatch(deployer, arguments, stream):
    if not arguments:
        raise ValueError('Interactive SSH access is not permitted for this deployment key')
    command, *args = arguments
    if command == 'upload' and len(args) == 3:
        return deployer.upload(*args, stream)
    if command == 'deploy' and len(args) == 5 and RELEASE_ID.fullmatch(args[0]):
        return deployer.deploy(*args)
    if command in ('rollback', 'finalize') and len(args) == 1 and RELEASE_ID.fullmatch(args[0]):
        return getattr(deployer, command)(args[0])
    if command == 'status' and not args:
        return {'releaseId': deployer.current().name}
    raise ValueError('Unsupported QA deployment command')


def main():
    os.umask(0o027)
    deployer = Deployer()
    deployer.check_layout()
    with open(QA_ROOT / '.deploy.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        result = dispatch(deployer, shlex.split(os.environ.get('SSH_ORIGINAL_COMMAND', '')), sys.stdin.buffer)
    print(json.dumps(result))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'error': str(error)}), file=sys.stderr)
        sys.exit(1)
