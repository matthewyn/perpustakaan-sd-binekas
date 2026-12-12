import base64
import contextlib
import io
import json
from pathlib import Path
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'scripts/cd'))
from ssh_qa import Transport, ssh_failure_hint


class SafeSshDiagnosticsTests(unittest.TestCase):
    def fixture_transport(self, directory):
        return Transport(directory, '-----BEGIN OPENSSH PRIVATE KEY-----\nfixture\n-----END OPENSSH PRIVATE KEY-----',
                         '148.135.137.184 ssh-ed25519 ' + base64.b64encode(b'fixture').decode())

    def test_classifies_failures_without_returning_raw_diagnostic_values(self):
        cases = {
            'Load key: incorrect passphrase supplied to decrypt private key': 'private_key_encrypted',
            'Load key: error in libcrypto': 'private_key_invalid',
            '@ WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED!': 'host_key_changed',
            'Host key verification failed.': 'host_key_untrusted',
            'No ED25519 host key is known and you have requested strict checking.': 'host_key_untrusted',
            'no matching host key type found. Their offer: ssh-rsa': 'ssh_negotiation',
            'perpus@148.135.137.184: Permission denied (publickey).': 'authentication_failed',
            'ssh: connect to host 148.135.137.184 port 22: Connection timed out': 'connection_timeout',
            'ssh: connect to host 148.135.137.184 port 22: Connection refused': 'connection_refused',
            'No route to host': 'network_unreachable',
            'kex_exchange_identification: Connection closed by remote host': 'connection_closed',
            'bash: line 1: status: command not found': 'forced_command_missing',
            "python3: can't open file 'helper.py'": 'remote_helper_missing',
            '{"error": "QA release layout has not been bootstrapped"}': 'remote_layout',
            "PermissionError: [Errno 13] Permission denied: '/var/www/app/incoming'": 'remote_permissions',
        }
        for diagnostic, expected in cases.items():
            with self.subTest(expected=expected):
                code, hint = ssh_failure_hint((diagnostic + '\nPRIVATE-PAYLOAD-DO-NOT-PRINT').encode())
                self.assertEqual(code, expected)
                self.assertNotIn('PRIVATE-PAYLOAD', hint)

    def test_transport_reports_classification_but_never_raw_stderr_or_stdout(self):
        with tempfile.TemporaryDirectory() as directory:
            transport = self.fixture_transport(directory)
            with patch('ssh_qa.subprocess.run', return_value=SimpleNamespace(returncode=255,
                    stdout=b'private-stdout', stderr=b'Permission denied (publickey). private-stderr')):
                with self.assertRaisesRegex(RuntimeError, 'authentication_failed') as error:
                    transport.call(['upload', 'unused'])
            self.assertNotIn('private-stdout', str(error.exception))
            self.assertNotIn('private-stderr', str(error.exception))
        code, hint = ssh_failure_hint(b'private-unrecognized-server-data')
        self.assertEqual(code, 'ssh_or_remote_error')
        self.assertNotIn('private-unrecognized', hint)

    def test_timeout_exception_does_not_leak_captured_output(self):
        with tempfile.TemporaryDirectory() as directory:
            transport = self.fixture_transport(directory)
            with patch('ssh_qa.subprocess.run', side_effect=subprocess.TimeoutExpired(
                    'ssh', 10, output=b'private-stdout', stderr=b'private-stderr')):
                with self.assertRaisesRegex(RuntimeError, 'ssh_timeout') as error:
                    transport.call(['status'])
            self.assertNotIn('private-', str(error.exception))


class RealKeyDiagnosticsTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temporary = tempfile.TemporaryDirectory(prefix='qa-ssh-key-test-')
        cls.addClassCleanup(cls.temporary.cleanup)
        cls.base = Path(cls.temporary.name)
        cls.client, cls.host = cls.base / 'client', cls.base / 'host'
        for key in [cls.client, cls.host]:
            subprocess.run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'private-test-comment', '-f', str(key)], check=True, capture_output=True)

    def transport(self, directory, key=None, host=None):
        return Transport(directory, key or self.client.read_text(), host or
                         '148.135.137.184 ' + self.host.with_suffix('.pub').read_text())

    def test_real_key_check_normalizes_crlf_and_only_prints_public_fingerprints(self):
        with tempfile.TemporaryDirectory() as directory:
            key = self.client.read_text()
            hosts = '148.135.137.184 ' + self.host.with_suffix('.pub').read_text()
            transport = self.transport(directory, key.replace('\n', '\r\n'), hosts.replace('\n', '\r\n'))
            output = io.StringIO()
            with patch.object(transport, 'call', return_value={'releaseId': 'bootstrap-fixture'}) as remote, contextlib.redirect_stdout(output):
                result = transport.diagnose()
            remote.assert_called_once_with(['status'])
            self.assertTrue(result['readOnly'])
            expected = subprocess.check_output(['ssh-keygen', '-lf', str(self.client) + '.pub', '-E', 'sha256']).decode().split()[1]
            self.assertEqual(result['deploymentKeyFingerprint'], expected)
            self.assertEqual(transport.key.read_text(), key)
            logged = output.getvalue()
            self.assertNotIn('PRIVATE KEY', logged)
            self.assertNotIn('private-test-comment', logged)
            self.assertNotIn(self.client.with_suffix('.pub').read_text().split()[1], logged)
            self.assertEqual(json.loads(logged)['deploymentKeyFingerprint'], expected)

    def test_invalid_private_key_stops_before_any_connection(self):
        with tempfile.TemporaryDirectory() as directory:
            transport = self.transport(directory, '-----BEGIN OPENSSH PRIVATE KEY-----\ninvalid-private-body\n-----END OPENSSH PRIVATE KEY-----')
            with patch.object(transport, 'call') as remote:
                with self.assertRaisesRegex(RuntimeError, 'private_key_invalid') as error:
                    transport.diagnose()
            remote.assert_not_called()
            self.assertNotIn('invalid-private-body', str(error.exception))

    def test_encrypted_private_key_is_identified_without_prompting(self):
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / 'encrypted'
            subprocess.run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', 'fixture-passphrase', '-f', str(source)], check=True, capture_output=True)
            transport = self.transport(directory, source.read_text())
            with patch.object(transport, 'call') as remote:
                with self.assertRaisesRegex(RuntimeError, 'private_key_encrypted'):
                    transport.diagnose()
            remote.assert_not_called()

    def test_invalid_host_key_cannot_reach_remote_command(self):
        with tempfile.TemporaryDirectory() as directory:
            transport = self.transport(directory, host='148.135.137.184 ssh-ed25519 ' + base64.b64encode(b'not-a-wire-public-key').decode())
            with patch.object(transport, 'call') as remote:
                with self.assertRaisesRegex(RuntimeError, 'fingerprint check failed'):
                    transport.diagnose()
            remote.assert_not_called()

    def test_status_must_be_a_deployment_helper_response(self):
        with tempfile.TemporaryDirectory() as directory:
            transport = self.transport(directory)
            with patch.object(transport, 'call', return_value={'differentService': True}), contextlib.redirect_stdout(io.StringIO()):
                with self.assertRaisesRegex(RuntimeError, 'deployment-helper status'):
                    transport.diagnose()
