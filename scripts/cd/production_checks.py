"""Unauthenticated read-only GET probes. Never imports QA mutation fixtures."""
import argparse
import json
import os
from pathlib import Path
import time
import urllib.error
import urllib.request
from production_config import PROD_ORIGIN
from release_lib import PHP_MINOR, RELEASE_ID, SHA, DIGEST, json_write


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, message, headers, newurl):
        return None


def get(path, limit):
    # Paths are internal constants; callers cannot choose another host or HTTP method.
    if path not in ('/health/release', '/login'):
        raise ValueError('Production checks only permit health and login GETs')
    request = urllib.request.Request(PROD_ORIGIN + path + '?cd_probe=' + str(time.time_ns()),
        method='GET', headers={'Cache-Control': 'no-cache', 'User-Agent': 'perpus-production-readonly-check'})
    with urllib.request.build_opener(NoRedirect()).open(request, timeout=15) as response:
        body = response.read(limit + 1)
        if response.status != 200 or len(body) > limit:
            raise ValueError('Production probe requires a bounded HTTP 200 response')
        if path == '/health/release' and 'no-store' not in response.headers.get('Cache-Control', ''):
            raise ValueError('Production release metadata must not be cached')
        return body


def validate_identity(identity):
    if (not isinstance(identity, dict) or not SHA.fullmatch(identity.get('commit', '')) or
            not RELEASE_ID.fullmatch(identity.get('releaseId', '')) or
            not identity['releaseId'].startswith(identity['commit'] + '-') or
            not DIGEST.fullmatch(identity.get('archiveSha256', ''))):
        raise ValueError('Production checks require a valid expected release identity')


def check(identity, project_ref, fetcher=get):
    import re
    if not re.fullmatch(r'[a-z]{20}', project_ref):
        raise ValueError('Set the expected production project reference')
    if identity is not None:
        validate_identity(identity)
        actual = json.loads(fetcher('/health/release', 16384))
        expected = {**identity, 'status': 'ok', 'environment': 'production',
                    'phpVersion': PHP_MINOR, 'supabaseProjectRef': project_ref}
        if any(actual.get(key) != value for key, value in expected.items()):
            raise ValueError('Production commit, package, PHP runtime or backend does not match the selected release')
    if b'id="loginForm"' not in fetcher('/login', 1024 * 1024):
        raise ValueError('Production login page is not ready')
    return {'target': PROD_ORIGIN, 'passed': True, 'readOnly': True,
            'releaseIdentityVerified': identity is not None, 'release': identity,
            'checks': ['GET /health/release', 'GET /login'] if identity else ['GET /login']}


def run(identity, project_ref, label='checks'):
    last = None
    for attempt in range(4):
        try:
            result = check(identity, project_ref)
            output = Path('build/production/public')
            output.mkdir(parents=True, exist_ok=True)
            json_write(output / (label + '.json'), result)
            print(json.dumps(result))
            return result
        except (OSError, ValueError) as error:
            last = error
            if attempt < 3:
                time.sleep(3)
    output = Path('build/production/public')
    output.mkdir(parents=True, exist_ok=True)
    json_write(output / (label + '.json'), {'target': PROD_ORIGIN, 'passed': False, 'readOnly': True,
                                          'error': 'Read-only production validation failed'})
    raise RuntimeError('Read-only production validation failed') from last


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--release', default='build/production/verified-release.json')
    args = parser.parse_args()
    release = json.loads(Path(args.release).read_text())
    identity = {key: release[key] for key in ('commit', 'releaseId', 'archiveSha256')}
    run(identity, os.environ.get('PROD_SUPABASE_PROJECT_REF', ''))


if __name__ == '__main__':
    main()
