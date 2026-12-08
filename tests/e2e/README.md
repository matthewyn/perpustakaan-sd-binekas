# QA browser smoke tests

Use Node.js 22 or later. Run these commands from the original repository, with the
separate QA application already running at `http://127.0.0.1:8081`.

The deployed QA app at `https://perpus-qa.sekolahbinekas.sch.id` is also allowlisted.
Run `npm run test:qa:hosted` for 65 hosted API cases and six smoke cases, or follow
the [hosted QA workflow instructions](../../docs/HOSTED_QA_VALIDATION.md).

For a new checkout, copy `.env.qa.example` to `.env.qa` and fill in the QA configuration. This file is
ignored by Git and loaded by `playwright.config.js`. Values already exported in
the terminal take precedence. The PHP application's `.env` is not loaded.

```sh
cp .env.qa.example .env.qa
```

Required settings:

| Variable | Value |
| --- | --- |
| `QA_ENVIRONMENT` | `qa`; required before fixture writes |
| `QA_BASE_URL` | Local QA app or exactly `https://perpus-qa.sekolahbinekas.sch.id` |
| `QA_USERNAME`, `QA_PASSWORD` | Synthetic QA administrator credentials |
| `QA_SUPABASE_PROJECT_REF` | Explicit allowlisted QA project reference |
| `QA_SUPABASE_URL` | Matching `https://<QA project reference>.supabase.co` |
| `QA_SUPABASE_SERVICE_ROLE_KEY` | Server-side QA service-role key |

Login-only tests also require `QA_ENVIRONMENT=qa`, administrator credentials and
an approved QA app URL.
You can supply or override the credentials through the terminal instead:

```sh
export QA_USERNAME=qaadmin
read -s 'QA_PASSWORD?QA password: '
export QA_PASSWORD
npm run test:smoke
```

The password prompt above uses zsh, the project's current local shell.

The login smoke test runs in Chromium, Firefox, and WebKit. It verifies login,
session persistence after reload, logout, and the anonymous homepage. It accepts
CodeIgniter URLs both with and without `index.php`, on the configured QA origin.

The borrow/return smoke test creates its own book, class, and student per browser,
test run, and retry. It confirms the app sees that unique book in the configured
backend before writing through the app. The student is created through the normal
application API so cached directories are invalidated. Synthetic fixture records
use `is_test_data=false` to remain visible through the normal borrowing workflow.

Borrowing and returning use the real autocomplete, form and checklist. Assertions
cover success messages, history after reload, the active/completed loan states,
the seven-day due date, availability (2 -> 1 -> 2), borrower count (0 -> 1 -> 0),
and return condition and operator attribution. Node-side database calls verify
persisted state; the privileged key is not sent through browser or Playwright API
requests. No routes, application code, schema or shared seed data are changed.

Cleanup runs in fixture teardown after successes, failures, or partial setup. It
deletes only exact run-owned transactions, student, user, book, and class records,
then verifies removal. A cleanup error fails the test. Each test attaches a
non-secret `fixture.json` manifest. If the process is killed before teardown, use
the exact `runId` in that manifest to recover:

```sh
node tests/e2e/support/cleanup-fixtures.js e2e-chromium-REPLACE-WITH-EXACT-UUID
```

The recovery command validates the full run ID and QA configuration and can be
repeated. It cannot reset the database or sweep records from other runs.

To run one browser or inspect the generated report:

```sh
npm run test:smoke -- --project=chromium
npm run test:smoke -- --headed
npm run test:e2e -- tests/e2e/borrow-return.spec.js
npx playwright show-report
```

API integration coverage runs once in a separate project with
`npm run test:integration`. See [`../integration/README.md`](../integration/README.md)
for scenarios, response contracts, and concurrency limits.

For GitHub environment configuration, workflow triggers, artifacts and required
checks, follow [`../../docs/QAOPS_CI.md`](../../docs/QAOPS_CI.md).

Reports, screenshots, and traces are generated in the ignored `playwright-report/`
and `test-results/` directories. Failure traces can contain submitted credentials;
keep these artifacts private.

On some macOS systems Firefox exits before the test starts with
`Could not find profile folder`. This is a browser launch failure, not a failed
login assertion. See the upstream investigation:
https://github.com/microsoft/playwright/issues/42768.
