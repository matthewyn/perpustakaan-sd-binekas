"""Shared release format and bounded, link-free extraction."""
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import shutil
import tarfile

QA_ROOT = Path('/var/www/perpustakaan-sd-binekas-qa')
QA_ORIGIN = 'https://perpus-qa.sekolahbinekas.sch.id'
PHP_MINOR = '8.4'
SHA = re.compile(r'^[0-9a-f]{40}$')
DIGEST = re.compile(r'^[0-9a-f]{64}$')
RELEASE_ID = re.compile(r'^[0-9a-f]{40}-[1-9][0-9]*-[1-9][0-9]*$')
ROOTS = {'app', 'public', 'vendor', 'spark', 'composer.json', 'composer.lock', 'supabase', 'release.json'}


def sha256(path):
    digest = hashlib.sha256()
    with open(path, 'rb') as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            digest.update(chunk)
    return digest.hexdigest()


def json_write(path, value):
    path = Path(path)
    temporary = path.with_name(path.name + '.tmp')
    temporary.write_text(json.dumps(value, sort_keys=True, indent=2) + '\n', encoding='utf-8')
    temporary.replace(path)


def safe_extract(archive, destination, max_size=512 * 1024 * 1024):
    destination = Path(destination)
    with tarfile.open(archive, 'r:*') as source:
        members, size = [], 0
        for member in source:
            members.append(member)
            size += member.size
            if len(members) > 30000 or member.size < 0 or size > max_size:
                raise ValueError('Release archive exceeds extraction limits')
        names = set()
        for member in members:
            path = PurePosixPath(member.name)
            if (path.is_absolute() or '..' in path.parts or not path.parts or
                    path.parts[0] not in ROOTS or member.name in names or
                    member.type not in (tarfile.REGTYPE, tarfile.AREGTYPE, tarfile.DIRTYPE) or
                    any(part == '.env' or part.startswith('.env.') for part in path.parts) or
                    path.parts[:2] == ('public', 'uploads')):
                raise ValueError('Unsafe or mutable path in release archive')
            names.add(member.name)
        for member in members:
            target = destination.joinpath(*PurePosixPath(member.name).parts)
            if member.isdir():
                target.mkdir(parents=True, exist_ok=True)
            else:
                target.parent.mkdir(parents=True, exist_ok=True)
                with source.extractfile(member) as src, open(target, 'xb') as dst:
                    shutil.copyfileobj(src, dst)
                target.chmod(0o755 if member.mode & 0o111 else 0o644)


def validate_manifest(manifest, release_id, commit, archive_digest):
    if not RELEASE_ID.fullmatch(release_id) or not SHA.fullmatch(commit) or not DIGEST.fullmatch(archive_digest):
        raise ValueError('Invalid release identity')
    if (manifest.get('format') != 1 or manifest.get('releaseId') != release_id or
            manifest.get('commit') != commit or manifest.get('archiveSha256') != archive_digest or
            manifest.get('phpMinor') != PHP_MINOR or not release_id.startswith(commit + '-')):
        raise ValueError('Release manifest does not match the approved artifact')


def dotenv_values(path):
    values = {}
    for line in Path(path).read_text(encoding='utf-8').splitlines():
        match = re.match(r'^\s*(?:export\s+)?([A-Za-z_][A-Za-z_0-9]*)\s*=\s*(.*?)\s*$', line)
        if match:
            value = match[2]
            if value[:1] in ('"', "'") and value[-1:] == value[:1]:
                value = value[1:-1]
            else:
                value = value.split(' #', 1)[0].rstrip()
            values[match[1]] = value
    return values


def check_qa_environment(path, project_ref):
    if not re.fullmatch(r'[a-z]{20}', project_ref):
        raise ValueError('Invalid QA project reference')
    values = dotenv_values(path)
    if (values.get('APP_ENV') != 'qa' or values.get('CI_ENVIRONMENT') != 'production' or
            values.get('CI_BASE_URL', '').rstrip('/') != QA_ORIGIN or
            values.get('SUPABASE_URL', '').rstrip('/') != f'https://{project_ref}.supabase.co'):
        raise ValueError('Server configuration is not the expected QA application/backend')
    return values
