# GitHub Actions QA setup

The `QA CI` workflow in `.github/workflows/ci.yml` checks the candidate source with
PHP 8.4, Node.js 22 and Ubuntu 24.04. It runs PHP unit tests, API integration tests,
and a Chromium/Firefox/WebKit smoke matrix. Each QA job starts a fresh application
on its own runner at `http://127.0.0.1:8081`, connected to the existing QA Supabase
project. Your Mac and its running QA server are not used by GitHub Actions.

The runner app gets isolated configuration, cache, sessions and logs. It receives
QA credentials from the GitHub environment; dependency installation runs before
those credentials are injected. The source `.env` and `writable` data are not
copied into the runner app. No production deployment or database reset is part
of this workflow.

## 1. Create the GitHub environment

In the repository on GitHub:

1. Open **Settings → Environments**.
2. Select **New environment**.
3. Enter **`qa`**, then select **Configure environment**.
4. For initial setup, keep deployment branch restrictions unrestricted and leave
   required reviewers disabled so trusted PR tests run automatically. Same-repo
   pull requests use merge refs, which a default-branch-only restriction would block.

Only trusted repository contributors should have permission to push branches in
this repository. Jobs using `qa` execute candidate code with a service-role key
for the QA backend. Fork and Dependabot PRs are explicitly excluded from those
jobs by the workflow; they only receive the unit job.

Environment availability depends on repository visibility and GitHub plan. Public
repositories support environments on current plans; private repositories require
an eligible paid plan. If the Environments setting is missing, resolve that before
running the QA jobs. [GitHub environment documentation](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments).

## 2. Add environment variables

Inside **Settings → Environments → qa**, add these under **Environment variables**:

| Name | Value |
| --- | --- |
| `QA_USERNAME` | `qaadmin`, or your synthetic QA administrator's actual login username |
| `QA_SUPABASE_PROJECT_REF` | The new **QA** project's reference, matching local `.env.qa` |
| `QA_SUPABASE_URL` | `https://<QA project reference>.supabase.co` |

The workflow supplies `QA_ENVIRONMENT=qa` and `QA_BASE_URL=http://127.0.0.1:8081`.
You do not need to create either in GitHub. The runner sets CodeIgniter's runtime
mode to `production` and the deployment label to `qa`, matching the local QA setup.

## 3. Add environment secrets

Under the same environment, add these under **Environment secrets**:

| Name | Value |
| --- | --- |
| `QA_PASSWORD` | The actual password for the synthetic QA administrator seeded in the QA database |
| `QA_SUPABASE_SERVICE_ROLE_KEY` | The QA project's legacy JWT `service_role` key, as used in local `.env.qa` |

Take these values from the working QA configuration. The project reference, URL
and key must all belong to that QA project. Do not paste a production key, a
database password, or a personal access token into these fields. No production
GitHub environment or secrets are required for this test pipeline.

The database schema, triggers, policies and QA administrator must already exist.
The baseline restore and seed steps provide the initial data. Also apply
`supabase/migrations/20261204000100_atomic_library_loans.sql` to QA before running
the updated endpoints; see [the migration steps](LIBRARY_TRANSACTION_FIXES.md).
The runner checks that prerequisite and does not apply migrations automatically. The
workflow creates and removes only its own run-specific fixtures.

## 4. Enable the Actions used by the workflow

Open **Settings → Actions → General** and confirm Actions are enabled. If the
repository restricts allowed Actions, allow:

- `actions/checkout`
- `actions/setup-node`
- `actions/upload-artifact`
- `actions/download-artifact`
- `shivammathur/setup-php`

The workflow pins these to full commit hashes. It only requests `contents: read`;
do not grant repository write access to make the test jobs work.

## 5. Push the setup branch and inspect the first run

Your current setup branch is `qa-setup`, and the detected default branch is
`master`. Commit the workflow and its supporting files after reviewing the diff:

```sh
git add .github scripts/qa tests/qa docs/QAOPS_CI.md package.json playwright.config.js tests/e2e/README.md
git commit -m "Add GitHub Actions QA pipeline"
git push -u origin qa-setup
```

The `.env` and `.env.qa` files stay ignored. Do not add either to Git.

Open **Actions → QA CI**. The bootstrap push to `qa-setup` starts a run even before
this workflow has reached `master`. Verify these stages:

1. **PHP unit tests**: orchestration helper checks and PHPUnit.
2. **API integration**: all 70 API cases, including controlled overlapping PHP
   requests, followed by recovery cleanup. See the
   [coverage and findings](../tests/integration/COVERAGE.md); any failure
   keeps this stage and the final QA gate red.
3. **Smoke (chromium)**, **Smoke (firefox)**, **Smoke (webkit)**: two smoke cases
   per browser, with independent runner apps and fixtures.
4. **QA gate**: succeeds only if every required stage succeeded.

Open the run's **Artifacts** section for PHP reports, Playwright HTML/JUnit
reports, failure screenshots/traces, fixture manifests and sanitized server logs.
Retention is 14 days. Treat QA artifacts as private: API/browser traces can
contain the synthetic login password, although privileged Supabase calls are
made outside Playwright tracing and text logs redact configured secrets.

If a job fails before tests begin, inspect its configuration/startup step and
`build/qa-ci/<scope>/server.log` in the artifact. An occupied port, missing setting,
invalid QA project reference or unsuccessful readiness check fails explicitly.

## 6. Require the final check before merging

After at least one run has reported **QA gate**:

1. Open **Settings → Branches → Add classic branch protection rule** (or edit
   the existing rule for `master`).
2. Set the branch name pattern to **`master`**.
3. Enable **Require status checks to pass before merging**.
4. Search for and select **QA gate** from the `QA CI` workflow.
5. Save the rule. If you also require PRs, enable **Require a pull request before
   merging** according to your repository's policy.

The final check fails for a failed, cancelled, missing, or skipped required job.
Matrix `fail-fast` is disabled, so a browser failure does not hide other browser
results. [GitHub branch protection documentation](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/managing-a-branch-protection-rule).

Fork and Dependabot PRs intentionally cannot pass this gate while shared QA
credentials are required. Review their changes and test them through a trusted
maintainer branch, or implement the planned disposable backend before accepting
those PRs directly. Do not use `pull_request_target` to execute untrusted PR code
with these secrets, and do not mark skipped QA coverage as successful.

## 7. Merge and use the normal triggers

Once the setup PR is green, merge it into `master`. Future same-repository PRs
targeting `master`/`main` and pushes to those branches run the workflow. The
bootstrap `qa-setup` push trigger can be removed when that branch is retired.

For a manual run, open **Actions → QA CI → Run workflow**, select a trusted branch
and run it. This button becomes available after the workflow exists on the
default branch. [Manual workflow documentation](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/manually-run-a-workflow).

Entire trusted QA workflow runs share one concurrency group and active runs are
not automatically cancelled. GitHub may replace an older pending run with the
newest pending run. The browser jobs within a run can execute in parallel because
their app state and database fixture identities are separate. [GitHub concurrency
documentation](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/control-workflow-concurrency).

## Recovery and local rehearsal

Normal fixture teardown runs after passing and failing tests. Each QA job then
runs an `always()` recovery step that validates exact fixture IDs from that job's
manifests and retries targeted cleanup. Cleanup failure fails the job. A forced
runner shutdown can prevent any final step; recover using the retained manifest
and `node tests/e2e/support/cleanup-fixtures.js <exact-run-id>`.

You can rehearse the runner with local `.env.qa` on a free port, independently of
your existing QA server on 8081:

```sh
npm run test:ci-tools
CI=true QA_BASE_URL=http://127.0.0.1:8082 node scripts/qa/run-ci-tests.js integration
node scripts/qa/cleanup-ci-fixtures.js test-results
CI=true QA_BASE_URL=http://127.0.0.1:8082 node scripts/qa/run-ci-tests.js chromium
node scripts/qa/cleanup-ci-fixtures.js test-results
```

Repeat the browser command with `firefox` and `webkit` as needed. On Linux CI the
workflow installs each browser and its OS libraries using the supported
`playwright install --with-deps` command. [Playwright CI guidance](https://playwright.dev/docs/ci-intro).

The ordinary tests use the PHP development server matching local QA. The five
`@race` cases automatically start two independent PHP instances and gate matching
RPC calls before forwarding them together. They require evidence of overlapping
upstream attempts and verify persisted postconditions; SQL row locks serialize
conflicting operations inside the database.
This covers specific interleavings rather than proving every production race
safe. No additional GitHub secrets or manual server setup are needed.
Playwright has a 15-minute CI time budget within the 20-minute QA job to leave
room for the expanded suite, recovery cleanup and artifact upload.

The manually deployed VPS QA app can now be checked with the separate
**QA hosted validation** workflow. See [hosted QA validation](HOSTED_QA_VALIDATION.md)
for its exact HTTPS origin, manual trigger, reused secrets and reports. This
workflow shares the CI backend lock and does not deploy code.

After the gate, default-branch push/manual runs now build a versioned release
with locked production dependencies and a checksum manifest. With repository
variable `QA_CD_ENABLED=true`, the same workflow deploys that artifact to the
QA VPS and requires the deployed revision proof plus all 71 hosted cases to pass.
See [release packaging and QA CD setup](QA_RELEASE_CD.md) for the one-time server
layout, dedicated SSH key, pinned host key, GitHub secrets and enablement steps.
Deployment stays disabled until that flag is set. Release/deployment artifacts
are retained for 30 days; existing test-stage artifacts remain at 14 days.

Production promotion with approval, controlled migrations, private backups and
read-only checks is implemented separately in [Production CD](PRODUCTION_CD.md).
Complete its server/GitHub setup before enabling production delivery. A disposable
backend for untrusted PRs remains a separate stage of the broader QAOps plan.
