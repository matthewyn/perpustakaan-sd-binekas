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


def main(root=None, install_root=None, environment_check=None, helper_files=None,
         project_option='--qa-project-ref'):
    root = QA_ROOT if root is None else Path(root)
    install_root = INSTALL_ROOT if install_root is None else Path(install_root)
    environment_check = environment_check or check_qa_environment
    helper_files = helper_files or ['release_lib.py', 'qa_deploy.py']
    parser = argparse.ArgumentParser()
    parser.add_argument(project_option, dest='project_ref', required=True)
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise ValueError('Run bootstrap as the VPS administrator with sudo')
    if root.is_symlink() or not root.is_dir():
        raise ValueError('Expected a real existing QA application directory')
    if (root / 'shared/layout-v1.json').exists():
        print('QA release layout is already initialized; no data changed.')
        return
    if any((root / name).exists() for name in ['shared', 'releases', 'incoming', 'current']):
        raise ValueError('Partial/existing release layout requires review before bootstrap')
    for name in ['app', 'public', 'vendor', 'writable']:
        if not (root / name).is_dir():
            raise ValueError('Existing QA checkout is incomplete')
    environment_check(root / '.env', args.project_ref)
    if not shutil.which('setfacl'):
        raise ValueError('Install the acl package (setfacl) before bootstrapping')
    user = pwd.getpwnam('perpus')
    group = grp.getgrnam('www-data')
    commit = subprocess.check_output(['git', '-c', f'safe.directory={root}', '-C', str(root), 'rev-parse', 'HEAD'], text=True).strip()
    if not SHA.fullmatch(commit):
        raise ValueError('Cannot identify the existing QA revision')

    # Copy before changing the web root. The legacy checkout remains in place.
    shared = root / 'shared'
    shared.mkdir(mode=0o750)
    shutil.copy2(root / '.env', shared / '.env')
    shutil.copytree(root / 'writable', shared / 'writable')
    if (root / 'public/uploads').exists():
        shutil.copytree(root / 'public/uploads', shared / 'uploads')
    else:
        (shared / 'uploads').mkdir()
    for folder in ['cache', 'logs', 'session', 'uploads', 'debugbar']:
        (shared / 'writable' / folder).mkdir(exist_ok=True)
    for name in ['releases', 'incoming']:
        (root / name).mkdir(mode=0o750)
    baseline = root / 'releases' / ('bootstrap-' + commit[:12] + '-' + datetime.now(timezone.utc).strftime('%Y%m%d%H%M%S'))
    baseline.mkdir(mode=0o755)
    for name in ['app', 'public', 'vendor']:
        shutil.copytree(root / name, baseline / name)
    for name in ['spark', 'composer.json', 'composer.lock']:
        shutil.copy2(root / name, baseline / name)
    if (baseline / 'public/uploads').exists():
        shutil.rmtree(baseline / 'public/uploads')
    (baseline / 'public/uploads').symlink_to(shared / 'uploads')
    (baseline / 'writable').symlink_to(shared / 'writable')
    (baseline / '.env').symlink_to(shared / '.env')
    json_write(baseline / 'bootstrap.json', {'commit': commit, 'source': 'existing QA checkout'})

    for folder in [root / 'shared', root / 'releases', root / 'incoming']:
        folder.chmod(0o750)
        for path in [folder, *folder.rglob('*')]:
            if path.is_symlink():
                os.lchown(path, user.pw_uid, group.gr_gid)
            else:
                os.chown(path, user.pw_uid, group.gr_gid)
    os.chown(root, user.pw_uid, group.gr_gid)
    root.chmod(0o755)
    (shared / '.env').chmod(0o640)
    baseline.chmod(0o755)
    for directory in baseline.rglob('*'):
        if directory.is_dir() and not directory.is_symlink():
            directory.chmod(0o755)
    for mutable in [shared / 'writable', shared / 'uploads']:
        subprocess.run(['setfacl', '-R', '-m', 'u:perpus:rwX,u:www-data:rwX,o::---', str(mutable)], check=True)
        for folder in [mutable, *[p for p in mutable.rglob('*') if p.is_dir()]]:
            subprocess.run(['setfacl', '-m', 'd:u:perpus:rwx,d:u:www-data:rwx,d:o::---', str(folder)], check=True)
    (root / 'current').symlink_to('releases/' + baseline.name)
    os.lchown(root / 'current', user.pw_uid, group.gr_gid)

    install = install_root
    install.mkdir(parents=True, exist_ok=True, mode=0o755)
    os.chown(install, 0, 0)
    install.chmod(0o755)
    for name in helper_files:
        shutil.copy2(Path(__file__).parent / name, install / name)
        os.chown(install / name, 0, 0)
        (install / name).chmod(0o644)
    json_write(shared / 'layout-v1.json', {'format': 1, 'root': str(root), 'baseline': baseline.name})
    (shared / 'layout-v1.json').chmod(0o644)
    print(json.dumps({'baseline': baseline.name, 'nextWebRoot': str(root / 'current/public'),
                      'note': 'Update only the target vhost root and verify it before enabling automatic deployment.'}))


if __name__ == '__main__':
    main()
