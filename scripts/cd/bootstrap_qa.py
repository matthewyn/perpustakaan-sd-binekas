"""One-time administrator setup; run locally on the QA VPS after pausing QA writes."""
import argparse
from datetime import datetime, timezone
import grp
import json
import os
from pathlib import Path
import pwd
import shutil
import subprocess
from release_lib import QA_ROOT, SHA, json_write, check_qa_environment

INSTALL_ROOT = Path('/usr/local/lib/perpus-qa')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--qa-project-ref', required=True)
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise ValueError('Run bootstrap as the VPS administrator with sudo')
    if QA_ROOT.is_symlink() or not QA_ROOT.is_dir():
        raise ValueError('Expected a real existing QA application directory')
    if (QA_ROOT / 'shared/layout-v1.json').exists():
        print('QA release layout is already initialized; no data changed.')
        return
    if any((QA_ROOT / name).exists() for name in ['shared', 'releases', 'incoming', 'current']):
        raise ValueError('Partial/existing release layout requires review before bootstrap')
    for name in ['app', 'public', 'vendor', 'writable']:
        if not (QA_ROOT / name).is_dir():
            raise ValueError('Existing QA checkout is incomplete')
    check_qa_environment(QA_ROOT / '.env', args.qa_project_ref)
    if not shutil.which('setfacl'):
        raise ValueError('Install the acl package (setfacl) before bootstrapping')
    user = pwd.getpwnam('perpus')
    group = grp.getgrnam('www-data')
    commit = subprocess.check_output(['git', '-c', f'safe.directory={QA_ROOT}', '-C', str(QA_ROOT), 'rev-parse', 'HEAD'], text=True).strip()
    if not SHA.fullmatch(commit):
        raise ValueError('Cannot identify the existing QA revision')

    # Copy before changing the web root. The legacy checkout remains in place.
    shared = QA_ROOT / 'shared'
    shared.mkdir(mode=0o750)
    shutil.copy2(QA_ROOT / '.env', shared / '.env')
    shutil.copytree(QA_ROOT / 'writable', shared / 'writable')
    if (QA_ROOT / 'public/uploads').exists():
        shutil.copytree(QA_ROOT / 'public/uploads', shared / 'uploads')
    else:
        (shared / 'uploads').mkdir()
    for folder in ['cache', 'logs', 'session', 'uploads', 'debugbar']:
        (shared / 'writable' / folder).mkdir(exist_ok=True)
    for name in ['releases', 'incoming']:
        (QA_ROOT / name).mkdir(mode=0o750)
    baseline = QA_ROOT / 'releases' / ('bootstrap-' + commit[:12] + '-' + datetime.now(timezone.utc).strftime('%Y%m%d%H%M%S'))
    baseline.mkdir(mode=0o755)
    for name in ['app', 'public', 'vendor']:
        shutil.copytree(QA_ROOT / name, baseline / name)
    for name in ['spark', 'composer.json', 'composer.lock']:
        shutil.copy2(QA_ROOT / name, baseline / name)
    if (baseline / 'public/uploads').exists():
        shutil.rmtree(baseline / 'public/uploads')
    (baseline / 'public/uploads').symlink_to(shared / 'uploads')
    (baseline / 'writable').symlink_to(shared / 'writable')
    (baseline / '.env').symlink_to(shared / '.env')
    json_write(baseline / 'bootstrap.json', {'commit': commit, 'source': 'existing QA checkout'})

    for folder in [QA_ROOT / 'shared', QA_ROOT / 'releases', QA_ROOT / 'incoming']:
        folder.chmod(0o750)
        for path in [folder, *folder.rglob('*')]:
            if path.is_symlink():
                os.lchown(path, user.pw_uid, group.gr_gid)
            else:
                os.chown(path, user.pw_uid, group.gr_gid)
    os.chown(QA_ROOT, user.pw_uid, group.gr_gid)
    QA_ROOT.chmod(0o755)
    (shared / '.env').chmod(0o640)
    baseline.chmod(0o755)
    for directory in baseline.rglob('*'):
        if directory.is_dir() and not directory.is_symlink():
            directory.chmod(0o755)
    for mutable in [shared / 'writable', shared / 'uploads']:
        subprocess.run(['setfacl', '-R', '-m', 'u:perpus:rwX,u:www-data:rwX,o::---', str(mutable)], check=True)
        for folder in [mutable, *[p for p in mutable.rglob('*') if p.is_dir()]]:
            subprocess.run(['setfacl', '-m', 'd:u:perpus:rwx,d:u:www-data:rwx,d:o::---', str(folder)], check=True)
    (QA_ROOT / 'current').symlink_to('releases/' + baseline.name)
    os.lchown(QA_ROOT / 'current', user.pw_uid, group.gr_gid)

    install = INSTALL_ROOT
    install.mkdir(parents=True, exist_ok=True, mode=0o755)
    os.chown(install, 0, 0)
    install.chmod(0o755)
    for name in ['release_lib.py', 'qa_deploy.py']:
        shutil.copy2(Path(__file__).parent / name, install / name)
        os.chown(install / name, 0, 0)
        (install / name).chmod(0o644)
    json_write(shared / 'layout-v1.json', {'format': 1, 'root': str(QA_ROOT), 'baseline': baseline.name})
    (shared / 'layout-v1.json').chmod(0o644)
    print(json.dumps({'baseline': baseline.name, 'nextWebRoot': str(QA_ROOT / 'current/public'),
                      'note': 'Update only the QA vhost root and verify QA before enabling automatic deployment.'}))


if __name__ == '__main__':
    main()
