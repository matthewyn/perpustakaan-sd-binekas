# Borrowing and returning integration coverage

The JavaScript Playwright suite contains 70 required API integration cases,
expanded from the 19-case authorization baseline. The seven original behavioral
failures are addressed by the [atomic-write fixes](../../docs/LIBRARY_TRANSACTION_FIXES.md). Tests call the real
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
| `races.spec.js` | 5 | Last-copy borrowing, two books competing for one borrowing slot, competing returns of one loan, simultaneous identical-key retries and simultaneous same-key payload conflicts |
| **Total** | **70** | Positive, negative, boundary and edge cases |

Invalid operations must produce a JSON rejection without changing inventory,
borrower counts or transactions. The suite accepts the existing HTTP 200
validation envelopes, including return responses with `processed:0` and errors.
Server errors fail the tests. HTTP mutations are sent once except when replay is
the scenario being tested; read-only `expect.poll` assertions handle state checks.

## Concurrency evidence

Each `@race` case uses two independent PHP processes and authenticated cookie
jars. A loopback proxy waits for both matching RPC requests, then forwards them
to the actual QA database together. It records both attempts starting before
either upstream response completes. The functions perform their own reads under
row locks; waiting for both responses before releasing either would deadlock
correct transaction serialization. No successful results are fabricated.

Each case requires two arrivals, two started/completed upstream calls, peak
in-flight calls of two, HTTP 200 upstream responses, and no timeout or abort.
Application-level conflicts use normal RPC JSON results; the borrowing endpoint
maps key conflicts to HTTP 409. Final persisted state must satisfy the original
stock/count/return invariants. Evidence is attached to the Playwright report.
Five local helper checks cover release/evidence, query scoping, abort, timeout
and configuration validation.

These controlled schedules detect specific defects. They do not establish that
every production interleaving, web-server configuration or load level is safe.
The older same-server contention case remains useful regression coverage but
does not prove overlap on its own.

## Contracts and remaining scope

- `Idempotency-Key` support for borrowing now persists the original response,
  serializes identical concurrent keys and rejects changed payloads. Keys are
  scoped to the operator. Sequential return replay requires unchanged state,
  without requiring identical response bodies.
- Mixed return batches follow the current partial-success contract: the valid
  loan completes and the invalid ID is reported. Both input orders are checked.
  All-or-nothing batch behavior would require an agreed contract change.
- Lost/damaged conditions must be stored and close the active loan. Tests check
  stock bounds but do not impose an unconfirmed stock-disposal policy.
- Frozen trust-score preservation follows the existing **Bekukan Trust Score**
  control. The suite does not assume that this flag blocks manual borrowing.
- Transport interruption injection, class lending, automated lending and
  production-scale load remain uncovered. The optional QA SQL regression
  `supabase/tests/atomic_library_loans.sql` injects a score-update constraint
  failure and requires return insertion, completion, stock and counters to roll
  back together; all SQL test fixtures and DDL are rolled back.

The browser smoke suite stays at two cases per browser: authentication/logout
and the complete borrowing/returning workflow. API permutations belong in this
integration suite; they do not require repeating each case in three browsers.

## Hosted QA validation

`npm run test:qa:hosted` runs 65 API cases and six browser smoke cases against
`https://perpus-qa.sekolahbinekas.sch.id`. The five controlled `@race` cases
remain local CI tests; hosted checks do not claim that race coverage. See
[hosted QA validation](../../docs/HOSTED_QA_VALIDATION.md) for the exact origin
guard, workflow, reports and deployed-revision limitation.

## Current verification after fixes (2026-12-04)

The fixed source passed **all 70 integration cases** in 3.7 minutes with no
failures, errors, retries or skips. All seven original failures now pass, as do
the two new simultaneous-key cases. The existing QA checkout was updated with
the three changed/new PHP files and passed **all six browser smoke cases** in
54 seconds across Chromium, Firefox and WebKit.

All **179 PHP unit tests** (820 assertions) and **11 orchestration checks** passed.
The QA-only SQL regression passed its permission, RLS, replay and ledger cleanup
checks. An injected final score-update failure rolled back the return insertion,
loan completion, stock and counters. Recovery verified all **78 integration
fixture identities**, with no cleanup failures.

The migration was applied to QA; the existing project link and production
database were unchanged. Production still needs the migration before the PHP
release, as described in the [rollout instructions](../../docs/LIBRARY_TRANSACTION_FIXES.md).

```sh
npx playwright show-report playwright-report/fixed-integration
npx playwright show-report playwright-report/fixed-smoke
```

JUnit reports are `build/qa-ci/fixed-integration.xml` and
`build/qa-ci/fixed-smoke.xml`. Integration output and its cleanup summary are
preserved in `build/qa-ci/fixed-integration-results/`.

## Initial QA findings before fixes (2026-12-04)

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
Ubuntu GitHub Actions runner. Apply the new library migration before testing this PHP source; see the
[rollout instructions](../../docs/LIBRARY_TRANSACTION_FIXES.md). No additional
dependencies, GitHub secrets or manual server configuration are required.

To test an isolated copy of the current source without synchronizing the sibling
QA directory, use a free local port:

```sh
CI=true QA_BASE_URL=http://127.0.0.1:8082 node scripts/qa/run-ci-tests.js integration
node scripts/qa/cleanup-ci-fixtures.js test-results
```

The existing Actions integration job discovers all 70 cases automatically.
All checks remain required, with no skips or expected-failure annotations. A
failure blocks the QA gate. CI checks the migration prerequisite before testing. Keep reports private because traces contain synthetic QA
login credentials.
