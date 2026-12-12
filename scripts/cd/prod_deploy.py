"""Forced SSH entrypoint for the fixed production application; no shell access."""
import fcntl
import json
import os
from pathlib import Path
import re
import shlex
import subprocess
import sys
from qa_deploy import Deployer
from release_lib import RELEASE_ID, json_write
from production_config import PROD_ROOT, PROD_ORIGIN, SERVICE, check_production_environment
from production_db import Database, OPERATION, migration_plan

CURRENT_ID = re.compile(r'^(?:[0-9a-f]{40}-[1-9][0-9]*-[1-9][0-9]*|bootstrap-[0-9a-f]{12}-[0-9]{14})$')


class ProductionDeployer(Deployer):
    def __init__(self, root=PROD_ROOT, restart=None, platform_check=None, database_factory=Database):
        super().__init__(root, restart=restart or self.restart_production,
                         platform_check=platform_check or (lambda path: self.check_platform(path, 'production', PROD_ORIGIN)))
        self.database_factory = database_factory

    @staticmethod
    def restart_production():
        result = subprocess.run(['sudo', '-n', '/usr/bin/systemctl', 'restart', SERVICE], capture_output=True, timeout=120)
        if result.returncode:
            raise RuntimeError('Production PHP restart failed; inspect its service logs')

    def status(self):
        release = self.current()
        identity = None
        if (release / 'deployment.json').is_file():
            receipt = json.loads((release / 'deployment.json').read_text())
            identity = {key: receipt[key] for key in ('commit', 'releaseId', 'archiveSha256')}
        journal = self.journal_path(release.name)
        validation = json.loads(journal.read_text()).get('state') if journal.is_file() else None
        return {'releaseId': release.name, 'identity': identity, 'validationState': validation}

    def deploy(self, release_id, commit, archive_digest, manifest_digest, project_ref, mode, expected_current, operation):
        if not CURRENT_ID.fullmatch(expected_current) or not OPERATION.fullmatch(operation) or mode not in ('verify', 'apply'):
            raise ValueError('Invalid production operation')
        check_production_environment(self.root / 'shared/.env', project_ref)
        previous = self.current()
        if previous.name != expected_current:
            raise ValueError('Production changed since preflight; refusing a stale activation')
        # Refuse an older build through promotion. Explicit rollback uses its recorded predecessor.
        if RELEASE_ID.fullmatch(previous.name) and int(release_id.split('-')[1]) < int(previous.name.split('-')[1]):
            raise ValueError('Older QA build requires explicit rollback, not promotion')
        release, receipt = self.stage_release(release_id, commit, archive_digest, manifest_digest)
        path = self.journal_path(release_id)
        if previous == release:
            if not path.is_file():
                raise ValueError('Active candidate has no rollback journal')
            return {**receipt, 'previousRelease': json.loads(path.read_text())['previousRelease'], 'state': 'already_current'}
        manifest = json.loads((self.root / 'incoming' / release_id / 'manifest.json').read_text())
        migration_plan(release, manifest)  # Reject unknown SQL before even opening the database.
        self.platform_check(release)
        state = {**receipt, 'previousRelease': previous.name, 'operation': operation,
                 'migrationMode': mode, 'state': 'preparing'}
        json_write(path, state)
        try:
            database = self.database_factory(project_ref)
            state['backup'] = database.backup(release_id, operation)
            if state['backup'].get('archiveReadable') is not True:
                raise ValueError('Production database backup did not validate')
            json_write(path, {**state, 'state': 'backed_up'})
            state['migrations'] = database.migrate(release, manifest, mode)
            json_write(path, {**state, 'state': 'schema_ready'})
        except Exception:
            json_write(path, {**state, 'state': 'failed_before_activation'})
            raise
        try:
            self.switch(release)
            self.restart()
        except Exception:
            self.switch(previous)
            try:
                self.restart()
            finally:
                json_write(path, {**state, 'state': 'restored_after_restart_failure'})
            raise RuntimeError('Production activation failed; previous link restored. Check PHP service availability.')
        state['state'] = 'awaiting_validation'
        json_write(path, state)
        return state

    def finalize(self, release_id):
        if self.current().name != release_id:
            raise ValueError('Production candidate changed before finalization')
        state = json.loads(self.journal_path(release_id).read_text())
        if state['state'] not in ('awaiting_validation', 'validated'):
            raise ValueError('Production candidate is not ready to finalize')
        return super().finalize(release_id)

    def rollback(self, release_id):
        path = self.journal_path(release_id)
        if not path.is_file():
            return {'rolledBack': False, 'reason': 'no_activation_journal', 'releaseId': self.current().name}
        state = json.loads(path.read_text())
        current = self.current().name
        if current != release_id:
            return {'rolledBack': False, 'reason': 'candidate_not_current',
                    'previousRelease': state['previousRelease'], 'releaseId': current}
        previous = state['previousRelease']
        if not CURRENT_ID.fullmatch(previous):
            raise ValueError('Invalid production rollback target')
        result = super().rollback(release_id)
        return {**result, 'previousRelease': previous, 'identity': self.status()['identity']}


def dispatch(deployer, arguments, stream):
    if not arguments:
        raise ValueError('Interactive access is disabled for the production deployment key')
    command, *args = arguments
    if command == 'upload' and len(args) == 3:
        return deployer.upload(*args, stream)
    if command == 'deploy' and len(args) == 8 and RELEASE_ID.fullmatch(args[0]):
        return deployer.deploy(*args)
    if command in ('rollback', 'finalize') and len(args) == 1 and RELEASE_ID.fullmatch(args[0]):
        return getattr(deployer, command)(args[0])
    if command == 'status' and not args:
        return deployer.status()
    if command == 'database-check' and len(args) == 1:
        check_production_environment(deployer.root / 'shared/.env', args[0])
        database = deployer.database_factory(args[0])
        major = int(database.query("SELECT current_setting('server_version_num')::int / 10000;"))
        return {'connected': True, 'readOnly': True, 'projectRef': args[0], 'serverMajor': major}
    raise ValueError('Unsupported production deployment command')


def main():
    os.umask(0o077)
    deployer = ProductionDeployer()
    deployer.check_layout()
    with open(PROD_ROOT / '.deploy.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        result = dispatch(deployer, shlex.split(os.environ.get('SSH_ORIGINAL_COMMAND', '')), sys.stdin.buffer)
    print(json.dumps(result))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        # The runner receives no DB diagnostics, credentials or records.
        try:
            diagnostic = PROD_ROOT / 'incoming/production-error.log'
            with open(diagnostic, 'a') as log:
                os.chmod(diagnostic, 0o600)
                log.write(type(error).__name__ + ': ' + str(getattr(error, 'private_detail', error)) + '\n')
        finally:
            print(json.dumps({'error': 'Production command failed; inspect private VPS deployment/service logs'}), file=sys.stderr)
            sys.exit(1)
