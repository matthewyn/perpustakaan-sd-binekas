# Development, QA, and production testing plan

Status update (2026-12-11): CI, release packaging and automatic hosted QA deployment
are implemented; the user reports completing the QA release setup through step 9
with all checks passing. Production promotion, approval checks, private database
snapshots, controlled migrations, read-only checks and rollback are now implemented
and locally verified. Production VPS/GitHub setup and its first
approved deployment remain manual follow-up. See [the production runbook](docs/PRODUCTION_CD.md).

The original assessment and proposed phases below are retained as planning
history; statements about missing tooling describe the initial repository state.

## 1. Repository findings

- The application uses CodeIgniter 4 and PHP, with PHPUnit 10 declared in `composer.json` and existing unit tests under `tests/unit`.
- Borrowing and authentication controllers actually call Supabase REST using `SUPABASE_URL` and `SUPABASE_SERVICE_ROLE_KEY` (with an API-key fallback). Although the README describes MySQL/MariaDB and `app/Config/Database.php` defines MySQL and SQLite connections, these connections do not represent the complete borrowing persistence path.
- Library borrowing uses `POST /peminjaman-perpustakaan/add`; returns use `POST /peminjaman-perpustakaan/return-multiple`. Class lending and automated transactions have separate routes and need coverage too.
- Borrowing checks availability and borrower limits, creates an active transaction, and calculates a one-day or seven-day due date. Returning involves multiple persistence operations, making partial failures an important test case.
- `tests/unit/LibraryLoanDataTest.php` uses a fake reader and cache. These tests are useful but do not establish that actual HTTP, authentication, database operations, and browser behavior work together.
- No Playwright setup, GitHub Actions workflows, or versioned database migration files were found in the inspected repository. The existing Dockerfile starts `php spark serve`; production runtime parity and required extensions must be reviewed before using it as a deployment artifact.

## 2. Environment architecture

Maintain three persistent environments, with temporary CI instances used as disposable test infrastructure rather than a fourth release environment.

| Environment | Purpose | Data and services | Deployment policy |
| --- | --- | --- | --- |
| Dev | Local development and early verification | Separate local Supabase stack or dedicated dev project; synthetic fixtures | Developer-controlled; feature branches |
| QA | Release validation and exploratory testing | Dedicated Supabase project, storage, application instance, secrets, cache, and sessions | Deploy a specific candidate commit after CI succeeds |
| Prod | Live library operations | Separate production services and credentials; real data | Promote only the exact QA-approved artifact |

Use the same PHP runtime, extensions, database schema, and application artifact in QA and production. Keep hostnames, credentials, logging, and external-service configuration environment-specific. Configure HTTPS and production-equivalent cookie/session behavior in QA.

Use a deployment variable such as `APP_ENV=qa` to identify the target. Do not assume `qa` is a built-in CodeIgniter runtime mode: use the supported production mode for deployed QA/prod and testing mode for PHPUnit. CodeIgniter's testing connection switch does not isolate Supabase calls; explicitly configure the Supabase endpoint in every test process.

Provide a committed placeholder-only configuration template. Supply real credentials through local ignored configuration and GitHub environment secrets. Keep service-role credentials on the server and out of browser tests, screenshots, traces, and reports.

## 3. Schema and fixture foundation

1. Inventory the actual Supabase schema and dependencies: tables, views such as `books_view` and `users_view`, functions, triggers, constraints, policies, storage, and any remaining direct SQL usage.
2. Establish versioned migrations from a reviewed schema-only baseline. Determine which triggers/functions maintain inventory, borrower counts, and return effects before defining assertions.
3. Prove that a clean local Supabase instance can be initialized entirely from migrations and synthetic fixtures. Do not copy live borrower data into QA.
4. Seed representative roles, borrowers, classes, available and unavailable books, one-day books, active loans, overdue loans, and completed returns. Fix dates/timezones explicitly for date-sensitive tests.
5. Namespace records by run, browser, worker, and retry. Use separate borrowers and books for each parallel test so stock and loan limits cannot interfere.
6. Account for existing `is_test_data=false` queries: fixtures must remain visible through real application paths. In isolated test databases, use visible records with a separate run identifier or fixture registry rather than assuming `is_test_data=true` will work.
7. Implement guarded setup/cleanup commands that validate an allowlisted non-production endpoint and environment before writing. Clean only records owned by that run, in dependency order. Add recovery cleanup for interrupted runs.

Reset whole databases only in disposable CI instances. Preserve shared QA exploratory data; serialize QA deployments and use run-scoped fixture cleanup.

Acceptance: a fresh runner can create the complete backend and fixtures reproducibly, and reset commands refuse production targets.

## 4. Automated test strategy

Use **Playwright Test with TypeScript** as the automation framework for integration, smoke, end-to-end, and cross-browser testing. Retain PHPUnit only for existing PHP unit coverage. GitHub Actions will orchestrate both, with Playwright providing the requested workflow automation.

### Unit tests

Retain existing PHPUnit validation and cache tests. Run them on every pull request. Review the existing PHPUnit configuration against the installed version and establish a documented baseline before making it a required check.

### Integration tests

Use Playwright Test's HTTP request context for integration tests against the running CodeIgniter application and a real isolated Supabase/PostgREST backend. Authenticate through the application's normal login flow, preserve session cookies, and submit form payloads and CSRF tokens as required by the application. Exercise actual controller-to-backend behavior; a MySQL-only or SQLite-only CI service is insufficient. Verify persisted effects through application read endpoints and, where necessary, a server-side test fixture helper with credentials restricted to the isolated backend.

Run HTTP integration tests once in a dedicated `integration` project, separate from the three browser projects. Tag them `@integration` and exclude them from browser project matching to avoid tripling backend tests unnecessarily. Keep mocked transport-failure tests clearly identified; simulate server-to-Supabase failures through a controlled backend/proxy, since browser request interception does not intercept PHP's outbound requests.

| Scenario | Required assertions |
| --- | --- |
| Borrow an available book | Successful response; one active loan with correct borrower, book, responsible user, and due date; availability and borrower counts reflect the loan |
| Return that book | Correct completed borrowing and return record; availability restored once; active borrower count corrected; history remains consistent |
| Borrow unavailable book or exceed limit | Clear failure; no transaction or inventory mutation |
| Missing/invalid borrower, book, or loan | Validation failure; no partial data changes |
| One-day and ordinary loan | Correct one-day/seven-day due dates across date boundaries |
| Return twice or replay submission | No duplicate stock restoration or duplicate logical return |
| Multi-book return | Every selected eligible loan is processed; mixed valid/invalid selection follows a documented all-or-nothing or partial-result contract |
| Two borrowers compete for last copy | At most one succeeds; stock never becomes negative |
| Persistence/transport failure during return | No falsely reported success; partial state is detectable and recoverable; retry behavior is defined |
| Unauthorized or wrong-role request | Access denied without data mutation or unrestricted history exposure |
| Cache refresh after mutation | Catalog, active loans, and history show persisted changes after reload |
| Class and automated lending | Borrow/return effects follow their documented rules and preserve inventory consistency |

Treat failures exposing race conditions or non-atomic writes as product defects to fix before release; do not weaken assertions to match unsafe behavior. Confirm overdue/damaged-book rules with the project owner before asserting their exact effects.

### Browser smoke tests

Use Playwright for a small critical-path suite tagged `@smoke`:

1. Load the application and log in through the normal UI with a synthetic authorized account.
2. Find a seeded available book and borrower.
3. Submit borrowing through the UI; assert success and the active loan.
4. Reload and verify the persisted loan and updated availability.
5. Return the same book through the UI.
6. Reload and verify completion, history, and restored availability.
7. Log out and verify protected-page behavior.

Use stable accessible labels or intentional test IDs, condition-based waiting, and independent fixture setup. Run a single borrow/return lifecycle within one test where ordering is necessary; do not depend on another test having run first.

### Cross-browser regression

Define Chromium, Firefox, and WebKit projects in `playwright.config.ts`, sharing scenarios and base-URL configuration. Run the critical lifecycle on all three, then expand to search, forms, validation messages, modals, pagination, class lending, and automated lending. Playwright supports separate browser projects and CI browser installation. [Projects](https://playwright.dev/docs/test-projects), [CI guidance](https://playwright.dev/docs/ci).

WebKit coverage validates the engine; it does not establish complete compatibility with every Safari/macOS/iOS combination. Add actual device/platform checks later if those become explicit support requirements.

## 5. GitHub Actions orchestration

Proposed flow:

```text
Pull request
  -> PHPUnit unit tests + Playwright real-backend integration tests
  -> Chromium smoke on disposable app/backend
  -> required checks permit merge

Selected release commit
  -> build immutable artifact
  -> deploy QA + migrations + readiness checks
  -> QA smoke
  -> Chromium / Firefox / WebKit regression matrix
  -> aggregate results and approve candidate
  -> production approval
  -> promote same artifact + compatible migrations
  -> read-only production smoke
```

| Workflow | Trigger | Jobs and gates |
| --- | --- | --- |
| `ci.yml` | Pull requests and main-branch pushes | Locked dependency installation, unit/integration checks, disposable application/backend, Chromium smoke; failures block merge |
| `qa-validation.yml` | Trusted candidate promotion or manual dispatch | Deploy specified artifact to QA, apply migrations, wait for readiness, seed run fixtures, smoke, browser matrix, aggregate results, cleanup |
| `nightly-regression.yml` | Scheduled and manual | Full three-browser suite, concurrency and failure-recovery coverage; report failures against the tested revision |
| `release.yml` | Approved release request | Verify QA evidence matches artifact digest/commit, obtain production approval, deploy, run read-only smoke, record outcome |

Implementation details to include:

- Create GitHub environments `dev`, `qa`, and `prod` with scoped variables/secrets and deployment branch restrictions. Configure production required reviewers if available for the repository's plan and visibility. GitHub supports environment secrets and protection rules, with availability depending on the plan. [Environment configuration](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments).
- Install Composer dependencies from `composer.lock`; add locked Node/Playwright dependencies and install browsers with their OS dependencies. Pin runtime/tool versions and third-party Actions to reviewed revisions.
- Run untrusted pull requests with disposable local services and synthetic credentials; never expose QA or production secrets to fork code.
- Start app/backend services and poll readiness with bounded timeouts before tests. Verify the deployed commit before accepting QA results.
- Use a browser matrix with `fail-fast: false` to collect all compatibility failures. A final required aggregation job must fail if any required job fails, is cancelled, or is unexpectedly skipped.
- Serialize the entire shared-QA deploy-and-test lifecycle, including nightly runs, so a new deployment cannot replace the application mid-test. Prefer finishing active QA runs over cancelling them during mutation/cleanup.
- Use separate run/browser data even when deployments are serialized. Start with one worker per browser, then increase concurrency only after isolation is proven.
- Always upload JUnit results, Playwright HTML reports, failure screenshots/traces, and sanitized server logs. Always attempt fixture cleanup, including after failures. Define bounded retention, initially 14 days.
- Allow at most one diagnostic retry. Report flaky tests distinctly; a critical smoke test that fails initially must not silently qualify a release merely because its retry passes.

## 6. Production release and recovery

Promote the same artifact digest that passed QA, injecting production configuration at deployment time. Use backward-compatible migrations where possible and review schema changes separately from application rollback.

Production smoke should check readiness, catalog access, and safe authentication/navigation. Perform mutating borrow/return smoke in QA. If production synthetic transactions are later required, first define dedicated records, cleanup, and operational ownership.

Block promotion on missing evidence, integration failures, or failures in any required browser. After a failed production smoke, stop further rollout, retain diagnostics, and restore the previous application artifact where schema compatibility permits. For incompatible migrations, use a documented forward-fix or backup restoration procedure; do not assume application rollback reverses data changes.

## 7. Delivery sequence and acceptance

| Phase | Deliverables | Completion criterion |
| --- | --- | --- |
| 1. Inventory | Actual persistence map, schema baseline, role and borrowing contracts, runtime requirements | Team confirms deployment targets and authoritative business rules |
| 2. Isolation | Dev/QA/prod configuration design, separate backend projects, migrations, deterministic fixtures, reset guards | Clean dev/CI setup works without production credentials; QA is independent |
| 3. Integration | Playwright HTTP borrowing/return tests and failure/concurrency coverage | Persisted state invariants pass on a clean backend |
| 4. Browser automation | Playwright setup, smoke lifecycle, three browser projects | Core lifecycle passes independently in Chromium, Firefox, and WebKit |
| 5. QAOps | PR gates, QA workflow, scheduled regression, reports, cleanup, release evidence | Deliberately failing a test blocks promotion and produces useful diagnostics |
| 6. Release rehearsal | Approval gate, immutable promotion, read-only prod smoke, recovery runbook | Staged failure/rollback exercise demonstrates safe release handling |

Suggested ownership: application developers own contracts and defect fixes; QA owns scenario coverage and flaky-test triage; the deployment owner owns secrets, infrastructure, promotion, and recovery. Assign named owners during implementation.

Initial operational targets, to validate against actual runner performance: PR smoke within five minutes after service readiness; full browser validation within fifteen minutes. Track first-attempt pass rate, flaky-test rate, duration, escaped borrowing defects, and fixture-cleanup failures. Review failures daily and coverage gaps after each release.

## 8. Proposed future repository additions

- `.env.example`: safe configuration template.
- Versioned Supabase migrations and synthetic seed data.
- Local/CI service orchestration and guarded fixture commands.
- `tests/integration/`: Playwright TypeScript HTTP tests against the real application/backend.
- `tests/e2e/`: smoke and regression scenarios with fixtures.
- Shared Playwright fixtures/helpers for authentication, run-scoped data, and cleanup; explicit project matching separates integration and browser tests.
- `package.json`, lockfile, and `playwright.config.ts`.
- The four `.github/workflows/` files described above.
- Environment setup, test execution, failure triage, and release/recovery documentation.

Before implementation, resolve the hosting provider and deployment mechanism, current authoritative Supabase schema, remaining MySQL dependencies, GitHub plan capabilities, supported role permissions, and exact partial-return/overdue/damaged-book semantics. These decisions do not prevent adopting the proposed testing architecture.
