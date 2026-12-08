"""Skip stale default-branch releases; never package/deploy PR or fork refs."""
import json
import os
import re
from pathlib import Path
import urllib.parse
import urllib.request
from release_lib import SHA


def release_context(env):
    event = json.loads(Path(env['GITHUB_EVENT_PATH']).read_text())
    branch = event['repository']['default_branch']
    repository = env['GITHUB_REPOSITORY']
    commit = env['GITHUB_SHA']
    if (env.get('GITHUB_EVENT_NAME') not in ('push', 'workflow_dispatch') or
            env.get('GITHUB_REF') != 'refs/heads/' + branch or not SHA.fullmatch(commit) or
            not re.fullmatch(r'[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+', repository)):
        raise ValueError('Release operations require a trusted default-branch CI run')
    return repository, branch, commit


def main():
    repository, branch, commit = release_context(os.environ)
    url = f'https://api.github.com/repos/{repository}/git/ref/heads/{urllib.parse.quote(branch, safe="")}'
    request = urllib.request.Request(url, headers={'Accept': 'application/vnd.github+json',
        'Authorization': 'Bearer ' + os.environ['GITHUB_TOKEN'], 'User-Agent': 'perpus-qa-release'})
    with urllib.request.urlopen(request, timeout=20) as response:
        head = json.load(response)['object']['sha']
    if not SHA.fullmatch(head):
        raise ValueError('Invalid default-branch revision from GitHub')
    current = head == commit
    with open(os.environ['GITHUB_OUTPUT'], 'a') as stream:
        stream.write(f'current={str(current).lower()}\n')
    print(json.dumps({'currentDefaultHead': current, 'commit': commit, 'head': head}))


if __name__ == '__main__':
    main()
