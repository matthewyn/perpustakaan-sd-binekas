-- Apply after schema-baseline.sql. No historical loans or stock are rewritten.
BEGIN;

ALTER TABLE public.transactions
    ADD COLUMN IF NOT EXISTS returned_borrow_id bigint
    REFERENCES public.transactions(id) ON DELETE SET NULL;
CREATE UNIQUE INDEX IF NOT EXISTS transactions_one_return_per_borrow
    ON public.transactions(returned_borrow_id) WHERE returned_borrow_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS public.library_borrow_requests (
    actor_id bigint NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    idempotency_key text NOT NULL CHECK (octet_length(idempotency_key) BETWEEN 1 AND 200),
    request_payload jsonb NOT NULL,
    response jsonb NOT NULL,
    transaction_id bigint NOT NULL REFERENCES public.transactions(id) ON DELETE CASCADE,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (actor_id, idempotency_key)
);
ALTER TABLE public.library_borrow_requests ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.library_borrow_requests FROM PUBLIC, anon, authenticated;
GRANT SELECT, INSERT ON public.library_borrow_requests TO service_role;
CREATE INDEX IF NOT EXISTS library_borrow_requests_transaction_idx
    ON public.library_borrow_requests(transaction_id);

CREATE OR REPLACE FUNCTION public.library_borrow(
    p_actor_id bigint, p_user_id bigint, p_book_id bigint,
    p_tanggal date DEFAULT NULL, p_idempotency_key text DEFAULT NULL
) RETURNS jsonb
LANGUAGE plpgsql VOLATILE SECURITY INVOKER
SET search_path = ''
SET timezone = 'UTC'
AS $$
DECLARE
    v_user public.users%ROWTYPE;
    v_book public.books%ROWTYPE;
    v_request public.library_borrow_requests%ROWTYPE;
    v_payload jsonb;
    v_response jsonb;
    v_date date := COALESCE(p_tanggal, CURRENT_DATE);
    v_count bigint;
    v_id bigint;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM public.users WHERE id = p_actor_id AND is_active AND role IN ('admin', 'guru')) THEN
        RETURN jsonb_build_object('success', false, 'code', 'forbidden', 'message', 'Sesi petugas tidak valid. Silakan login kembali.');
    END IF;
    IF p_user_id IS NULL OR p_user_id < 1 OR p_book_id IS NULL OR p_book_id < 1 THEN
        RETURN jsonb_build_object('success', false, 'message', 'User dan Buku wajib dipilih');
    END IF;
    IF p_idempotency_key IS NOT NULL AND
       (octet_length(p_idempotency_key) NOT BETWEEN 1 AND 200 OR p_idempotency_key !~ '^[!-~]+$') THEN
        RETURN jsonb_build_object('success', false, 'message', 'Idempotency-Key tidak valid');
    END IF;

    -- Preserve an omitted date as null in the fingerprint: a retry after midnight
    -- must replay the original result rather than become a different request.
    v_payload := jsonb_build_object('user_id', p_user_id, 'book_id', p_book_id, 'tanggal', p_tanggal);
    IF p_idempotency_key IS NOT NULL THEN
        PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(
            'library_borrow:' || p_actor_id::text || ':' || p_idempotency_key, 0));
        SELECT * INTO v_request FROM public.library_borrow_requests
            WHERE actor_id = p_actor_id AND idempotency_key = p_idempotency_key;
        IF FOUND THEN
            IF v_request.request_payload <> v_payload THEN
                RETURN jsonb_build_object('success', false, 'code', 'idempotency_conflict', 'message', 'Idempotency-Key sudah digunakan untuk permintaan berbeda');
            END IF;
            RETURN v_request.response;
        END IF;
    END IF;

    -- Both functions acquire resource locks in user -> book -> loan order.
    -- Re-read decisions AFTER waiting for locks; never trust PHP preflight data.
    SELECT * INTO v_user FROM public.users WHERE id = p_user_id FOR NO KEY UPDATE;
    IF NOT FOUND OR NOT v_user.is_active THEN
        RETURN jsonb_build_object('success', false, 'message', 'User tidak ditemukan atau tidak aktif');
    END IF;
    SELECT * INTO v_book FROM public.books WHERE id = p_book_id FOR NO KEY UPDATE;
    IF NOT FOUND OR v_book.is_test_data THEN
        RETURN jsonb_build_object('success', false, 'message', 'Buku tidak ditemukan');
    END IF;
    SELECT count(*) INTO v_count FROM public.transactions WHERE book_id = p_book_id AND status = 'active';
    IF v_book.available < 1 OR v_count >= v_book.quantity THEN
        RETURN jsonb_build_object('success', false, 'message', 'Stok buku di perpustakaan habis');
    END IF;
    SELECT count(*) INTO v_count FROM public.transactions WHERE user_id = p_user_id AND type = 'borrow' AND status = 'active';
    IF v_count >= v_user.max_borrow THEN
        RETURN jsonb_build_object('success', false, 'message', 'Batas maksimal peminjaman (' || v_user.max_borrow || ' buku) telah tercapai');
    END IF;

    INSERT INTO public.transactions(user_id, book_id, type, status, tanggal, due_date, pic_id, transaction_location)
        VALUES (p_user_id, p_book_id, 'borrow', 'active', v_date,
            v_date + CASE WHEN v_book.is_one_day_book THEN 1 ELSE 7 END, p_actor_id, 'perpustakaan')
        RETURNING id INTO v_id;
    v_response := jsonb_build_object('success', true, 'message', 'Peminjaman berhasil dicatat', 'loan_id', v_id);
    IF p_idempotency_key IS NOT NULL THEN
        INSERT INTO public.library_borrow_requests(actor_id, idempotency_key, request_payload, response, transaction_id)
            VALUES (p_actor_id, p_idempotency_key, v_payload, v_response, v_id);
    END IF;
    RETURN v_response;
END;
$$;

CREATE OR REPLACE FUNCTION public.library_return(
    p_actor_id bigint, p_loan_id bigint, p_condition text DEFAULT 'baik'
) RETURNS jsonb
LANGUAGE plpgsql VOLATILE SECURITY INVOKER
SET search_path = ''
SET timezone = 'UTC'
AS $$
DECLARE
    v_before public.transactions%ROWTYPE;
    v_loan public.transactions%ROWTYPE;
    v_user public.users%ROWTYPE;
    v_return_id bigint;
    v_total numeric;
    v_late numeric;
    v_on_time numeric;
    v_damaged numeric;
    v_score numeric;
    v_now timestamptz := now();
BEGIN
    IF NOT EXISTS (SELECT 1 FROM public.users WHERE id = p_actor_id AND is_active AND role IN ('admin', 'guru')) THEN
        RETURN jsonb_build_object('success', false, 'code', 'forbidden', 'message', 'Sesi petugas tidak valid. Silakan login kembali.');
    END IF;
    IF p_condition IS NULL OR p_condition NOT IN ('baik', 'rusak', 'hilang') THEN
        RETURN jsonb_build_object('success', false, 'message', 'Kondisi buku tidak valid');
    END IF;
    SELECT * INTO v_before FROM public.transactions WHERE id = p_loan_id AND type = 'borrow';
    IF NOT FOUND OR v_before.user_id IS NULL OR v_before.book_id IS NULL THEN
        RETURN jsonb_build_object('success', false, 'message', 'Peminjaman tidak ditemukan');
    END IF;
    SELECT * INTO v_user FROM public.users WHERE id = v_before.user_id FOR NO KEY UPDATE;
    IF NOT FOUND THEN
        RETURN jsonb_build_object('success', false, 'message', 'User tidak ditemukan');
    END IF;
    PERFORM 1 FROM public.books WHERE id = v_before.book_id FOR NO KEY UPDATE;
    IF NOT FOUND THEN
        RETURN jsonb_build_object('success', false, 'message', 'Buku tidak ditemukan');
    END IF;
    SELECT * INTO v_loan FROM public.transactions WHERE id = p_loan_id FOR UPDATE;
    IF NOT FOUND OR v_loan.type <> 'borrow' OR v_loan.status <> 'active'
       OR v_loan.user_id IS DISTINCT FROM v_before.user_id OR v_loan.book_id IS DISTINCT FROM v_before.book_id THEN
        RETURN jsonb_build_object('success', false, 'message', 'Peminjaman tidak aktif atau sudah dikembalikan');
    END IF;

    INSERT INTO public.transactions(user_id, book_id, book_copy_id, type, status, tanggal, due_date,
        book_condition, pic_id, transaction_location, completed_at, completed_by_id, returned_borrow_id)
        VALUES (v_loan.user_id, v_loan.book_id, v_loan.book_copy_id, 'return', 'completed', CURRENT_DATE,
            v_loan.due_date, p_condition::public.book_condition_enum, p_actor_id, 'perpustakaan',
            v_now, p_actor_id, v_loan.id)
        RETURNING id INTO v_return_id;
    UPDATE public.transactions SET status = 'completed', completed_at = v_now, completed_by_id = p_actor_id
        WHERE id = v_loan.id;

    -- Keep the existing 60-return trust-score formula and UTC comparisons.
    -- The user lock also prevents a freeze toggle or another return from racing
    -- this calculation. Any error rolls back return, completion and score together.
    IF NOT v_user.is_freezed THEN
        SELECT count(*),
            count(*) FILTER (WHERE COALESCE(completed_at, 'epoch'::timestamptz) > COALESCE(due_date::timestamp AT TIME ZONE 'UTC', 'epoch'::timestamptz)),
            count(*) FILTER (WHERE COALESCE(completed_at, 'epoch'::timestamptz) <= COALESCE(due_date::timestamp AT TIME ZONE 'UTC', 'epoch'::timestamptz)),
            count(*) FILTER (WHERE book_condition IN ('rusak', 'hilang'))
            INTO v_total, v_late, v_on_time, v_damaged
            FROM public.transactions WHERE user_id = v_loan.user_id AND type = 'return'
                AND status = 'completed' AND NOT is_finished_semester;
        v_score := CASE WHEN v_total = 0 THEN 0 ELSE
            200 * (least(v_total, 60) / 60) *
                (0.45 * (1 - v_late / v_total) + 0.35 * v_on_time / v_total + 0.2 * (1 - v_damaged / v_total)) END;
        UPDATE public.users SET trust_score = v_score WHERE id = v_loan.user_id AND NOT is_freezed;
    END IF;
    RETURN jsonb_build_object('success', true, 'processed', 1, 'loan_id', v_loan.id, 'return_id', v_return_id);
END;
$$;

REVOKE ALL ON FUNCTION public.library_borrow(bigint, bigint, bigint, date, text) FROM PUBLIC, anon, authenticated;
REVOKE ALL ON FUNCTION public.library_return(bigint, bigint, text) FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION public.library_borrow(bigint, bigint, bigint, date, text) TO service_role;
GRANT EXECUTE ON FUNCTION public.library_return(bigint, bigint, text) TO service_role;
NOTIFY pgrst, 'reload schema';
COMMIT;
