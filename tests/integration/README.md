# Playwright API integration tests

Run from the original repository with Node.js 22+, the local QA application on
port 8081, and the same ignored `.env.qa` used by the browser smoke tests. See
[`../e2e/README.md`](../e2e/README.md) and `.env.qa.example` for configuration.

The exact deployed QA origin is also permitted. Use `npm run test:qa:hosted`
to run the 65 API cases applicable to the deployed app and all six smoke cases.
The five controlled local `@race` cases stay in the original CI workflow.
See [hosted QA validation](../../docs/HOSTED_QA_VALIDATION.md) for commands and Actions setup.

```sh
npm run test:integration
npx playwright show-report
```

The `integration` project discovers only this directory and uses
`APIRequestContext`, without launching a browser. Chromium, Firefox and WebKit
continue to discover only `tests/e2e`. `npm run test:smoke` runs the browser smoke
tests; `npm run test:e2e` runs all projects, including integration.

Apply the [library transaction migration](../../docs/LIBRARY_TRANSACTION_FIXES.md)
before serving the updated endpoints. The CI runner checks that prerequisite.

The suite contains 70 required cases. See
[`COVERAGE.md`](COVERAGE.md) for the case matrix and verified findings. It covers:

- Borrow/return persistence, operator attribution and authenticated history/cache refresh.
- Seven-day and one-day due dates across the year boundary.
- Unavailable stock and borrower limits, with unchanged-state assertions.
- Duplicate returns and protection against restoring stock twice.
- Missing/invalid borrower and book IDs, empty return selections and invalid loan IDs.
- Two independent authenticated sessions submitting requests for the last copy.
- Unauthenticated borrowing/returning, student access to both staff write endpoints,
  requests after logout, and authorized guru borrowing/returning.
- Stock at zero/one, borrowing limits at zero/one/ten, inactive borrowers, hidden
  books, frozen trust scores, leap dates, invalid dates and numeric ID boundaries.
- Multi-book returns, legacy payloads, malformed JSON/nested input, supported and
  invalid conditions, duplicate selections, mixed batches and forged identity fields.
- Borrow retries using `Idempotency-Key`, changed payloads under the same key,
  intentional repeated borrowing with different keys and return replay.
- Verified overlapping last-copy borrowing, borrower-limit contention and returns
  of the same active loan.

Authenticated requests log in through the application's real `/login` form
endpoint and retain session cookies. Anonymous and competing clients receive
independent cookie jars. API requests exercise CodeIgniter and its actual
Supabase backend; these are not mocked tests. Database postconditions use
`expect.poll` for repeatable reads, without replaying mutation requests.

Every test creates unique book, class and student fixtures. Privileged database
setup, reads and cleanup use native Node fetch, outside Playwright's API traces.
The same QA project allowlist, backend identity probe and targeted cleanup as the
smoke suite apply. The API borrower is created through the normal app endpoint to
invalidate directory caches. The identity manifest is attached before setup so
partial writes can be recovered. Teardown attempts cleanup for every allocated
fixture, including failures; cleanup errors fail the test.

To recover after an interrupted process, take the exact run ID from that test's
attached JSON manifest and run:

```sh
node tests/e2e/support/cleanup-fixtures.js e2e-integration-REPLACE-WITH-EXACT-UUID
```

Keep generated reports and traces private: the login request includes the
synthetic QA password. Never put a production service key in `.env.qa`.

## Response contracts and limits

The current API uses HTTP 200 with `success:false` for several validation
failures. Returning an already completed or missing loan can also use
`success:true`, `processed:0`, and a nonempty `errors` list. Tests accept those
existing rejection envelopes and require persisted state to remain unchanged.
Server errors, partial writes, duplicate returns and excess stock fail tests.

Access-control tests require a JSON error envelope (`success:false` and a message)
with HTTP 401 for a missing session or HTTP 403 for a forbidden role, with no
mutation. They are ordinary required tests, not skipped or marked as expected
failures. Any authorization regression should block release.

The `@race` cases automatically start two separate local PHP instances with
isolated caches and sessions. A local proxy gates two matching RPC requests
before forwarding either, then requires both upstream attempts to overlap.
The real database functions perform reads and writes under resource row locks.
Each case asserts overlap evidence and final database state; a missing
participant, timeout or upstream failure fails the harness. No successful
results are fabricated. Native setup and verification bypass the proxy.

The race harness requires PHP on PATH and macOS or Linux (including the existing
Ubuntu Actions runner). It uses dynamic loopback ports and stops its own servers
afterward. Run just these cases with:

```sh
npm run test:integration -- --grep @race
```

The older same-server contention case remains a regression check; it does not
prove overlap by itself. The controlled interleavings exercise specific races,
not every possible production schedule or deployment configuration. Application
URLs must be unprivileged local HTTP origins or exactly
`https://perpus-qa.sekolahbinekas.sch.id`. Login redirects and browser application
traffic cannot leave the selected QA origin.

Mixed return batches currently permit partial success; both input orders are
tested. All-or-nothing batch atomicity would require a different agreed API
contract. Transport interruption injection and class/automated lending remain later
coverage additions. An optional QA SQL test verifies rollback after an injected
score-update failure; see the fix documentation.

Borrow idempotency keys now replay persisted results and reject payload
conflicts. Both sequential and simultaneous retries are covered. All
new checks run normally: no skips, expected failures or retries conceal findings.

## Initial QA findings (2026-12-04)

The first full run produced 12 passes and 3 failures. All three failures returned
HTTP 200 and actually changed the isolated fixture records:

| Failing test | Observed persisted effect |
| --- | --- |
| Anonymous borrow | Created an active loan with `pic_id=null`; availability decreased and borrower count increased |
| Anonymous return | Completed a staff-created loan, added a return and restored stock without an authenticated operator |
| Student borrowing through staff endpoint | Created an active loan with the student as operator |

At the time of this run, `TransactionController::addBorrowing` and
`TransactionController::addReturn` did not enforce the required session/role checks
before writes, and the routes had no authentication filter. Fixture teardown
completed for these failures, including the unauthorized transactions.

## Authorization fix

Both endpoints now call the same authorization guard before reading payloads or
accessing Supabase. A session must contain a positive integer operator ID. Missing
or invalid operator IDs receive HTTP 401. Only `admin` and `guru` roles may write;
students and unrecognized or missing roles receive HTTP 403. Denials return JSON
and exit before any database operation.

The authorization baseline had 19 cases. Regression coverage includes anonymous writes to both
endpoints, student writes to both endpoints, borrowing and returning after logout,
and an authorized guru lifecycle with operator attribution. Admin access remains
covered by the regular lifecycle and other authenticated cases.
