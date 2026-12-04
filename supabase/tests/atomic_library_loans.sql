-- Optional QA-only SQL regression. Run after the migration, without other QA
-- tests running. Everything (including the injected constraint) is rolled back.
BEGIN;
DO $$
DECLARE
    v_actor bigint;
    v_user bigint;
    v_book bigint;
    v_other_book bigint;
    v_loan bigint;
    v_key text := 'qa-sql-' || pg_catalog.gen_random_uuid()::text;
    v_result jsonb;
    v_original jsonb;
BEGIN
    IF has_function_privilege('anon', 'public.library_borrow(bigint,bigint,bigint,date,text)', 'EXECUTE')
       OR has_function_privilege('authenticated', 'public.library_borrow(bigint,bigint,bigint,date,text)', 'EXECUTE')
       OR has_function_privilege('anon', 'public.library_return(bigint,bigint,text)', 'EXECUTE')
       OR has_function_privilege('authenticated', 'public.library_return(bigint,bigint,text)', 'EXECUTE') THEN
        RAISE EXCEPTION 'Library functions must not be executable by browser roles';
    END IF;
    IF NOT has_function_privilege('service_role', 'public.library_borrow(bigint,bigint,bigint,date,text)', 'EXECUTE')
       OR NOT has_function_privilege('service_role', 'public.library_return(bigint,bigint,text)', 'EXECUTE') THEN
        RAISE EXCEPTION 'Service role must be able to call both library functions';
    END IF;
    IF (SELECT prosecdef FROM pg_proc WHERE oid = 'public.library_borrow(bigint,bigint,bigint,date,text)'::regprocedure)
       OR (SELECT prosecdef FROM pg_proc WHERE oid = 'public.library_return(bigint,bigint,text)'::regprocedure) THEN
        RAISE EXCEPTION 'Library functions must use invoker privileges';
    END IF;
    IF NOT (SELECT relrowsecurity FROM pg_class WHERE oid = 'public.library_borrow_requests'::regclass) THEN
        RAISE EXCEPTION 'Request ledger must have RLS enabled';
    END IF;

    INSERT INTO public.users(nama, role, password) VALUES (v_key || '-actor', 'admin', 'synthetic-sql-test') RETURNING id INTO v_actor;
    INSERT INTO public.users(nama, role, password, max_borrow, trust_score)
        VALUES (v_key || '-borrower', 'murid', 'synthetic-sql-test', 1, 77) RETURNING id INTO v_user;
    INSERT INTO public.books(code, title, quantity, available) VALUES (v_key, v_key, 2, 2) RETURNING id INTO v_book;
    INSERT INTO public.books(code, title) VALUES (v_key || '-other', v_key || '-other') RETURNING id INTO v_other_book;

    IF public.library_borrow(v_user, v_user, v_book)->>'code' IS DISTINCT FROM 'forbidden' THEN
        RAISE EXCEPTION 'Database must reject a non-staff operator';
    END IF;
    v_original := public.library_borrow(v_actor, v_user, v_book, NULL, v_key);
    IF v_original->>'success' IS DISTINCT FROM 'true' THEN RAISE EXCEPTION 'Initial borrow failed'; END IF;
    v_loan := (v_original->>'loan_id')::bigint;
    IF public.library_borrow(v_actor, v_user, v_book, NULL, v_key) <> v_original THEN
        RAISE EXCEPTION 'Replay must return the original result even at max_borrow';
    END IF;
    IF public.library_borrow(v_actor, v_user, v_other_book, NULL, v_key)->>'code' IS DISTINCT FROM 'idempotency_conflict' THEN
        RAISE EXCEPTION 'Same-key payload conflict must reject before writing';
    END IF;

    -- Force the FINAL score update to fail, after return insertion and loan
    -- completion. Catching the SQL error must roll back all effects of that call.
    EXECUTE format('ALTER TABLE public.users ADD CONSTRAINT qa_library_score_failure CHECK (id <> %s OR trust_score = 77) NOT VALID', v_user);
    BEGIN
        PERFORM public.library_return(v_actor, v_loan, 'baik');
        RAISE EXCEPTION 'Expected an injected check violation';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    IF (SELECT status FROM public.transactions WHERE id = v_loan) <> 'active'
       OR (SELECT available FROM public.books WHERE id = v_book) <> 1
       OR (SELECT num_borrows FROM public.users WHERE id = v_user) <> 1
       OR (SELECT count(*) FROM public.transactions WHERE user_id = v_user) <> 1 THEN
        RAISE EXCEPTION 'Failed return must roll back history, completion, inventory and counters';
    END IF;
    ALTER TABLE public.users DROP CONSTRAINT qa_library_score_failure;

    UPDATE public.users SET is_freezed = true WHERE id = v_user;
    v_result := public.library_return(v_actor, v_loan, 'baik');
    IF v_result->>'processed' IS DISTINCT FROM '1'
       OR (SELECT trust_score FROM public.users WHERE id = v_user) <> 77
       OR (SELECT available FROM public.books WHERE id = v_book) <> 2
       OR (SELECT count(*) FROM public.transactions WHERE returned_borrow_id = v_loan) <> 1 THEN
        RAISE EXCEPTION 'Frozen-score return must complete once and restore stock';
    END IF;
    IF public.library_return(v_actor, v_loan, 'baik')->>'success' IS DISTINCT FROM 'false' THEN
        RAISE EXCEPTION 'Completed loan must not be returned twice';
    END IF;
    IF public.library_borrow(v_actor, v_user, v_book, NULL, v_key) <> v_original
       OR (SELECT count(*) FROM public.transactions WHERE user_id = v_user) <> 2 THEN
        RAISE EXCEPTION 'A keyed retry after return must not borrow again';
    END IF;
    DELETE FROM public.transactions WHERE user_id = v_user;
    IF EXISTS (SELECT 1 FROM public.library_borrow_requests WHERE actor_id = v_actor) THEN
        RAISE EXCEPTION 'Deleting fixture history must cascade idempotency ledger cleanup';
    END IF;
END;
$$;
ROLLBACK;
