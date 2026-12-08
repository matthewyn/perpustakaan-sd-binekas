# Validate the deployed QA application

Approved application origin: **https://perpus-qa.sekolahbinekas.sch.id**.
It uses the same isolated QA Supabase project as local CI. Hosted validation
checks the running VPS application through its public HTTPS URL, including the
web-server routing and deployed PHP configuration.

## Run from your Mac

Keep the existing ignored `.env.qa` credentials and database settings. From
`project-root`, with Node.js 22+ and the installed Playwright browsers:

```sh
npm run test:qa:hosted
node scripts/qa/cleanup-ci-fixtures.js test-results
npx playwright show-report
```

The hosted command selects the exact approved HTTPS origin even when `.env.qa`
still defaults to the local server. It runs **65 API cases and six smoke cases**
across Chromium, Firefox and WebKit, with zero retries. It checks readiness and
the QA migration prerequisite first. Each mutation fixture verifies that the
application sees its exact newly created QA book before writing through the app.
Teardown removes owned fixtures; the second command retries recovery by exact
manifest identities if the run was interrupted or cleanup failed.

To run only browser smoke with visible browsers:

```sh
QA_BASE_URL=https://perpus-qa.sekolahbinekas.sch.id npm run test:smoke -- --headed
```

To run the API cases against the deployed application:

```sh
QA_BASE_URL=https://perpus-qa.sekolahbinekas.sch.id npm run test:integration -- --grep-invert @race
```

The five `@race` cases use controlled local PHP instances and a proxy to the real
QA backend. They stay in the original CI workflow; the hosted command excludes
them explicitly. A normal integration command without that exclusion still
includes those local harness cases. The hosted run tests 71 cases, while the
original local CI still tests 70 API cases plus six browser smoke cases.

## Run in GitHub Actions

The new workflow is `.github/workflows/qa-hosted.yml`, named **QA hosted validation**.
It is manual and uses your existing GitHub environment **qa**.

1. Review and commit the hosted-test changes, then merge them into the default
   branch. GitHub's manual workflow button requires the workflow to exist there.
2. In **Settings → Environments → qa**, reuse the existing variables:
   `QA_USERNAME`, `QA_SUPABASE_PROJECT_REF`, `QA_SUPABASE_URL`.
3. Reuse the existing secrets: `QA_PASSWORD`, `QA_SUPABASE_SERVICE_ROLE_KEY`.
   No VPS SSH key or production credentials are needed for validation.
4. Confirm the QA site is reachable by GitHub-hosted runners over HTTPS with a
   valid certificate, and uses the QA database and library functions.
5. Deploy the intended app revision to QA. Use the
   [release deployment workflow](QA_RELEASE_CD.md) once configured; use the legacy
   VPS process only before migrating to the release layout. A manual validation
   run by itself does not establish the deployed commit's identity.
6. Open **Actions → QA hosted validation → Run workflow**, select the branch with
   the intended test code, and run it.
7. Require **Validate deployed QA** to pass. It runs the guards/report-helper
   checks, installs browsers, tests the deployed site, recovers fixture records
   and publishes the results.

Manual dispatch is a [GitHub workflow trigger](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#workflow_dispatch).
Both QA workflows use the same [concurrency group](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/control-workflow-concurrency),
so they cannot mutate the shared QA backend at the same time. Avoid running a
separate local mutation suite or changing the QA deployment while either is active.

## Reports

The Actions run summary shows pass/fail counts and the test-code revision. Its
artifact is **`hosted-qa-<run-id>-<attempt>`**, retained for 14 days. Download it
and open **`index.html`** directly; **`junit.xml`** is the machine-readable report.

The hosted artifact is a generated, credential-redacted summary. It deliberately
excludes raw Playwright reports, attachments, fixture identities and traces
because authentication details can be recorded there and this repository is
public. The public summary preserves case names, status, duration and redacted
failure details. It fails validation on missing results, skipped checks or an
unexpected total instead of publishing incomplete coverage as a pass.

Local Playwright HTML reports remain available with `npx playwright show-report`.
Keep those raw reports private. Tracing is disabled when targeting the hosted
origin; screenshot behavior remains `only-on-failure`.

## Guards and release limits

- Only the exact hosted origin above and unprivileged local HTTP application
  origins are permitted. Lookalike hostnames, different ports, paths, URL
  credentials and production origins are rejected.
- Browser navigation, API requests and form submissions stay on the selected QA
  origin. Third-party HTTPS static assets may load. Login API requests reject
  redirects rather than following another application origin.
- The QA database reference/URL checks, backend identity probe, targeted cleanup
  and service-role key handling remain active. Privileged database traffic uses
  native Node fetch outside Playwright traces.
- The original `QA CI` workflow continues to start temporary runner applications
  and provides the controlled race coverage. Its final `QA gate` is unchanged.
- The standalone manual workflow validates the running application and records
  that its deployed revision was not independently verified. It does not deploy.
- The new `QA CI` deployment job uses this same hosted runner with required
  release metadata. It verifies commit, release ID, archive checksum, web PHP
  version, QA environment and backend before and after the suite. Missing or
  changed identity fails validation and triggers conditional application rollback.
  See [release packaging and automatic QA deployment](QA_RELEASE_CD.md).

## Verification completed

The deployed site passed all **71 hosted cases** (65 API and six browser smoke)
in 5.1 minutes, with no failures, retries or skipped cases. Recovery verified
all **73 hosted fixture identities**, with no cleanup failures.

Compatibility checks also passed: five controlled local race cases, the two
Chromium cases through the original local CI runner, and all 19 guard/report/
orchestration helper checks. Both workflow files passed checksum-verified
actionlint validation. The new workflow is authored and linted locally; its first
GitHub execution requires committing/merging the files and manual dispatch.

The local rehearsal reports can be opened with:

```sh
npx playwright show-report playwright-report/hosted-qa
```

The generated redacted HTML summary is `build/qa-hosted/public/index.html`.
Raw JUnit is `build/qa-hosted/junit-raw.xml`; the hosted run's private fixture
manifests and verified cleanup summary are preserved in
`build/qa-hosted/private-results/`. These generated files are ignored by Git.
No application deployment, VPS configuration or production database changes
were performed by this validation work. The subsequently added CD pipeline is
covered by separate local checks; its first live deployment requires the
one-time setup in the release deployment guide.
