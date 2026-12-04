# Playwright API integration tests

Run from the original repository with Node.js 22+, the local QA application on
port 8081, and the same ignored `.env.qa` used by the browser smoke tests. See
[`../e2e/README.md`](../e2e/README.md) and `.env.qa.example` for configuration.

```sh
npm run test:integration
npx playwright show-report
```

The `integration` project discovers only this directory and uses
`APIRequestContext`, without launching a browser. Chromium, Firefox and WebKit
continue to discover only `tests/e2e`. `npm run test:smoke` runs the browser smoke
tests; `npm run test:e2e` runs all projects, including integration.

The suite covers:

- Borrow/return persistence, operator attribution and authenticated history/cache refresh.
- Seven-day and one-day due dates across the year boundary.
- Unavailable stock and borrower limits, with unchanged-state assertions.
- Duplicate returns and protection against restoring stock twice.
- Missing/invalid borrower and book IDs, empty return selections and invalid loan IDs.
- Two independent authenticated sessions submitting requests for the last copy.
- Unauthenticated borrowing/returning, student access to both staff write endpoints,
  requests after logout, and authorized guru borrowing/returning.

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

The contention test sends requests concurrently from separate sessions, avoiding
the PHP session lock. `php spark serve` normally handles requests serially, so a
pass there does not prove database race safety. Run against a QA runtime capable
of parallel PHP requests before using it as evidence of production concurrency
safety. Tests currently require a local QA hostname; hosted execution can be
added with an explicit application allowlist when implementing CI deployment.

Transport failure injection, mixed-batch return atomicity and class/automated
lending coverage remain later additions to the QAOps plan.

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

The suite now has 19 cases. Regression coverage includes anonymous writes to both
endpoints, student writes to both endpoints, borrowing and returning after logout,
and an authorized guru lifecycle with operator attribution. Admin access remains
covered by the regular lifecycle and other authenticated cases.
