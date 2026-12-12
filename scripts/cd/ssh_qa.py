"""Pinned-host SSH transport; no agent, passwords, SCP or arbitrary target paths."""
import argparse
import base64
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
from release_lib import SHA, DIGEST, RELEASE_ID, sha256, validate_manifest

HOST, PORT, USER = '148.135.137.184', '22', 'perpus'


def ssh_failure_hint(stderr):
    """Map diagnostics to fixed messages. Never echo SSH/remote stderr or stdout."""
    value = stderr.decode('utf-8', errors='replace') if isinstance(stderr, bytes) else str(stderr or '')
    cases = [
        (r'incorrect passphrase|bad passphrase|encrypted private key', 'private_key_encrypted',
         'The key needs a passphrase. Use the dedicated unencrypted Actions key; an agent is intentionally disabled.'),
        (r'error in libcrypto|invalid format|not a (?:public |private )?key file', 'private_key_invalid',
         'The key material cannot be parsed. Paste the complete multiline private key, including BEGIN/END lines.'),
        (r'remote host identification has changed|offending .*host key', 'host_key_changed',
         'The pinned server host key differs. Verify the host fingerprint through your trusted VPS connection before updating the known-hosts secret.'),
        (r'host key verification failed|no .*host key is known', 'host_key_untrusted',
         'The known-hosts secret does not authenticate this server. Use the verified VPS host public key, not the deployment public key.'),
        (r'no matching (?:host key type|key exchange method|cipher)', 'ssh_negotiation',
         'SSH client/server algorithms do not match. Inspect the server SSH configuration; do not disable host verification.'),
        (r'permission denied\s*\([^)]*(?:publickey|password)|no supported authentication methods', 'authentication_failed',
         'The server rejected the deployment identity. Compare its public fingerprint with perpus authorized_keys and the environment private-key secret.'),
        (r'connection timed out|operation timed out|connection timeout', 'connection_timeout',
         'The runner could not establish SSH in time. Check VPS/provider firewall rules and whether the runner address is blocked.'),
        (r'connection refused', 'connection_refused',
         'The server refused the SSH connection. Check that ssh.service listens on port 22.'),
        (r'no route to host|network is unreachable|could not resolve hostname', 'network_unreachable',
         'The SSH target is unreachable from this runner. Check routing, host address and firewall rules.'),
        (r'connection (?:closed|reset)|kex_exchange_identification|ssh_exchange_identification|banner exchange', 'connection_closed',
         'The connection was closed/reset. Inspect SSH logs, connection limits and any firewall or Fail2ban block for the runner address.'),
        (r'(?:status|upload|deploy|rollback|finalize): command not found', 'forced_command_missing',
         'Authentication reached a normal shell. Fix the dedicated key forced-command entry and remove its unrestricted duplicates.'),
        (r'cannot open file|can.t open file|modulenotfounderror|no module named', 'remote_helper_missing',
         'The installed VPS helper or its Python modules are missing/unreadable. Inspect the root-installed deployment helper files.'),
        (r'layout has not been bootstrapped|invalid .*release layout', 'remote_layout',
         'The server helper rejected the release layout. Inspect the existing layout marker and current symlink.'),
        (r'permissionerror|permission denied|read-only file system', 'remote_permissions',
         'The remote operation lacks file permissions. Inspect the deployment account, .deploy.lock and incoming directory owners/modes.'),
    ]
    for pattern, code, message in cases:
        if re.search(pattern, value, re.I):
            return code, message
    return 'ssh_or_remote_error', 'No recognized safe diagnostic was found. Run the read-only SSH check and inspect the VPS SSH/deployment logs.'


def public_fingerprints(output):
    fingerprints = []
    for line in output.decode('utf-8', errors='replace').splitlines():
        fields = line.split()
        if len(fields) >= 2 and re.fullmatch(r'SHA256:[A-Za-z0-9+/]{43}', fields[1]):
            fingerprints.append(fields[1])
    if not fingerprints:
        raise ValueError('SSH key fingerprint could not be read')
    return fingerprints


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
        self.key.write_text(private_key.replace('\r\n', '\n').replace('\r', '\n').strip() + '\n')
        self.hosts.write_text(known_hosts.replace('\r\n', '\n').replace('\r', '\n').strip() + '\n')
        self.key.chmod(0o600)
        self.hosts.chmod(0o600)

    def diagnose(self):
        # Derive the public key without an agent or passphrase prompt. Never log its key bytes.
        result = subprocess.run(['ssh-keygen', '-y', '-P', '', '-f', str(self.key)], capture_output=True, timeout=15)
        if result.returncode:
            code, hint = ssh_failure_hint(result.stderr)
            raise RuntimeError(f'{self.label} SSH identity check failed [{code}]: {hint}')
        public = subprocess.run(['ssh-keygen', '-lf', '-', '-E', 'sha256'], input=result.stdout, capture_output=True, timeout=15)
        hosts = subprocess.run(['ssh-keygen', '-lf', str(self.hosts), '-E', 'sha256'], capture_output=True, timeout=15)
        if public.returncode or hosts.returncode:
            raise RuntimeError(f'{self.label} SSH fingerprint check failed; verify the private key and complete known-hosts entry')
        fingerprints = {'deploymentKeyFingerprint': public_fingerprints(public.stdout)[0],
                        'pinnedHostKeyFingerprints': public_fingerprints(hosts.stdout)}
        # Public fingerprints remain useful even when the following read-only connection fails.
        print(json.dumps(fingerprints), flush=True)
        status = self.call(['status'])
        if not isinstance(status, dict) or not status.get('releaseId'):
            raise RuntimeError(f'{self.label} SSH check requires a deployment-helper status response')
        return {**fingerprints, 'status': status, 'readOnly': True}

    def call(self, arguments, source=None):
        command = ['ssh', '-F', '/dev/null', '-T', '-p', PORT, '-i', str(self.key),
                   '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes',
                   '-o', 'IdentityAgent=none',
                   '-o', 'StrictHostKeyChecking=yes', '-o', f'UserKnownHostsFile={self.hosts}',
                   '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'PasswordAuthentication=no',
                   '-o', 'KbdInteractiveAuthentication=no', '-o', 'ConnectTimeout=15',
                   '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3',
                   f'{USER}@{HOST}', *arguments]
        try:
            with open(source, 'rb') if source else open(os.devnull, 'rb') as stream:
                result = subprocess.run(command, stdin=stream, capture_output=True, timeout=self.timeout)
        except subprocess.TimeoutExpired:
            raise RuntimeError(f'{self.label} SSH {arguments[0]} timed out [ssh_timeout]; inspect the VPS deployment state before retrying') from None
        if result.returncode:
            code, hint = ssh_failure_hint(result.stderr)
            raise RuntimeError(f'{self.label} SSH {arguments[0]} failed (exit {result.returncode}) [{code}]: {hint}')
        try:
            return json.loads(result.stdout)
        except ValueError:
            raise RuntimeError(f'{self.label} SSH helper did not return the expected JSON result')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('command', choices=['deploy', 'rollback', 'finalize', 'status', 'diagnose'])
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
        elif args.command == 'diagnose':
            result = transport.diagnose()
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
