"""Pinned-host SSH transport; no agent, passwords, SCP or arbitrary target paths."""
import argparse
import base64
import json
import os
from pathlib import Path
import subprocess
import tempfile
from release_lib import SHA, DIGEST, RELEASE_ID, sha256, validate_manifest

HOST, PORT, USER = '148.135.137.184', '22', 'perpus'


def validate_known_hosts(value):
    found = False
    for line in value.splitlines():
        if not line.strip() or line.startswith('#'):
            continue
        fields = line.split()
        if (len(fields) < 3 or fields[0] not in (HOST, f'[{HOST}]:22') or
                fields[1] not in ('ssh-ed25519', 'ecdsa-sha2-nistp256', 'ssh-rsa')):
            raise ValueError('Known-hosts secret must pin only the specified QA SSH host')
        base64.b64decode(fields[2], validate=True)
        found = True
    if not found:
        raise ValueError('A verified QA SSH host key is required')


class Transport:
    def __init__(self, directory, private_key, known_hosts, timeout=300, label='QA'):
        validate_known_hosts(known_hosts)
        self.timeout, self.label = timeout, label
        if 'PRIVATE KEY-----' not in private_key:
            raise ValueError(f'Set the {label} SSH private key to the dedicated private key')
        self.key, self.hosts = Path(directory) / 'key', Path(directory) / 'known_hosts'
        self.key.write_text(private_key.rstrip() + '\n')
        self.hosts.write_text(known_hosts.rstrip() + '\n')
        self.key.chmod(0o600)
        self.hosts.chmod(0o600)

    def call(self, arguments, source=None):
        command = ['ssh', '-F', '/dev/null', '-T', '-p', PORT, '-i', str(self.key),
                   '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes',
                   '-o', 'IdentityAgent=none',
                   '-o', 'StrictHostKeyChecking=yes', '-o', f'UserKnownHostsFile={self.hosts}',
                   '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'PasswordAuthentication=no',
                   '-o', 'KbdInteractiveAuthentication=no', '-o', 'ConnectTimeout=15',
                   '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3',
                   f'{USER}@{HOST}', *arguments]
        with open(source, 'rb') if source else open(os.devnull, 'rb') as stream:
            result = subprocess.run(command, stdin=stream, capture_output=True, timeout=self.timeout)
        if result.returncode:
            # Never print a private key, server environment or arbitrary remote stdout.
            raise RuntimeError(f'{self.label} SSH {arguments[0]} failed (exit {result.returncode}); check host pin, forced command, permissions and VPS service logs')
        try:
            return json.loads(result.stdout)
        except ValueError:
            raise RuntimeError(f'{self.label} SSH helper did not return the expected JSON result')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('command', choices=['deploy', 'rollback', 'finalize', 'status'])
    parser.add_argument('--artifact', default='build/release-download')
    parser.add_argument('--release-id')
    args = parser.parse_args()
    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix='qa-ssh-') as temporary:
        transport = Transport(temporary, os.environ.get('QA_SSH_PRIVATE_KEY', ''), os.environ.get('QA_SSH_KNOWN_HOSTS', ''))
        if args.command == 'deploy':
            artifact = Path(args.artifact)
            manifest_path, archive = artifact / 'manifest.json', artifact / 'release.tar.gz'
            manifest_digest = os.environ.get('QA_RELEASE_MANIFEST_SHA256', '')
            archive_digest = os.environ.get('QA_RELEASE_ARCHIVE_SHA256', '')
            commit = os.environ.get('GITHUB_SHA', '')
            if not DIGEST.fullmatch(manifest_digest) or sha256(manifest_path) != manifest_digest:
                raise ValueError('Downloaded manifest checksum mismatch')
            manifest = json.loads(manifest_path.read_text())
            release_id = manifest.get('releaseId', '')
            validate_manifest(manifest, release_id, commit, archive_digest)
            if sha256(archive) != archive_digest:
                raise ValueError('Downloaded archive checksum mismatch')
            project_ref = os.environ.get('QA_SUPABASE_PROJECT_REF', '')
            import re
            if not re.fullmatch(r'[a-z]{20}', project_ref):
                raise ValueError('Set the QA project reference')
            transport.call(['upload', release_id, 'manifest', manifest_digest], manifest_path)
            transport.call(['upload', release_id, 'archive', archive_digest], archive)
            result = transport.call(['deploy', release_id, commit, archive_digest, manifest_digest, project_ref])
        elif args.command == 'status':
            result = transport.call(['status'])
        else:
            if not RELEASE_ID.fullmatch(args.release_id or ''):
                raise ValueError('A valid candidate release ID is required')
            result = transport.call([args.command, args.release_id])
    output = Path('build/qa-deployment')
    output.mkdir(parents=True, exist_ok=True)
    (output / f'{args.command}.json').write_text(json.dumps(result, indent=2) + '\n')
    print(json.dumps(result))


if __name__ == '__main__':
    main()
