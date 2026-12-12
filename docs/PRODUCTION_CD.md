# Approve and promote the QA release to production

QA release packaging, deployment and its 71 hosted checks are already working.
`.github/workflows/production.yml` adds the remaining two CD stages: approved
promotion with controlled migrations, then read-only production verification and
conditional application rollback. This implementation has **not** changed the VPS
or production database. Complete the one-time setup below before enabling it.

## Fixed target and release flow

| Setting | Value |
| --- | --- |
| SSH | `perpus@148.135.137.184`, port `22` |
| Production directory | `/var/www/perpustakaan-sd-binekas` |
| Production origin | `https://perpus.sekolahbinekas.sch.id` |
| Deployment helper | `/usr/local/lib/perpus-production/prod_deploy.py` |
| CLI PHP | `/usr/bin/php8.4` |
| Web PHP | Dedicated PHP 8.4-FPM master, systemd unit `perpus-production-php` |
| Private DB connection file | `/etc/perpus-production/database.env`, root:perpus, `0640` |
| Private DB backups | `/var/backups/perpus-production`, perpus:perpus, `0700` |
| GitHub environment | `production`, with required reviewers |
| Enablement flag | Repository variable `PRODUCTION_CD_ENABLED=true` |

The production FPM master is independent of the shared `php8.4-fpm` service used
by QA. Each production activation/rollback restarts only `perpus-production-php`,
refreshing its OPcache and path cache. Production code releases do not need an
Apache restart. Initial vhost/module configuration still needs an Apache reload;
this Apache instance also serves other sites.

The workflow is **manually dispatched from the default branch**. `promote`
requires a successful main-repository QA CI run ID and full run attempt. It checks
the QA gate, package job, deployed-QA job, finalization receipt, 71/71 hosted
results, cleanup and web release proof. Archive and manifest hashes must match
the QA receipts. Checks repeat after production approval. No rebuild or `git pull`
is used to promote application code.

The workflow checks that `production` actually has required reviewers and that
GitHub recorded an approval for the current production workflow run. Production
credentials are used only in the protected deployment job. The request summary
and `production-request-<run>-<attempt>` artifact show the selected package and
migration mode before approval. See [GitHub deployment review](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/review-deployments).

`rollback` is a separate approved action. It restores the specified current
candidate's recorded predecessor, never an arbitrary path. Automatic recovery
does the same after deployment/check failure. A stale request cannot overwrite
a changed current release; late recovery cannot replace a newer deployment.

## 1. Merge the implementation and get a fresh passing QA release

Keep `PRODUCTION_CD_ENABLED` unset or `false`. Merge the production workflow,
helpers, configuration templates, tests and `supabase/migrations/cd-policy.json`
into the main repository. Let its default-branch QA CI workflow complete,
including actual QA deployment, hosted checks and cleanup.

Use a **new full run after this change**. Earlier packages lack the migration
policy and fail the production preflight. The policy file is included in the
archive; production tests/run artifacts do not enter the application package.
Record the new QA run ID, attempt, full commit SHA and release ID. Artifact
names remain `release-<sha>-<qa-run>-<attempt>` and
`qa-deployment-<qa-run>-<attempt>`, retained for 30 days. An expired/missing
package or missing QA proof stops promotion; rerun the complete QA workflow to
produce a new eligible package.

Prepare the setup scripts in a **separate tools checkout** on the VPS, so fetching
them does not deploy application code to production before approval:

```sh
production_tools="$HOME/perpus-cd-setup"
production_repo_url=$(git -C /var/www/perpustakaan-sd-binekas-qa remote get-url origin)
git clone --no-checkout "$production_repo_url" "$production_tools"
git -C "$production_tools" checkout --detach FULL_REVIEWED_SETUP_COMMIT_SHA
```

Replace the SHA with the reviewed main-repository commit containing these files.
If that tools directory already exists, inspect its state and fetch/select the
reviewed commit there. Keep production's live checkout at its existing revision.
All following VPS commands assume `production_tools` names this tools checkout.

## 2. Inspect production and arrange a brief maintenance window

On the VPS in your normal administrator-capable `perpus` session:

```sh
sudo apache2ctl -S
sudo apache2ctl -M
/usr/bin/php8.4 -v
/usr/sbin/php-fpm8.4 -v
/usr/bin/php8.4 -r 'foreach (["intl","mbstring","curl","fileinfo","openssl"] as $e) { echo $e,": ",extension_loaded($e) ? "yes" : "NO",PHP_EOL; }'
command -v setfacl
df -h /var/www /var/backups
git -C /var/www/perpustakaan-sd-binekas rev-parse HEAD
sudo grep -nE 'DocumentRoot|<Directory|SetHandler|ProxyPassMatch|FilesMatch|Include' /etc/apache2/sites-enabled/perpustakaan-sd-binekas.conf /etc/apache2/sites-enabled/perpustakaan-sd-binekas-le-ssl.conf
```

PHP/FPM 8.4 and ACL were installed during QA setup; verify them rather than
switching the global CLI alternative or Apache PHP module. The extension list
must report `yes`. The new production service below replaces only production's
PHP handler. Keep other sites' modules, roots, ports and TLS settings unchanged.

For the initial data copy/root change, pause production writers and uploads.
One option is a temporary production-only maintenance rule near the start of
each production `<VirtualHost>` before its existing rewrite rules:

```apache
RewriteEngine On
RewriteRule ^ - [R=503,L]
```

Back up both original vhosts before adding temporary rules. Test Apache syntax
and reload it; allow existing production requests to finish before copying data.
Do not stop the shared Apache service. Keep these temporary rules until the new
layout and handler are ready. Later artifact deployments preserve shared data
and do not repeat this initial copy.

```sh
production_initial_backup=$(sudo mktemp -d /var/backups/perpus-production-initial-XXXXXXXX)
sudo cp -L -p /etc/apache2/sites-enabled/perpustakaan-sd-binekas.conf "$production_initial_backup/http.conf"
sudo cp -L -p /etc/apache2/sites-enabled/perpustakaan-sd-binekas-le-ssl.conf "$production_initial_backup/https.conf"
printf 'Production setup backup: %s\n' "$production_initial_backup"
```

Record that path. After enabling the temporary rules:

```sh
sudo apache2ctl configtest
sudo systemctl reload apache2
sudo cp -a /var/www/perpustakaan-sd-binekas/. "$production_initial_backup/app/"
```

Continue only if these operations succeed. This root-only backup contains private
application files and credentials. It is separate from the database snapshot.

## 3. Bootstrap the production release layout

Edit production's existing environment privately:

```sh
sudo nano /var/www/perpustakaan-sd-binekas/.env
```

Preserve its current production keys and confirm:

```dotenv
CI_ENVIRONMENT = production
APP_ENV = production
CI_BASE_URL = https://perpus.sekolahbinekas.sch.id/
SUPABASE_URL = https://YOUR_PRODUCTION_PROJECT_REF.supabase.co
```

Use the existing production project's reference, not QA's. Then:

```sh
sudo python3 "$production_tools/scripts/cd/bootstrap_production.py" --production-project-ref YOUR_PRODUCTION_PROJECT_REF
```

This snapshots the existing app as `releases/bootstrap-<old-sha>-<timestamp>`,
copies `.env`, `writable` and uploads into `shared`, configures their owners/ACLs,
creates `current`, and installs the root-owned production helper. The original
checkout remains in place for setup recovery. The production helper's target is
fixed to the production root; the QA helper remains restricted to QA.

The resulting web root will be:

```text
/var/www/perpustakaan-sd-binekas/current/public
```

Layout initialization is idempotent once its marker exists. Partial layouts
stop for review. After conversion, live settings belong in `shared/.env` and
application changes arrive as releases, rather than Git changes in `current`.

## 4. Install the dedicated production PHP service and vhost handler

```sh
sudo install -d -o root -g root -m 755 /etc/perpus-production
sudo install -o root -g root -m 644 "$production_tools/scripts/cd/config/production-php-fpm.conf" /etc/perpus-production/php-fpm.conf
sudo install -o root -g root -m 644 "$production_tools/scripts/cd/config/perpus-production-php.service" /etc/systemd/system/perpus-production-php.service
sudo install -o root -g root -m 644 "$production_tools/scripts/cd/config/production-apache-php84.conf" /etc/apache2/perpus-production-php84.conf
sudo /usr/sbin/php-fpm8.4 -t --fpm-config /etc/perpus-production/php-fpm.conf
sudo systemd-analyze verify /etc/systemd/system/perpus-production-php.service
sudo systemctl daemon-reload
sudo systemctl enable --now perpus-production-php
sudo systemctl status perpus-production-php --no-pager
sudo ls -l /run/perpus-production/php-fpm.sock
```

The service must be active and the socket must exist. The pool defaults to four
on-demand workers; tune that setting to measured production needs later. Unlike
QA's cache-disabled pool, this master enables OPcache and restarts on releases.

Edit **only the production HTTP and HTTPS vhosts**:

```sh
sudo nano /etc/apache2/sites-enabled/perpustakaan-sd-binekas.conf
sudo nano /etc/apache2/sites-enabled/perpustakaan-sd-binekas-le-ssl.conf
```

Change both `DocumentRoot` and matching `<Directory ...>` paths to
`/var/www/perpustakaan-sd-binekas/current/public`. Preserve rewrite/AllowOverride
rules and certificates. Inside each production `<VirtualHost>`, add:

```apache
Include /etc/apache2/perpus-production-php84.conf
```

Keep the temporary maintenance rules until the edits are complete. Apache's
`proxy_fcgi` module should already be enabled for QA; confirm it appears in
`apache2ctl -M`. Test syntax, remove only the temporary maintenance rules, test
again, and reload Apache:

```sh
sudo apache2ctl configtest
sudo systemctl reload apache2
curl --fail --silent --show-error --output /dev/null https://perpus.sekolahbinekas.sch.id/login
```

Verify production login and existing uploaded images, plus QA/other site login
pages. The baseline app can return 404/503 on `/health/release` until its first
packaged deployment; that alone does not indicate failed initial setup.

To confirm the actual handler, use the temporary runtime probe from
[the QA PHP guide](QA_PHP84_SETUP.md#5-verify-the-actual-qa-web-php-runtime), replacing
its directory with `/var/www/perpustakaan-sd-binekas/current/public` and its URL
with the production origin. Expect `php=8.4`, `sapi=fpm-fcgi`, all extensions
enabled, and **OPcache enabled**. The QA-only zero-cache expectations do not apply
to production. Remove the probe after checking it.

If initial setup fails, restore the two original production vhost contents from
the private setup backup, validate and reload Apache. That returns traffic to
the original checkout. Do not delete shared data or the baseline while repairing
setup. This initial recovery differs from later release rollback.

## 5. Configure server-private database access and backups

No production database password or service-role key is sent to GitHub Actions.
The VPS helper reads its DB connection from a private file, requiring the target
project, port 5432, database `postgres`, and `verify-full` TLS.

In the **production** Supabase dashboard, open **Connect**. A direct database
connection uses `db.<project-ref>.supabase.co` / user `postgres`. For IPv4-only
connectivity, select **Session pooler**: use its exact host, port **5432**, and
username `postgres.<production-ref>`. Transaction port 6543 is rejected.
[Supabase connection guidance](https://supabase.com/docs/guides/database/connecting-to-postgres).

In SQL Editor, run `SHOW server_version;` to identify the server major. Install
PostgreSQL client tools at least that new. Ubuntu 22.04's default client may be
too old; if needed use the official PostgreSQL APT setup:

```sh
sudo apt-get install postgresql-common
sudo /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh
sudo apt-get update
sudo apt-get install postgresql-client-18
```

The example installs client **18**, not a database server. If your Supabase server
is newer, install that matching client major instead and adjust `PG_BIN_DIR`.
See [PostgreSQL's Ubuntu instructions](https://www.postgresql.org/download/linux/ubuntu/).

Create the private storage and connection file:

```sh
sudo install -d -o perpus -g perpus -m 700 /var/backups/perpus-production
sudo install -o root -g perpus -m 640 "$production_tools/scripts/cd/config/production-database.env.example" /etc/perpus-production/database.env
sudo nano /etc/perpus-production/database.env
```

That `install` command is for the **first setup**; do not overwrite an existing
configured secret file during upgrades. Set `PGHOST`, `PGPORT`, `PGDATABASE`,
`PGUSER`, `PGPASSWORD`, `PGSSLMODE`, `PGSSLROOTCERT`, and `PG_BIN_DIR` using the
template. For client 18, use `PG_BIN_DIR=/usr/lib/postgresql/18/bin`. Enter the
database password privately; it is different from the Supabase service-role key.

Use the system CA bundle if it validates the database certificate. Otherwise
install the production database's trusted CA certificate from the Supabase
dashboard and point `PGSSLROOTCERT` to it. Keep `PGSSLMODE=verify-full`; connection
validation must pass before deployment.

Each promotion creates a custom-format `public` schema dump, including data,
sequences, functions, policies and **ACLs**, before migration handling. It decodes
the entire archive to check readability and stores its SHA-256. Backups remain
in the private VPS directory and never enter GitHub artifacts. A backup failure
prevents SQL changes and activation. `pg_dump` must be at least the server major.

This scope matches the application's public-schema persistence. It does not
include other Supabase schemas, global roles, Storage file objects or local
website uploads. Shared uploads are preserved separately; retain an independent
file/off-site backup too. This is not a complete Supabase disaster-recovery
system or a scheduled backup service. Free-plan projects can use exported
backups; Supabase recommends keeping exports off-site.
[Supabase backup guidance](https://supabase.com/docs/guides/platform/backups).

## 6. Configure the restricted production key and narrow restart permission

As VPS administrator:

```sh
sudo visudo -f /etc/sudoers.d/perpus-production-cd
```

Add exactly:

```sudoers
perpus ALL=(root) NOPASSWD: /usr/bin/systemctl restart perpus-production-php
```

Then validate and test as `perpus` (this briefly restarts production PHP):

```sh
sudo chmod 440 /etc/sudoers.d/perpus-production-cd
sudo visudo -cf /etc/sudoers.d/perpus-production-cd
sudo -n /usr/bin/systemctl restart perpus-production-php
```

On your **Mac**, create a separate key at a new filename:

```sh
ssh-keygen -t ed25519 -C github-actions-perpus-production -f ~/.ssh/perpus_production_actions -N ''
cat ~/.ssh/perpus_production_actions.pub
```

In a normal **VPS session as perpus**, keep your administrator session open and
edit `~/.ssh/authorized_keys`. Add exactly one entry for the dedicated public key:

```text
restrict,command="/usr/bin/python3 /usr/local/lib/perpus-production/prod_deploy.py" ssh-ed25519 YOUR_PUBLIC_KEY_DATA github-actions-perpus-production
```

Keep the prefix and public key on one physical line. Replace any unrestricted
duplicate of this exact key; preserve unrelated administrator and QA keys.

```sh
chmod 700 ~/.ssh
chmod 600 ~/.ssh/authorized_keys
```

The key permits only production `upload`, `deploy`, `status`, `database-check`,
`finalize`, and conditional `rollback`. It does not permit a shell or SCP.

Use the same independently verified server host-key line as QA: both use the
same host and port. On the **Mac**, test:

```sh
ssh -F /dev/null -T -p 22 -i ~/.ssh/perpus_production_actions -o IdentitiesOnly=yes -o IdentityAgent=none -o BatchMode=yes -o StrictHostKeyChecking=yes perpus@148.135.137.184 status
ssh -F /dev/null -T -p 22 -i ~/.ssh/perpus_production_actions -o IdentitiesOnly=yes -o IdentityAgent=none -o BatchMode=yes -o StrictHostKeyChecking=yes perpus@148.135.137.184 database-check YOUR_PRODUCTION_PROJECT_REF
```

Expect the baseline release ID from `status`, and `connected=true`, `readOnly=true`
and the PostgreSQL major from `database-check`. Shell `status: command not found`
means the forced key entry was not selected; see the troubleshooting section in
[the QA release guide](QA_RELEASE_CD.md).

## 7. Rehearse a private backup restore before enabling production CD

First create a server-private snapshot as `perpus`, using the new QA-validated
release ID and a unique numeric operation such as `202612110001-1`:

```sh
python3 "$production_tools/scripts/cd/backup_production.py" --project-ref YOUR_PRODUCTION_PROJECT_REF --release-id FULL_QA_VALIDATED_RELEASE_ID --operation UNIQUE_NUMERIC_ID-1
```

The snapshot lives at
`/var/backups/perpus-production/<release-id>-<operation>/public.dump`, with a
private `backup.json`. The operation must be positive digits followed by `-1`.
Use your **normal administrator SSH key**, not the restricted Actions key, to
copy the archive and its checksum metadata to private off-site storage or your
Mac. Verify `shasum -a 256` against `backup.json`.

Perform a restore rehearsal in an isolated local PostgreSQL/Supabase instance,
never QA or production. The target must provide the required extension schemas
and role names. In this application's baseline these include `pg_trgm` in
`public`, and `pgcrypto` / `uuid-ossp` in `extensions`; preserve Supabase role
names used by policies/ACLs. The database password is not part of the dump.

Use restore tools and a target server at least as new as the source dump/server.
Example on your Mac, with suitable Postgres.app tools installed, creates a **new private
local cluster**. Set `production_archive` to your private downloaded dump:

```sh
production_archive=/ABSOLUTE/PRIVATE/PATH/public.dump
restore_pg_bin=/Applications/Postgres.app/Contents/Versions/latest/bin
restore_work=$(mktemp -d /tmp/perpus-production-restore-XXXXXXXX)
restore_port=55439
"$restore_pg_bin/initdb" -D "$restore_work/data" -A trust -U postgres --no-locale -E UTF8
"$restore_pg_bin/pg_ctl" -D "$restore_work/data" -l "$restore_work/server.log" -o "-h '' -p $restore_port -k $restore_work" -w start
"$restore_pg_bin/psql" -X --host="$restore_work" --port="$restore_port" --username=postgres --dbname=postgres -v ON_ERROR_STOP=1 <<'SQL'
CREATE ROLE anon NOLOGIN;
CREATE ROLE authenticated NOLOGIN;
CREATE ROLE service_role NOLOGIN BYPASSRLS;
CREATE DATABASE perpus_restore_drill;
SQL
"$restore_pg_bin/psql" -X --host="$restore_work" --port="$restore_port" --username=postgres --dbname=perpus_restore_drill -v ON_ERROR_STOP=1 <<'SQL'
CREATE SCHEMA extensions;
CREATE EXTENSION pg_trgm WITH SCHEMA public;
CREATE EXTENSION pgcrypto WITH SCHEMA extensions;
CREATE EXTENSION "uuid-ossp" WITH SCHEMA extensions;
SQL
"$restore_pg_bin/pg_restore" --list "$production_archive" > "$restore_work/archive.list"
awk '!/ SCHEMA - public /' "$restore_work/archive.list" > "$restore_work/restore.list"
"$restore_pg_bin/pg_restore" --exit-on-error --no-owner --use-list="$restore_work/restore.list" --host="$restore_work" --port="$restore_port" --username=postgres --dbname=perpus_restore_drill "$production_archive"
"$restore_pg_bin/psql" -X --host="$restore_work" --port="$restore_port" --username=postgres --dbname=perpus_restore_drill -v ON_ERROR_STOP=1 <<'SQL'
SELECT count(*) FROM public.books;
SELECT count(*) FROM public.users;
SELECT count(*) FROM public.transactions;
SQL
"$restore_pg_bin/pg_ctl" -D "$restore_work/data" -m fast -w stop
```

The restore cluster accepts Unix-socket connections inside its private temporary
directory; TCP listening is disabled. Run each phase only after the previous
succeeds; stop the temporary cluster even if
restore fails. The TOC filter keeps the target's pre-provisioned `public` schema
while restoring its objects and ACLs. It does not disable constraints or discard
permissions. If your schema has additional roles/extensions, provision those in
this isolated target and repeat; a failed/incomplete restore is not a pass.
Compare restored business records/counts, constraints and function access rules
privately. Keep the archive and temporary cluster files outside Git and public
reports. The automated synthetic rehearsal proves the tooling path, not the
restorability of your actual production snapshot; this operator rehearsal covers
the latter.

## 8. Configure GitHub's production environment, then enable CD

In the main repository, create **Settings → Environments → production**.

1. Add at least one **Required reviewer**. If you are the sole reviewer and will
   initiate runs yourself, leave **Prevent self-review** disabled; otherwise
   another reviewer must approve your runs.
2. Restrict deployment branches to `master` (or the actual default branch).
3. Disable administrator bypass of protection rules where available. The workflow
   also checks for a recorded approval; bypass alone does not satisfy that check.
4. Add environment variable `PROD_SUPABASE_PROJECT_REF`, using the existing
   production project reference, which must differ from QA.
5. Add environment secret `PROD_SSH_PRIVATE_KEY`, with the complete new Mac
   private key file `~/.ssh/perpus_production_actions` including BEGIN/END lines.
   Copy it directly with `pbcopy < ~/.ssh/perpus_production_actions` on your Mac.
6. Add environment secret `PROD_SSH_KNOWN_HOSTS`, with the verified host public-key
   line for `148.135.137.184` used in the connection tests.

Do not add the database password or production service-role key to Actions.
The application keeps its existing credentials in `shared/.env`; administrative
DB access remains in the server-only private file. If the repository limits
allowed actions, retain checkout, upload-artifact and download-artifact access.
The workflow needs `contents: read` and `actions: read`, with no repository writes.

Only after the server, key, database connection and restore rehearsal succeed,
set **Settings → Secrets and variables → Actions → Variables** repository flag:

```text
PRODUCTION_CD_ENABLED=true
```

Environment secrets and approval rules apply to jobs referencing `production`.
The enablement flag is deliberately repository-scoped so it can gate job setup.
See [GitHub environment protection](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments).

## 9. Approve the first promotion

Open **Actions → Production CD → Run workflow**, selecting `master`:

| Input | Value |
| --- | --- |
| `action` | `promote` |
| `qa_run_id` | Successful new QA CI run ID from its Actions URL |
| `qa_run_attempt` | Its full successful attempt, usually `1` |
| `migration_mode` | `verify` if the exact migration is already applied; otherwise `apply` after review |
| `candidate_release_id` | Leave blank for promotion |

`verify` makes read-only schema/ledger checks; it does not create a migration
ledger or apply SQL. It checks both RPC bodies and permissions, the return
reference column, ledger-table RLS and unique return index. Existing objects with
different function bodies do not count as verified. If production needs the
canonical SQL, choose `apply` in a new reviewed request.

Both modes also require the underlying users/books/transactions columns and
book-condition enum used by the RPCs. An incompatible baseline stops deployment;
this pipeline does not reset or automatically reconstruct a production baseline.

`apply` accepts only the exact SHA-256-approved, rollback-compatible atomic loan
migration currently listed in `cd-policy.json` **and** in the installed server
helper. It creates a migration ledger, adopts already-matching SQL, or applies
the missing/changed canonical migration. Migration DDL, verification and ledger
recording share one transaction and advisory lock. Failure keeps the previous
application active. New/destructive/modified migrations are rejected until their
policy, postconditions and installed server helper are explicitly reviewed and
updated. Do not rewrite a historical migration to bypass this control.

After **Verify production release request** succeeds, review its source run,
commit, archive/manifest hashes and migration mode. Select **Review deployments →
production → Approve and deploy**. The job rechecks provenance and performs:

1. Compare current production with its preflight snapshot; stage the exact package.
2. Verify PHP/dependencies; take and validate the private DB snapshot.
3. Verify/apply approved compatible SQL.
4. Switch `current` and restart only the dedicated production PHP master.
5. GET `/health/release` and `/login` with valid HTTPS, no redirects or credentials.
   Require the selected commit, archive hash, production backend, label and PHP 8.4.
6. Finalize on success; otherwise attempt conditional rollback and verify the
   restored release/login. The initial legacy baseline has no packaged metadata,
   so its rollback proof combines the server link identity with the login check.

Production checks do not log in, borrow/return books, create test fixtures, or run
the QA mutation/race harness. Normal HTTP logging/session files may be touched.
Database connectivity/schema are checked through read-only PostgreSQL queries.

Selecting a release that is already current and validated is an idempotent
no-op followed by read-only checks; it does not rerun SQL or take another dump.
A failed check on that unchanged release does not automatically undo its earlier
successful deployment. An unfinished activation can still be recovered. For a
new migration/repair rollout, produce a fresh QA-validated release.

Artifacts `production-<run>-<attempt>` contain public intent, activation,
backup-checksum/migration metadata, HTTP results, finalization and recovery
receipts when those phases ran. No dump, SQL data, private key, DB password,
cookie or raw login response is uploaded. Retention is 30 days. Inspect job logs
as well; an artifact-upload outage is distinct from a failed application check.

## 10. Rollback, failures and maintenance

For an approved manual rollback, run **Production CD** again on `master` with:

```text
action: rollback
candidate_release_id: FULL_CURRENT_PRODUCTION_RELEASE_ID
```

QA run inputs are unused for rollback. Approve the `production` job. It restores
only that candidate's journaled predecessor, restarts the dedicated PHP service,
and runs read-only verification. If a newer release is current, it refuses to
displace it. An older QA run also cannot be promoted over a newer production
build through the normal promotion action; use the explicit rollback path.

The emergency equivalent from your Mac, with the dedicated key and verified host:

```sh
ssh -F /dev/null -T -p 22 -i ~/.ssh/perpus_production_actions -o IdentitiesOnly=yes -o IdentityAgent=none -o BatchMode=yes -o StrictHostKeyChecking=yes perpus@148.135.137.184 rollback FULL_CURRENT_PRODUCTION_RELEASE_ID
```

This direct administrator recovery bypasses the GitHub workflow approval; use
it only under your emergency-access policy and verify the resulting service and
login. Routine rollback should use the approved workflow.

Application rollback preserves shared configuration, files and database data.
It does **not** undo migrations or restore old DB data automatically. Approved
SQL must remain compatible with the previous application. Destructive database
recovery requires a separate maintenance window, snapshot selection, operator
review and restoration procedure; blindly restoring a dump can lose later writes.

Cancellation, lost SSH connections or VPS/runner outages can prevent final
recovery steps. Using your normal administrator connection, inspect:

```sh
readlink -f /var/www/perpustakaan-sd-binekas/current
sudo systemctl status perpus-production-php --no-pager
sudo journalctl -u perpus-production-php -n 100 --no-pager
```

Private diagnostics: `incoming/production-error.log`, each release's
`incoming/<release-id>/deployment-state.json`, and `shared/writable/logs`.
Backups live outside the web root. Keep current/predecessor releases and required
snapshots; pruning and off-site export are manual. Setting
`PRODUCTION_CD_ENABLED=false` stops future workflow jobs, not an already running
deployment. After setup, no automation deletes old releases or DB dumps.

Server helper upgrades are a separate administrator action. From the reviewed
tools checkout, install all five helper files as root-owned `0644`:
`release_lib.py`, `qa_deploy.py`, `production_config.py`, `production_db.py`, and
`prod_deploy.py` into `/usr/local/lib/perpus-production/`. Re-running bootstrap
after initialization does not update helpers. Keep its deployment policy in
sync when adding a reviewed migration.

## Verification

```sh
npm run test:cd-tools
npm run test:cd:database
```

The database command uses a fresh, disposable **local** PostgreSQL cluster; set
`CD_PG_BIN_DIR` if its tools are not on PATH. It ignores application `.env` files
and cloud DB variables. CI installs PostgreSQL 16 and runs the rehearsal before
the QA gate. A separate artifact retains its synthetic results.

Local checks cover rejected provenance/approvals, corrupt or incomplete QA proof,
environment/backend mistakes, backup and migration failures, failed restarts,
idempotent retries, stale requests, rollback and read-only probes. Real PostgreSQL
checks cover backup decoding, actual restoration of data/extension-dependent
indexes/RPC ACLs, schema drift detection/repair, read-only session enforcement,
and rollback of DDL plus ledger on an injected failure. Production's actual
Apache/systemd configuration, credentials and first approved deployment still
require the manual/live checks above.

Verification completed locally: **31 release/deployment tests**, **22 existing
orchestration/report tests**, and **182 PHP tests (839 assertions)** passed. The
real PostgreSQL 18 rehearsal passed all seven scenario groups above. All three
workflows passed checksum-verified actionlint 1.7.12. Production FPM syntax passed
local validation with macOS account names/log location substituted; the actual
Ubuntu systemd/Apache/FPM checks remain part of server setup. No production SSH,
database connection, migration, or deployment was performed during implementation.
