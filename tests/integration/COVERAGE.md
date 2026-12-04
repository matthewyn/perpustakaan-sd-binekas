# Borrowing and returning integration coverage

The JavaScript Playwright suite contains 68 required API integration cases,
expanded from the 19-case authorization baseline. Tests call the real
CodeIgniter application and QA Supabase backend. Each case owns uniquely named
book, class and borrower records, verifies database postconditions and removes
its records even on failure.

## Case matrix

| File | Cases | Coverage |
| --- | ---: | --- |
| `borrowing.spec.js` | 19 | Borrow/return lifecycle, history/cache refresh, operator attribution, year-end due dates, empty/invalid IDs, unavailable stock, borrower limit, replayed returns, anonymous/student/logout denials and authorized guru access |
| `boundaries.spec.js` | 22 | Last copy, stock reuse after return, limits at 0/1/10 with rejection at 11, independent borrowers, hidden books, inactive borrowers, frozen trust scores, empty/default date, leap and month-end dates, invalid dates, zero/negative/fractional/overflow IDs |
| `returns.spec.js` | 19 | Multi-book batches, legacy scalar/array payloads, `baik`/`rusak`/`hilang`, duplicate selections, mixed valid/invalid IDs in both orders, malformed JSON and nested inputs, invalid conditions, default condition and forged identity/operator fields |
| `idempotency.spec.js` | 5 | Same-key borrow replay, conflicting payload with the same key, intentional borrowing with different keys, return replay and borrowing again after return |
| `races.spec.js` | 3 | Two borrowers reading the last copy, two books competing for one borrowing slot, two returns reading the same active loan |
| **Total** | **68** | Positive, negative, boundary and edge cases |

Invalid operations must produce a JSON rejection without changing inventory,
borrower counts or transactions. The suite accepts the existing HTTP 200
validation envelopes, including return responses with `processed:0` and errors.
Server errors fail the tests. HTTP mutations are sent once except when replay is
the scenario being tested; read-only `expect.poll` assertions handle state checks.

## Concurrency evidence

Each `@race` case uses two independent PHP processes and authenticated cookie
jars. A loopback proxy forwards requests to the actual QA database. It delays
delivery of the selected real read responses until both application requests
have read the competing state, then releases both responses. Database writes and
verification remain real. No successful upstream responses are fabricated.

Each case requires evidence that both reads arrived, both returned HTTP 200 with
the expected row count, and neither timeout nor abort occurred. The stock case
also requires both read results to contain `available=1`. Evidence is attached
to the Playwright report. A barrier timeout fails the harness rather than
counting as race coverage. Five local helper tests check release, query scoping,
abort, timeout and configuration validation.

These controlled schedules detect specific defects. They do not establish that
every production interleaving, web-server configuration or load level is safe.
The older same-server contention case remains useful regression coverage but
does not prove overlap on its own.

## Contracts and remaining scope

- `Idempotency-Key` support for borrowing is a desired retry-safety contract. The
  current controller does not implement it; its failing cases describe missing
  behavior, rather than regressions in an existing feature. Sequential return
  replay requires unchanged state, without requiring identical response bodies.
- Mixed return batches follow the current partial-success contract: the valid
  loan completes and the invalid ID is reported. Both input orders are checked.
  All-or-nothing batch behavior would require an agreed contract change.
- Lost/damaged conditions must be stored and close the active loan. Tests check
  stock bounds but do not impose an unconfirmed stock-disposal policy.
- Frozen trust-score preservation follows the existing **Bekukan Trust Score**
  control. The suite does not assume that this flag blocks manual borrowing.
- Transport failure injection, failure between return insertion and completion,
  class lending, automated lending and production-scale load remain uncovered.

The browser smoke suite stays at two cases per browser: authentication/logout
and the complete borrowing/returning workflow. API permutations belong in this
integration suite; they do not require repeating each case in three browsers.

## Verified QA findings (2026-12-04)

The complete 68-case run against an isolated copy of the checked-out source took
9.5 minutes: **60 passed, 7 assertion failures and 1 infrastructure error**. All
19 original authorization/lifecycle cases passed. No test was skipped.

| Finding | Observed behavior |
| --- | --- |
| Inactive borrower | Supplying the ID of a borrower with `is_active=false` created a loan, reduced stock from 2 to 1 and raised the borrower count from 0 to 1 |
| Frozen trust score | Returning a book changed a frozen score from 123.45 to approximately 3.3333 |
| Malformed nested loan ID | An object in `loanId` caused HTTP 500 instead of a validation rejection; fixture transaction state stayed unchanged |
| Borrower-limit race | Both verified overlapping requests succeeded and persisted two active loans despite `max_borrow=1` |
| Return race | Both verified overlapping requests processed the same loan, leaving two completed return records for one borrowing |
| Missing borrow idempotency: replay | Sending the same `Idempotency-Key` twice persisted two borrowing records |
| Missing borrow idempotency: conflicting payload | The same key used for a different book succeeded and increased the borrower's active-loan count |

The last two failures specify missing retry-safety behavior. The other five
expose application defects. The controlled last-copy case passed; this does not
prove all inventory interleavings safe.

The separate infrastructure error was a Supabase HTTPS connection timeout during
fixture cleanup for the empty-condition test. Its validation assertions passed;
recovery subsequently verified cleanup for all 75 run fixture identities. A
focused rerun of the empty-condition case against the existing local QA app
passed, including teardown. The full-run report retains the original error;
automatic retries were not enabled.

The focused regression run passed all seven selected cases: the empty-condition
integration case and all six existing smoke cases across Chromium, Firefox and
WebKit. All 11 orchestration/barrier helper checks passed as well. No additional
smoke scenarios were needed.

Local reports from this verification are available with:

```sh
npx playwright show-report playwright-report/expanded-integration
npx playwright show-report playwright-report/expanded-regression
```

Full-run JUnit is saved in `build/qa-ci/expanded-integration.xml`; the original
test output and verified recovery summary are preserved in
`build/qa-ci/expanded-integration-results/`. The focused regression JUnit is in
`build/qa-ci/expanded-regression.xml`. These generated artifacts remain ignored.

The CI Playwright time budget is now 15 minutes within the existing 20-minute
integration job, allowing time for this larger suite and QA network latency.
Retries remain disabled and application writes are never automatically retried.

## Running and investigating

With Node.js 22+, PHP, installed project dependencies, a running local QA app and
the existing ignored `.env.qa`:

```sh
npm run test:integration
npm run test:integration -- --grep @race
npm run test:integration -- --grep idempotency
npx playwright show-report
```

The race harness starts and stops its additional PHP processes automatically
using dynamic local ports. It supports macOS and Linux, including the existing
Ubuntu GitHub Actions runner. No new dependencies, database migrations, GitHub
secrets or manual server configuration are required.

To test an isolated copy of the current source without synchronizing the sibling
QA directory, use a free local port:

```sh
CI=true QA_BASE_URL=http://127.0.0.1:8082 node scripts/qa/run-ci-tests.js integration
node scripts/qa/cleanup-ci-fixtures.js test-results
```

The existing Actions integration job discovers all 68 cases automatically.
Failures remain required, with no skips or expected-failure annotations, and
keep the QA gate red. Application behavior and schema are unchanged by this
coverage expansion. Keep reports private because traces contain synthetic QA
login credentials.
