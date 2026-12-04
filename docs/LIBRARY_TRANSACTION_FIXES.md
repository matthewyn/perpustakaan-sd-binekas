# Atomic library borrowing and returning

This change fixes the seven behavioral failures from the expanded QA run:
inactive borrowers, frozen trust scores, malformed nested loan IDs, borrower-limit
and duplicate-return races, and both missing borrow-idempotency behaviors.

## Database prerequisite and rollout

Apply `supabase/migrations/20261204000100_atomic_library_loans.sql` after the schema
baseline and **before** serving the updated PHP endpoints in each environment.
The migration adds two service-role-only functions, a borrow-request ledger and
an optional return-to-borrow reference with a unique index. Existing history is
preserved; old return rows keep a null reference. It does not reset stock or
repair historical duplicates. The migration runs inside one transaction and can
be reapplied. It does not change the existing project link.

For manual setup in Supabase:

1. Open the intended project's dashboard. Start with **QA**, matching
   `QA_SUPABASE_PROJECT_REF` in the ignored `.env.qa`.
2. Open **SQL Editor → New query**.
3. Paste the entire migration file and run it once.
4. Verify the functions and access rules using the query below. Both functions
   should list `security_definer=false`, `service_role=true`, `anon=false` and
   `authenticated=false`.
5. Start the updated application against that same project, then run the tests.
   When using the sibling QA directory, synchronize the PHP source as usual.

```sql
select p.proname, p.prosecdef as security_definer,
       has_function_privilege('service_role', p.oid, 'EXECUTE') as service_role,
       has_function_privilege('anon', p.oid, 'EXECUTE') as anon,
       has_function_privilege('authenticated', p.oid, 'EXECUTE') as authenticated
from pg_proc p join pg_namespace n on n.oid = p.pronamespace
where n.nspname = 'public' and p.proname in ('library_borrow', 'library_return');
```

The local QA-only helper below uses the installed Supabase CLI's authenticated
session and explicit `--remote=<QA ref>` targeting. It refuses a QA reference that
matches the source `.env` project. It never relinks or deploys production:

```sh
node scripts/qa/apply-library-migration.js
```

Production rollout is a separate deployment action: apply the same reviewed
migration to production before releasing the PHP change. Existing application
code is compatible with the additive schema. Old code still has the original
write races, so deployment overlap with old writers is not covered by the new
RPC guarantees. The automated/class lending paths also retain their existing
implementation; migrating those writers is separate work.

## Resulting behavior

`POST /peminjaman-perpustakaan/add` validates positive integer IDs and real calendar
dates, then calls `library_borrow`. The function locks the borrower followed by
the book, rechecks active status, current stock and the active borrowing count,
and creates the borrowing within one database transaction. It checks the current
operator's active staff role as well as the endpoint's session guard.

Clients can send an optional `Idempotency-Key` header containing 1–200 printable
ASCII characters without spaces. Successful keyed borrows persist the normalized
borrower/book/explicit-date payload and original JSON response. A transaction
advisory lock serializes the same operator/key before its first use. An identical
retry returns the original response, including `loan_id`. A changed payload gets
HTTP 409 and no write. Different keys permit intentional repeated borrows; omitted
keys retain ordinary borrowing behavior. Omitted dates stay null in the stored
payload so a retry after midnight can replay the original result. Keys remain
reserved while the associated loan history exists; deleting that transaction
cascades its ledger entry.

`POST /peminjaman-perpustakaan/return-multiple` validates the complete selection
structure and book conditions before processing. Nested IDs are JSON validation
errors rather than PHP type errors. Invalid scalar IDs remain per-item errors so
mixed valid/invalid batches preserve the existing partial-success contract.
Duplicate selections with the same condition are processed once; conflicting
conditions for the same loan reject the batch before writes.

Each valid loan calls `library_return`: lock borrower, book, then loan; recheck
active status; insert a linked return; complete the borrowing; and update the
unfrozen trust score in one transaction. A repeated or competing return processes
zero additional loans and cannot insert another linked return. Inactive borrowers
can still return existing loans. The existing trust-score formula and UTC date
comparisons are preserved. Stock handling for `rusak` and `hilang` is unchanged.

RPC transport failures return HTTP 503 with an ambiguous-result message. They
never fall back to the old non-atomic writes and are never automatically retried.
History, directory and book caches are invalidated even if a response is lost
after commit. A batch remains a sequence of independent per-loan transactions;
earlier successful items remain committed if a later item fails.

These operations use [PostgREST request transactions](https://docs.postgrest.org/en/stable/references/transactions.html)
and [PostgreSQL row/advisory locks](https://www.postgresql.org/docs/current/explicit-locking.html).
Function execution is restricted following [Supabase's function permission guidance](https://supabase.com/docs/guides/database/functions).

## Regression checks

The original 68 cases remain required. Two new concurrent-key cases check
identical retries and conflicting payloads, bringing integration coverage to 70.
The two-process harness gates matching RPC requests before forwarding either,
then requires both upstream attempts to start before either response finishes.
Real SQL functions now handle the reads under their own locks; delaying their
responses until both finish would deadlock correct serialization. Timeouts,
missing participants and upstream errors fail the harness. No database results
are mocked and assertions on persisted loan/return counts remain required.

```sh
CI_ENVIRONMENT=testing XDEBUG_MODE=coverage php vendor/bin/phpunit
npm run test:ci-tools
CI=true QA_BASE_URL=http://127.0.0.1:8082 node scripts/qa/run-ci-tests.js integration
node scripts/qa/cleanup-ci-fixtures.js test-results
```

The browser smoke suite still checks authentication and a complete borrowing and
returning workflow on Chromium, Firefox and WebKit.

The optional database regression can run with the same QA-only helper, while
other QA tests are idle:

```sh
node scripts/qa/apply-library-migration.js --check
```

It checks function permissions, invoker security, ledger RLS, same-key replay
after return, and cascading ledger cleanup. It also injects a constraint failure
at the final trust-score update and requires every preceding return write to
roll back. Its fixtures and temporary constraint are enclosed in a transaction
that ends with `ROLLBACK`, including when an assertion aborts the transaction.

## Verification completed

The migration was applied to the existing QA project, and the three changed/new
PHP files were synchronized to the sibling QA checkout after confirming no
independent edits would be overwritten. QA configuration and the production
project link were preserved; production was not migrated or deployed.

- 70 integration cases passed, including all seven previously failing cases and
  both new concurrent-key cases; no retries or skipped checks.
- Six smoke cases passed on the updated QA application across Chromium, Firefox
  and WebKit.
- 179 PHP unit tests (820 assertions) and 11 orchestration checks passed.
- The rollback-only SQL regression passed, including function permissions, ledger
  RLS, replay after return, cascading ledger cleanup and injected-failure rollback.
- Recovery verified cleanup for all 78 integration fixture identities.

See [the coverage report](../tests/integration/COVERAGE.md) for local report paths.
