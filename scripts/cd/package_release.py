"""Build one environment-neutral application artifact from an exact git commit."""
import argparse
from datetime import datetime, timezone
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
from release_lib import PHP_MINOR, SHA, RELEASE_ID, ROOTS, sha256, json_write, safe_extract

SOURCE_PATHS = ['app', 'public', 'spark', 'composer.json', 'composer.lock', 'supabase/migrations']


def snapshot(repo, commit, stage):
    if not SHA.fullmatch(commit):
        raise ValueError('Packaging requires a full commit SHA')
    actual = subprocess.check_output(['git', '-C', str(repo), 'rev-parse', commit + '^{commit}'], text=True).strip()
    if actual != commit:
        raise ValueError('Git commit mismatch')
    tracked = subprocess.check_output(['git', '-C', str(repo), 'ls-tree', '-r', '--name-only', commit], text=True).splitlines()
    paths = [p for p in SOURCE_PATHS if any(name == p or name.startswith(p + '/') for name in tracked)]
    if not all(p in paths for p in ['app', 'public', 'spark', 'composer.json', 'composer.lock']):
        raise ValueError('Application source snapshot is incomplete')
    # Extract git's archive through the same path validator used on the VPS.
    archive = Path(stage).parent / 'source.tar'
    with open(archive, 'wb') as stream:
        subprocess.run(['git', '-C', str(repo), 'archive', '--format=tar', commit, '--', *paths], stdout=stream, check=True)
    # User-uploaded website images belong to the server, even if legacy copies were tracked.
    with tarfile.open(archive) as src, tarfile.open(archive.with_suffix('.filtered.tar'), 'w') as dst:
        for member in src:
            if member.name.rstrip('/') == 'public/uploads' or member.name.startswith('public/uploads/'):
                continue
            dst.addfile(member, src.extractfile(member) if member.isfile() else None)
    safe_extract(archive.with_suffix('.filtered.tar'), stage)


def assemble(stage, output, commit, run_id, attempt, repository):
    release_id = f'{commit}-{run_id}-{attempt}'
    if not RELEASE_ID.fullmatch(release_id):
        raise ValueError('Invalid CI release identity')
    output = Path(output)
    output.mkdir(parents=True, exist_ok=True)
    metadata = {'format': 1, 'commit': commit, 'releaseId': release_id, 'phpMinor': PHP_MINOR}
    json_write(Path(stage) / 'release.json', metadata)
    archive = output / 'release.tar.gz'
    # Deterministic tar metadata; dependency contents are fixed by composer.lock.
    with open(archive, 'wb') as raw:
        import gzip
        with gzip.GzipFile(fileobj=raw, mode='wb', mtime=0, filename='') as compressed:
            with tarfile.open(fileobj=compressed, mode='w') as target:
                for path in sorted(Path(stage).rglob('*')):
                    if path.is_symlink():
                        raise ValueError('Release inputs must not contain symlinks')
                    name = path.relative_to(stage).as_posix()
                    if (Path(name).parts[0] not in ROOTS or
                            any(part == '.env' or part.startswith('.env.') for part in Path(name).parts) or
                            name in ('writable', 'public/uploads') or name.startswith(('writable/', 'public/uploads/'))):
                        raise ValueError('Mutable configuration/data found in package')
                    info = target.gettarinfo(str(path), name)
                    info.uid = info.gid = 0
                    info.uname = info.gname = ''
                    info.mtime = 0
                    if path.is_file():
                        info.mode = 0o755 if info.mode & 0o111 else 0o644
                        with open(path, 'rb') as stream:
                            target.addfile(info, stream)
                    else:
                        info.mode = 0o755
                        target.addfile(info)
    migrations = {p.relative_to(stage).as_posix(): sha256(p) for p in sorted(Path(stage).glob('supabase/migrations/*.sql'))}
    manifest = {**metadata, 'repository': repository, 'ciRunId': str(run_id), 'ciRunAttempt': str(attempt),
                'archiveSha256': sha256(archive), 'composerLockSha256': sha256(Path(stage) / 'composer.lock'),
                'migrations': migrations, 'builtAt': datetime.now(timezone.utc).isoformat()}
    json_write(output / 'manifest.json', manifest)
    return manifest


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--commit', required=True)
    parser.add_argument('--run-id', required=True)
    parser.add_argument('--attempt', required=True)
    parser.add_argument('--output', default='build/release')
    args = parser.parse_args()
    repo = Path.cwd()
    with tempfile.TemporaryDirectory(prefix='perpus-package-') as work:
        stage = Path(work) / 'app'
        stage.mkdir()
        snapshot(repo, args.commit, stage)
        env = {k: v for k, v in os.environ.items() if not k.startswith(('QA_', 'SUPABASE_', 'OPENAI_', 'GEMINI_'))}
        subprocess.run(['composer', 'install', '--no-dev', '--prefer-dist', '--optimize-autoloader', '--no-interaction', '--no-progress'], cwd=stage, env=env, check=True)
        subprocess.run(['composer', 'check-platform-reqs', '--no-dev'], cwd=stage, env=env, check=True)
        php = subprocess.check_output(['php', '-r', 'echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;'], text=True)
        if php != PHP_MINOR:
            raise ValueError(f'Release packaging requires tested PHP {PHP_MINOR}')
        manifest = assemble(stage, args.output, args.commit, args.run_id, args.attempt, os.environ.get('GITHUB_REPOSITORY', 'local'))
    values = {'release_id': manifest['releaseId'], 'archive_sha256': manifest['archiveSha256'],
              'manifest_sha256': sha256(Path(args.output) / 'manifest.json')}
    if os.environ.get('GITHUB_OUTPUT'):
        with open(os.environ['GITHUB_OUTPUT'], 'a') as stream:
            for key, value in values.items():
                stream.write(f'{key}={value}\n')
    print(json.dumps(values))


if __name__ == '__main__':
    main()
