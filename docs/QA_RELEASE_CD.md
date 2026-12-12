# Versioned releases and automatic QA deployment

The `QA CI` workflow now packages a passing default-branch commit, deploys that
exact package to the QA VPS, and validates the running release over HTTPS. The
first deployment needs the one-time server and GitHub setup below. Leave
`QA_CD_ENABLED` unset or `false` until setup is complete.

## Deployment target

| Setting | Configured value |
| --- | --- |
| SSH host / port | `148.135.137.184:22` |
| Deployment account | `perpus` |
| Application directory | `/var/www/perpustakaan-sd-binekas-qa` |
| Public QA origin | `https://perpus-qa.sekolahbinekas.sch.id` |
| Service command | `sudo -n /usr/bin/systemctl restart apache2` |
| Tested PHP version | PHP **8.4**, CLI and web handler |
| VPS CLI binary | `/usr/bin/php8.4` (global default may remain 8.2) |
| GitHub environment | Existing `qa` environment |

The provided restart command restarts the shared Apache service. Other sites
served by that Apache instance can briefly be interrupted. Their files and
vhost configuration are not changed by the deployment scripts.

## What happens on each eligible run

1. Existing PHP tests, all 70 API cases and the three-browser smoke matrix pass
   the **QA gate** against temporary runner applications.
2. **Package tested release** checks that the run still matches the current
   default-branch head. It archives that exact Git commit and installs production
   dependencies from `composer.lock` with `composer install --no-dev`.
3. The release artifact contains `release.tar.gz` and `manifest.json`. Its identity
   is `<full-commit-sha>-<workflow-run-id>-<run-attempt>`. The manifest records the
   archive checksum, Composer lock checksum, PHP version and SQL migration hashes.
   Packages and manifests contain no `.env`, runtime data, user uploads, Node
   dependencies or test reports. Production dependencies are included.
4. When the **repository variable** `QA_CD_ENABLED` equals `true`, **Deploy and
   validate QA release** checks freshness again, downloads that same artifact,
   verifies its checksums and streams it over SSH with a pinned host key.
5. A restricted server helper checks the QA configuration, extracts a new release,
   links the shared configuration/data, checks CLI PHP and dependencies, clears
   the shared application cache, switches `current`, and restarts Apache.
6. Hosted validation verifies `/health/release`, runs **65 API cases and six smoke
   cases** across Chromium, Firefox and WebKit, then verifies the release again.
   The response must match the expected commit, release ID, archive checksum,
   PHP 8.4, `APP_ENV=qa` and QA Supabase project reference.
7. Fixture recovery and report publication must also succeed before the release
   is marked validated. Activation/test failures attempt to restore the previous
   application release and restart Apache. Recovery only rolls back the failed
   candidate if it is still current; it will not displace a newer release.

Pushes and manual runs on the repository's **default branch** can package/deploy.
PRs, other branches, fork PRs and Dependabot runs cannot deploy. The current push
triggers include `master` and `main`; update the trigger if the default branch is
renamed to something else. A run that became stale skips packaging/deployment.
The existing backend concurrency lock covers deployment and hosted validation.

This workflow implements QA delivery. The separate
[production CD workflow](PRODUCTION_CD.md) now implements approval-gated promotion,
server-private snapshots, reviewed migration handling, read-only checks and
production rollback. It stays disabled until its production setup is completed.
The QA workflow still does **not** apply SQL; required QA migrations must already
exist. Application rollback does not undo SQL or shared data changes.

## 1. Merge the reviewed implementation with deployment disabled

Review the changes and merge them into the default branch through the normal QA
gate. Do not create `QA_CD_ENABLED=true` yet. The new package job can run safely
while deployment is disabled. In the passing run, confirm the artifact named
`release-<sha>-<run-id>-<attempt>` contains the archive and manifest.

Keep the existing required **QA gate** check for PRs. Do not require deployment
jobs on PRs, because they deliberately run only on the default branch.

## 2. Check the VPS prerequisites

Use your existing administrator-capable login, from your Mac:

```sh
ssh -p 22 perpus@148.135.137.184
cd /var/www/perpustakaan-sd-binekas-qa
git status --short
git rev-parse HEAD
/usr/bin/php8.4 -v
/usr/bin/php8.4 -r 'foreach (["intl","mbstring","curl","fileinfo","openssl"] as $e) { echo $e,": ",extension_loaded($e) ? "yes" : "NO",PHP_EOL; }'
python3 --version
command -v systemctl
id perpus
getent group www-data
df -h /var/www
sudo apache2ctl -S
command -v setfacl
```

Your prerequisite output confirms Apache owns the QA HTTP/HTTPS vhosts and
`nginx` is unavailable. Use the Apache instructions below and skip all Nginx
commands. The QA vhost files are:

```text
/etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa.conf
/etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa-le-ssl.conf
```

Your follow-up results confirm `/usr/bin/php` defaults to **8.2.29**, but PHP 8.4
CLI is already installed, PHP 8.4-FPM is absent, and `setfacl` is absent. Apache
loads `php_module` and the QA vhosts have no FPM handler. Follow the
[QA-specific PHP 8.4 setup](QA_PHP84_SETUP.md) before continuing. It installs ACL
and FPM support, routes only QA to a dedicated pool, and verifies the actual web
runtime. The deployment helper now selects `/usr/bin/php8.4` explicitly, so the
global CLI alternative and other sites' Apache PHP module can stay unchanged.

The inspection commands used to establish that setup are:

```sh
cat /etc/os-release
sudo apache2ctl -M
sudo grep -nE 'DocumentRoot|<Directory|SetHandler|ProxyPassMatch|FilesMatch|Include' /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa.conf /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa-le-ssl.conf
ls /etc/php
apt-cache policy php8.4-cli php8.4-fpm
```

CLI output alone does not establish the web PHP version; the linked setup guide
includes a temporary HTTP runtime probe. Python 3.10, the `www-data` web account,
`/usr/bin/systemctl`, and reported free space meet their prerequisites. Keep
`QA_CD_ENABLED` disabled until the runtime setup and later deployment steps pass.

Requirements:

- Python 3.8+ and `setfacl` are available. For Ubuntu/Debian, install ACL support
  with `sudo apt-get update` followed by `sudo apt-get install acl` if needed.
- `/usr/bin/php8.4` and the **actual QA web PHP handler** use PHP 8.4 with the listed
  extensions. The health endpoint verifies the web runtime, independently of CLI.
  If these differ, configure the QA handler before enabling CD. Do not change a
  shared production PHP handler without checking production compatibility.
- `systemctl` is `/usr/bin/systemctl`; otherwise adjust both the helper and its
  sudoers rule in a reviewed change before setup.
- The PHP web worker is `www-data`. The bootstrap grants it shared-data access.
  Adapt the reviewed helper first if your VPS uses another web account.
- Apache is covered by your supplied restart command. In the linked QA FPM
  setup, the pool disables OPcache and the realpath cache so it sees changed
  release symlinks without an FPM restart on every deployment. FPM configuration
  changes still need an FPM restart. Different arrangements must define an
  equivalent code/path refresh strategy before enabling CD.
- There is room for a copy of the existing application/data and subsequent
  releases. Automatic pruning is not enabled.

On a different host that actually uses Nginx, `sudo nginx -T` prints its
configuration: inspect it locally and keep it private.
Identify the exact QA Nginx/Apache vhost files and record their old roots before
editing. Keep production's vhost untouched.

## 3. Prepare QA configuration and bootstrap the release layout

Schedule a brief QA maintenance window: stop manual QA edits and test runs while
copying uploads, sessions and runtime data. CD is still disabled. In the existing
QA checkout, fetch and select the reviewed commit containing these scripts:

```sh
cd /var/www/perpustakaan-sd-binekas-qa
git fetch origin
git checkout --detach REVIEWED_COMMIT_SHA
```

Replace `REVIEWED_COMMIT_SHA` with the full, passing commit from step 1. If Git
reports local modifications, review/preserve them before continuing; do not force
checkout or delete local files. The original ignored `.env` remains on the VPS.

Edit it privately:

```sh
nano /var/www/perpustakaan-sd-binekas-qa/.env
```

Confirm these values, preserving the existing **QA** service-role key and other
working settings:

```dotenv
CI_ENVIRONMENT = production
APP_ENV = qa
CI_BASE_URL = https://perpus-qa.sekolahbinekas.sch.id/
SUPABASE_URL = https://YOUR_QA_PROJECT_REF.supabase.co
```

`production` here is CodeIgniter's runtime mode; the deployment label is `qa`.
Use the same QA reference as GitHub's `QA_SUPABASE_PROJECT_REF`. No production
Supabase value belongs here. Do not display or commit the complete environment.

Run the one-time bootstrap, replacing the reference placeholder:

```sh
sudo python3 scripts/cd/bootstrap_qa.py --qa-project-ref YOUR_QA_PROJECT_REF
```

The resulting layout is:

```text
/var/www/perpustakaan-sd-binekas-qa/
  current -> releases/bootstrap-<old-sha>-<timestamp>
  releases/
    bootstrap-<old-sha>-<timestamp>/
    <sha>-<run-id>-<attempt>/          # future releases
  incoming/                          # uploaded files and deployment journals
  shared/
    .env
    writable/
    uploads/
    layout-v1.json
  app/, public/, vendor/, ...        # original checkout retained
```

Bootstrap copies the existing `.env`, `writable` and `public/uploads` into
`shared`, snapshots the existing application as the initial rollback target,
and installs the root-owned SSH helper in `/usr/local/lib/perpus-qa/`.
It preserves the original checkout. The first baseline is your existing app;
its `bootstrap.json` records the checkout commit, without asserting an immutable
CI artifact identity.

Bootstrap is idempotent once its layout marker exists. A partial setup stops
for review rather than overwriting data. Do not delete partial shared data and
rerun blindly. Later helper upgrades require installing the reviewed versions
of `release_lib.py` and `qa_deploy.py` into `/usr/local/lib/perpus-qa/` as root;
ordinary app releases do not replace the privileged helper.

## 4. Point only the QA web server at `current/public`

The new QA document root is:

```text
/var/www/perpustakaan-sd-binekas-qa/current/public
```

Use the topology found in step 2:

- **Your VPS: Apache with the dedicated QA PHP 8.4-FPM pool:** update the QA HTTP
  and HTTPS vhosts' `DocumentRoot` and matching `<Directory ...>` paths to the
  new root. Preserve rewrite/`AllowOverride`, TLS settings and each vhost's
  `Include /etc/apache2/perpus-qa-php84.conf`. No Nginx changes are needed.
- **Nginx proxies PHP/application requests to Apache:** update the QA Apache
  `DocumentRoot` and matching `<Directory ...>` path to the new root. Preserve
  its existing rewrite/`AllowOverride` rules. If Nginx serves QA static files
  directly, update that QA `root` as well. Keep the existing proxy port.
- **Nginx serves PHP through PHP-FPM:** update the QA Nginx `root`, preserve the
  working front-controller rule and correct FPM socket. Use a resolved script
  path such as `$realpath_root$fastcgi_script_name` where appropriate for the
  existing configuration, and meet the PHP/FPM prerequisites in step 2. The
  supplied Apache restart must be reviewed for this topology before enabling CD.

After editing the actual QA vhost files:

```sh
sudo apache2ctl configtest
sudo systemctl restart apache2
curl --fail --silent --show-error --output /dev/null https://perpus-qa.sekolahbinekas.sch.id/login
```

For your Apache-only VPS, those are the applicable commands. Only on a host
that also uses Nginx, validate with `sudo nginx -t` before service changes and
reload Nginx with `sudo systemctl reload nginx` after changing its configuration.

Open QA in your browser and verify its login and existing uploaded images. Also
check production's login page still loads. Resume QA work only after the new
root is working. The bootstrap app can return 404/503 for `/health/release` until
the first newly packaged release is deployed; verify `/login` at this point.

Once traffic uses `current/public`, update the live configuration in
`shared/.env`, not the retained checkout's `.env`. The same applies to shared
uploads and runtime data. Never resume `git pull` deployment into a release
directory; releases are created from the CI artifact.

## 5. Permit the specific Apache restart

As the VPS administrator:

```sh
sudo visudo -f /etc/sudoers.d/perpus-qa-cd
```

Add this single rule:

```sudoers
perpus ALL=(root) NOPASSWD: /usr/bin/systemctl restart apache2
```

Validate it, then test from a shell logged in as `perpus`:

```sh
sudo chmod 440 /etc/sudoers.d/perpus-qa-cd
sudo visudo -cf /etc/sudoers.d/perpus-qa-cd
sudo -n /usr/bin/systemctl restart apache2
```

This test restarts Apache. The deployment helper does not need unrestricted
passwordless sudo, and does not run as root.

## 6. Create a dedicated Actions SSH key

On your **Mac**, choose a new filename that does not already exist:

```sh
ssh-keygen -t ed25519 -C github-actions-perpus-qa -f ~/.ssh/perpus_qa_actions -N ''
cat ~/.ssh/perpus_qa_actions.pub
```

Copy the **public** line only. In your existing **VPS login as `perpus`**:

```sh
mkdir -p ~/.ssh
chmod 700 ~/.ssh
nano ~/.ssh/authorized_keys
```

Append one line, replacing the public key placeholder while keeping its prefix:

```text
restrict,command="/usr/bin/python3 /usr/local/lib/perpus-qa/qa_deploy.py" ssh-ed25519 YOUR_PUBLIC_KEY github-actions-perpus-qa
```

Preserve your existing administrator/login keys. Then:

```sh
chmod 600 ~/.ssh/authorized_keys
```

The dedicated key accepts only the helper's `upload`, `deploy`, `status`,
`finalize` and conditional `rollback` commands, always for the fixed QA path.
It cannot open an interactive shell, run SCP, or choose another application
directory. Use your original login key for server administration.

## 7. Record the trusted VPS SSH host key

Through the trusted VPS console/existing verified administrator connection:

```sh
sudo ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
sudo awk '{print "148.135.137.184 " $1 " " $2}' /etc/ssh/ssh_host_ed25519_key.pub
```

Verify the fingerprint using the VPS provider console or another trusted channel.
The second command prints the line needed for `QA_SSH_KNOWN_HOSTS`. Copy the
whole line beginning `148.135.137.184 ssh-ed25519 ...`. The pipeline requires
strict host verification; do not replace this with an unverified runtime scan.

On your Mac, with that host already verified in your SSH known-hosts file, test
the restricted key:

```sh
ssh -F /dev/null -T -p 22 -i ~/.ssh/perpus_qa_actions -o IdentitiesOnly=yes -o IdentityAgent=none -o BatchMode=yes -o StrictHostKeyChecking=yes perpus@148.135.137.184 status
```

Expect JSON containing the bootstrap release ID. If you get a shell error or
login banner instead, check that the dedicated key selected the forced-command
entry and that the root-owned helper can be read. Do not enable CD yet.

### Diagnose an SSH upload failure or exit 255

Exit 255 does not identify a specific cause. The upload wrapper previously hid
the underlying SSH diagnostic. It now emits a fixed diagnostic code and remedy
without echoing raw SSH/server output, key bytes, environment values or records.
The first manifest-upload failure occurs before this attempt can activate a release;
there may be a staged manifest, but the `deploy` command has not been reached.

After merging this update into the default branch, run **Actions → QA SSH check →
Run workflow**, selecting `master` (or the actual default branch). This separate
read-only workflow uses the same `qa` environment secrets as deployment. It checks
that the private key parses without a passphrase, prints only public SHA-256
fingerprints, and invokes the existing restricted helper's `status`. It does not
upload a release, restart a service, invoke Supabase, or run mutation tests.
No VPS helper update is required for this diagnostic workflow.

The normal QA deployment job also runs this preflight before installing its
validation runtime/browsers, so SSH problems fail sooner. Windows CRLF key/host
file line endings are normalized to LF. Other malformed key material still fails.

| Diagnostic | Next action |
| --- | --- |
| `private_key_invalid` / fingerprint check failed | Recopy the complete multiline private key and complete verified host-key line into their respective secrets; client and server keys are different. |
| `private_key_encrypted` | Use the dedicated unencrypted Actions key. An interactive passphrase/agent is intentionally unavailable in CI. |
| `authentication_failed` | Compare the deployment public fingerprint with the authorized key for `perpus`; verify the GitHub `qa` environment contains the matching private key. |
| `host_key_untrusted` / `host_key_changed` | Compare the pinned host fingerprint with the VPS's actual host public key through a trusted connection. Update the secret only after verification. |
| `connection_timeout` / `network_unreachable` | Inspect VPS/provider routing and firewall access to port 22 from the runner. A working Mac connection does not prove runner access. |
| `connection_refused` | Inspect `sudo systemctl status ssh --no-pager` and the port-22 listener. |
| `connection_closed` | Inspect SSH logs, connection limits, firewall and any Fail2ban block. This code alone does not prove a ban. |
| `forced_command_missing` | Ensure the dedicated key has its forced-command prefix and no unrestricted duplicate entry. |
| `remote_helper_missing` / `remote_layout` / `remote_permissions` | Inspect installed helper files, release layout, `.deploy.lock` and `incoming` ownership for `perpus`. |
| `ssh_timeout` | Inspect the remote deployment state before retrying; a lost response can occur after a remote operation completed. |

On your **Mac**, compare the deployment fingerprint without displaying the private key:

```sh
ssh-keygen -lf ~/.ssh/perpus_qa_actions.pub -E sha256
```

On the **VPS in a normal verified perpus administrator session**:

```sh
ssh-keygen -lf ~/.ssh/authorized_keys -E sha256
sudo ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256
sudo journalctl -u ssh --since '15 minutes ago' --no-pager
```

The first fingerprint must correspond to the deployment key; the host fingerprint
must match the pinned host key. For authentication errors, preserve your unrelated
administrator keys and edit only the dedicated matching entry. Keep it on one
physical line with `restrict,command="/usr/bin/python3 /usr/local/lib/perpus-qa/qa_deploy.py"`.
The SSH journal can distinguish rejected keys from refused/closed connections.
Retain strict host-key verification while diagnosing.

If the private-key secret needs replacing, on the **Mac** copy the original QA
key directly, then paste it into **Settings → Environments → qa →
QA_SSH_PRIVATE_KEY** in the main repository:

```sh
pbcopy < ~/.ssh/perpus_qa_actions
```

Use the original QA key, rather than the separate production key. Do not paste
private keys or server environment contents into diagnostics/discussions. Share
the fixed error code and public fingerprints when requesting further help.

## 8. Configure GitHub, then enable CD

In **Settings → Environments → qa → Environment secrets**, add:

| Secret | Value |
| --- | --- |
| `QA_SSH_PRIVATE_KEY` | Complete contents of the new Mac file `~/.ssh/perpus_qa_actions`, including BEGIN/END lines |
| `QA_SSH_KNOWN_HOSTS` | Verified `148.135.137.184 ssh-ed25519 ...` host-key line from step 7 |

Paste the private key directly into the secret field; never commit it or include
it in screenshots/reports. Keep the existing environment settings:

- Variables: `QA_USERNAME`, `QA_SUPABASE_PROJECT_REF`, `QA_SUPABASE_URL`.
- Secrets: `QA_PASSWORD`, `QA_SUPABASE_SERVICE_ROLE_KEY`.

If Actions are restricted, also allow `actions/download-artifact`, in addition
to the existing checkout, setup-node, setup-php and upload-artifact Actions.
Every action remains pinned to a full commit.

Finally open **Settings → Secrets and variables → Actions → Variables → New
repository variable** and add:

```text
Name: QA_CD_ENABLED
Value: true
```

This flag must be a **repository variable**, because the deployment job's
condition is evaluated before environment settings load. SSH keys belong to the
`qa` environment. Environment secrets are only available to jobs referencing
that environment. See [GitHub's environment reference](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments).

The `qa` environment is shared with trusted same-repository PR test jobs. Keep
push permissions restricted to trusted collaborators. Contributors who can edit
workflows using that environment can request its secrets. Fork/Dependabot QA
jobs remain blocked. Production will need its own separate protected environment.

## 9. Run and verify the first automatic deployment

1. Open **Actions → QA CI → Run workflow**, select the **default branch**, and
   run it. A new push to the default branch also triggers the full pipeline.
2. Wait for the existing tests and **QA gate** to pass.
3. Confirm **Package tested release** uploaded the release artifact.
4. Confirm **Deploy and validate QA release** uploaded/activated it, passed all
   71 hosted cases, recovered fixtures, verified the same release afterward,
   and marked the candidate validated.
5. In a browser, open
   `https://perpus-qa.sekolahbinekas.sch.id/health/release`. Its commit must match
   the Actions run, its PHP version must be `8.4`, and its environment must be `qa`.
6. Open the run's **Artifacts** section. `qa-deployment-<run-id>-<attempt>` contains
   redacted HTML/JUnit results, deployment receipts and `validation.json` with
   verified release identity and cleanup counts. Open
   `public/index.html` (or the downloaded artifact's corresponding HTML path).
   Both release and deployment artifacts are retained for 30 days.

The endpoint reads the active package's metadata through the actual web PHP
runtime. It returns public identity fields only and sends `Cache-Control:
no-store`. It does not query or mutate application data. Readiness also checks
the QA migration prerequisite; the borrowing/returning tests exercise QA data
with isolated fixtures and targeted recovery.

The standalone **QA hosted validation** workflow remains available for manual
checks. Its ordinary mode does not assert an independently verified deployed
commit; the automated deployment job always requires the full release proof.

## Recovery and maintenance

To stop **future** deployments, set repository variable `QA_CD_ENABLED=false`.
An already running job retains its evaluated settings; let it finish or cancel
it and check the VPS state. Cancellation or runner/VPS outages can prevent
cleanup and rollback steps, so inspect the final link/service after interruption.

From your Mac, using the dedicated key and verified host:

```sh
ssh -T -p 22 -i ~/.ssh/perpus_qa_actions -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes perpus@148.135.137.184 status
ssh -T -p 22 -i ~/.ssh/perpus_qa_actions -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes perpus@148.135.137.184 rollback FAILED_CANDIDATE_RELEASE_ID
```

Replace the candidate ID with the full release ID from the run/manifest. Rollback
restores that candidate's recorded predecessor only when the candidate is still
current. Repeating it after rollback, or after a newer deployment, changes
nothing. Check QA login and Apache status afterward. If a restart fails, the
previous symlink can be restored while the service still needs administrator
repair; a restored link alone does not prove service availability.

Using your **administrator login**, inspect:

```sh
readlink -f /var/www/perpustakaan-sd-binekas-qa/current
sudo systemctl status apache2 --no-pager
sudo journalctl -u apache2 -n 100 --no-pager
```

QA application logs now live in `shared/writable/logs`. Upload journals live in
`incoming/<release-id>/deployment-state.json`. Runtime settings, sessions,
uploads and the QA database survive application rollback. Review logs privately.

Retain the current release and each required rollback target. Review disk usage
and prune older releases/incoming files manually only when they are no longer
referenced. The pipeline does not delete historical releases or provide database
backups. Future production delivery must define compatible migrations, backups
and approval separately before promoting the same packaged artifact.

## Local validation

```sh
npm run test:ci-tools
npm run test:cd-tools
XDEBUG_MODE=coverage php vendor/bin/phpunit
```

Deployment-helper tests use temporary directories and simulated service restarts.
They cover exact-commit packaging, configuration isolation, corrupt uploads,
archive traversal/link rejection, bootstrap preservation, failed activation,
validation finalization, idempotent replay and conditional rollback. Release
probe/report tests reject incomplete identity, wrong runtimes/backends, redirects,
missing proof and a revision change during validation.

These local checks do not configure the VPS or prove live SSH deployment. The
first complete live CD result must come from step 9 after the manual setup.

Implementation verification: 182 PHP tests (839 assertions), 22 Node helper/report
checks, and 14 Python release/deployment tests passed. Both workflow files passed
actionlint. A real Composer `--no-dev` package was also built from a temporary
commit of the application changes and activated in an isolated local layout.
Its HTTP health metadata, no-store response, shared upload preservation and
application rollback passed. Service restarts were simulated; this rehearsal
made no VPS or database changes. Local rehearsal evidence is ignored under
`build/cd-rehearsal/` and is not a deployable GitHub release.

After confirming the VPS's PHP layout, the helper was updated to select
`/usr/bin/php8.4` without changing the global PHP alternative. All 15 deployment
tests passed, including rejection of other runtime versions before cache clear.
The dedicated QA pool/Apache templates and manual verification steps are in
[the PHP 8.4 setup guide](QA_PHP84_SETUP.md).
