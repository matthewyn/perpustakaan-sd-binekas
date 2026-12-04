


SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;


COMMENT ON SCHEMA "public" IS 'standard public schema';



CREATE EXTENSION IF NOT EXISTS "pg_stat_statements" WITH SCHEMA "extensions";






CREATE EXTENSION IF NOT EXISTS "pg_trgm" WITH SCHEMA "public";






CREATE EXTENSION IF NOT EXISTS "pgcrypto" WITH SCHEMA "extensions";






CREATE EXTENSION IF NOT EXISTS "supabase_vault" WITH SCHEMA "vault";






CREATE EXTENSION IF NOT EXISTS "uuid-ossp" WITH SCHEMA "extensions";






CREATE TYPE "public"."book_condition_enum" AS ENUM (
    'baik',
    'rusak',
    'hilang'
);


ALTER TYPE "public"."book_condition_enum" OWNER TO "postgres";


CREATE TYPE "public"."book_contributor_role" AS ENUM (
    'penulis',
    'ilustrator'
);


ALTER TYPE "public"."book_contributor_role" OWNER TO "postgres";


CREATE TYPE "public"."transaction_location_enum" AS ENUM (
    'perpustakaan',
    'kelas'
);


ALTER TYPE "public"."transaction_location_enum" OWNER TO "postgres";


CREATE TYPE "public"."transaction_status_enum" AS ENUM (
    'active',
    'completed',
    'overdue',
    'lost'
);


ALTER TYPE "public"."transaction_status_enum" OWNER TO "postgres";


CREATE TYPE "public"."transaction_type_enum" AS ENUM (
    'borrow',
    'return'
);


ALTER TYPE "public"."transaction_type_enum" OWNER TO "postgres";


CREATE TYPE "public"."user_role" AS ENUM (
    'murid',
    'guru',
    'admin'
);


ALTER TYPE "public"."user_role" OWNER TO "postgres";


CREATE OR REPLACE FUNCTION "public"."rls_auto_enable"() RETURNS "event_trigger"
    LANGUAGE "plpgsql" SECURITY DEFINER
    SET "search_path" TO 'pg_catalog'
    AS $$
DECLARE
  cmd record;
BEGIN
  FOR cmd IN
    SELECT *
    FROM pg_event_trigger_ddl_commands()
    WHERE command_tag IN ('CREATE TABLE', 'CREATE TABLE AS', 'SELECT INTO')
      AND object_type IN ('table','partitioned table')
  LOOP
     IF cmd.schema_name IS NOT NULL AND cmd.schema_name IN ('public') AND cmd.schema_name NOT IN ('pg_catalog','information_schema') AND cmd.schema_name NOT LIKE 'pg_toast%' AND cmd.schema_name NOT LIKE 'pg_temp%' THEN
      BEGIN
        EXECUTE format('alter table if exists %s enable row level security', cmd.object_identity);
        RAISE LOG 'rls_auto_enable: enabled RLS on %', cmd.object_identity;
      EXCEPTION
        WHEN OTHERS THEN
          RAISE LOG 'rls_auto_enable: failed to enable RLS on %', cmd.object_identity;
      END;
     ELSE
        RAISE LOG 'rls_auto_enable: skip % (either system schema or not in enforced list: %.)', cmd.object_identity, cmd.schema_name;
     END IF;
  END LOOP;
END;
$$;


ALTER FUNCTION "public"."rls_auto_enable"() OWNER TO "postgres";


CREATE OR REPLACE FUNCTION "public"."set_updated_at"() RETURNS "trigger"
    LANGUAGE "plpgsql"
    AS $$
BEGIN
  NEW.updated_at = now();
  RETURN NEW;
END;
$$;


ALTER FUNCTION "public"."set_updated_at"() OWNER TO "postgres";


COMMENT ON FUNCTION "public"."set_updated_at"() IS 'Mengisi otomatis kolom updated_at setiap kali baris diubah.';



CREATE OR REPLACE FUNCTION "public"."sync_book_availability"() RETURNS "trigger"
    LANGUAGE "plpgsql"
    AS $$
DECLARE
  affected_book_id bigint;
BEGIN
  affected_book_id := COALESCE(NEW.book_id, OLD.book_id);

  UPDATE public.books b
  SET available = b.quantity - (
    SELECT COUNT(*) FROM public.transactions t
    WHERE t.book_id = affected_book_id AND t.status = 'active'
  )
  WHERE b.id = affected_book_id;

  RETURN NULL;
END;
$$;


ALTER FUNCTION "public"."sync_book_availability"() OWNER TO "postgres";


COMMENT ON FUNCTION "public"."sync_book_availability"() IS 'Auto-update books.available berdasarkan transaksi status=active. Dipanggil trigger, jangan dipanggil manual dari app.';



CREATE OR REPLACE FUNCTION "public"."sync_user_borrow_count"() RETURNS "trigger"
    LANGUAGE "plpgsql"
    AS $$
DECLARE
  affected_user_id bigint;
BEGIN
  affected_user_id := COALESCE(NEW.user_id, OLD.user_id);

  UPDATE public.users u
  SET num_borrows = (
    SELECT COUNT(*) FROM public.transactions t
    WHERE t.user_id = affected_user_id AND t.status = 'active'
  )
  WHERE u.id = affected_user_id;

  RETURN NULL;
END;
$$;


ALTER FUNCTION "public"."sync_user_borrow_count"() OWNER TO "postgres";


COMMENT ON FUNCTION "public"."sync_user_borrow_count"() IS 'Auto-update users.num_borrows berdasarkan transaksi status=active. Dipanggil trigger, jangan dipanggil manual dari app.';


SET default_tablespace = '';

SET default_table_access_method = "heap";


CREATE TABLE IF NOT EXISTS "public"."authors" (
    "id" bigint NOT NULL,
    "name" character varying NOT NULL
);


ALTER TABLE "public"."authors" OWNER TO "postgres";


COMMENT ON TABLE "public"."authors" IS 'Master data penulis & ilustrator (dipakai lewat book_authors).';



ALTER TABLE "public"."authors" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."authors_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE IF NOT EXISTS "public"."book_authors" (
    "book_id" bigint NOT NULL,
    "author_id" bigint NOT NULL,
    "role" "public"."book_contributor_role" NOT NULL
);


ALTER TABLE "public"."book_authors" OWNER TO "postgres";


COMMENT ON TABLE "public"."book_authors" IS 'Relasi buku <-> penulis/ilustrator. Satu buku bisa punya banyak kontributor.';



CREATE TABLE IF NOT EXISTS "public"."book_copies" (
    "id" bigint NOT NULL,
    "book_id" bigint NOT NULL,
    "uid" "text" NOT NULL,
    "is_active" boolean DEFAULT true NOT NULL,
    "created_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    "updated_at" timestamp with time zone
);


ALTER TABLE "public"."book_copies" OWNER TO "postgres";


CREATE SEQUENCE IF NOT EXISTS "public"."book_copies_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


ALTER SEQUENCE "public"."book_copies_id_seq" OWNER TO "postgres";


ALTER SEQUENCE "public"."book_copies_id_seq" OWNED BY "public"."book_copies"."id";



CREATE TABLE IF NOT EXISTS "public"."book_genres" (
    "book_id" bigint NOT NULL,
    "genre_id" bigint NOT NULL
);


ALTER TABLE "public"."book_genres" OWNER TO "postgres";


COMMENT ON TABLE "public"."book_genres" IS 'Relasi buku <-> genre. Satu buku bisa multi-genre.';



CREATE TABLE IF NOT EXISTS "public"."book_series" (
    "id" bigint NOT NULL,
    "name" character varying NOT NULL
);


ALTER TABLE "public"."book_series" OWNER TO "postgres";


COMMENT ON TABLE "public"."book_series" IS 'Master data seri buku (mis. "Harry Potter").';



ALTER TABLE "public"."book_series" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."book_series_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE IF NOT EXISTS "public"."books" (
    "id" bigint NOT NULL,
    "code" character varying,
    "title" character varying NOT NULL,
    "publisher_id" bigint,
    "series_id" bigint,
    "year" integer,
    "isbn" character varying,
    "ddc_number" character varying,
    "image" "text",
    "synopsis" "text",
    "notes" "text",
    "shelf_position" character varying,
    "quantity" integer DEFAULT 1 NOT NULL,
    "available" integer DEFAULT 1 NOT NULL,
    "is_one_day_book" boolean DEFAULT false NOT NULL,
    "is_in_class" boolean DEFAULT false NOT NULL,
    "is_test_data" boolean DEFAULT false NOT NULL,
    "created_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    "updated_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    CONSTRAINT "books_available_check" CHECK (("available" >= 0)),
    CONSTRAINT "books_quantity_check" CHECK (("quantity" >= 0)),
    CONSTRAINT "chk_available_le_quantity" CHECK (("available" <= "quantity"))
);


ALTER TABLE "public"."books" OWNER TO "postgres";


COMMENT ON TABLE "public"."books" IS 'Katalog buku. author/illustrator/genre TIDAK ada di sini -> lihat book_authors & book_genres.';



COMMENT ON COLUMN "public"."books"."available" IS 'Jumlah eksemplar yang sedang TIDAK dipinjam. Dihitung otomatis oleh trigger trg_sync_book_availability, jangan diupdate manual.';



ALTER TABLE "public"."books" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."books_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE OR REPLACE VIEW "public"."books_view" AS
SELECT
    NULL::bigint AS "id",
    NULL::character varying AS "code",
    NULL::character varying AS "title",
    NULL::bigint AS "publisher_id",
    NULL::bigint AS "series_id",
    NULL::integer AS "year",
    NULL::character varying AS "isbn",
    NULL::character varying AS "ddc_number",
    NULL::"text" AS "image",
    NULL::"text" AS "synopsis",
    NULL::"text" AS "notes",
    NULL::character varying AS "shelf_position",
    NULL::integer AS "quantity",
    NULL::integer AS "available",
    NULL::boolean AS "is_one_day_book",
    NULL::boolean AS "is_in_class",
    NULL::boolean AS "is_test_data",
    NULL::timestamp with time zone AS "created_at",
    NULL::timestamp with time zone AS "updated_at",
    NULL::"text"[] AS "uid",
    NULL::character varying[] AS "authors",
    NULL::character varying[] AS "illustrators",
    NULL::character varying[] AS "genres",
    NULL::character varying AS "publisher",
    NULL::character varying AS "series";


ALTER VIEW "public"."books_view" OWNER TO "postgres";


CREATE TABLE IF NOT EXISTS "public"."classes" (
    "id" bigint NOT NULL,
    "nama_kelas" character varying NOT NULL,
    "created_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    "updated_at" timestamp with time zone DEFAULT "now"() NOT NULL
);


ALTER TABLE "public"."classes" OWNER TO "postgres";


COMMENT ON TABLE "public"."classes" IS 'Daftar kelas di sekolah.';



ALTER TABLE "public"."classes" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."classes_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE IF NOT EXISTS "public"."genres" (
    "id" bigint NOT NULL,
    "name" character varying NOT NULL
);


ALTER TABLE "public"."genres" OWNER TO "postgres";


COMMENT ON TABLE "public"."genres" IS 'Master data genre buku.';



ALTER TABLE "public"."genres" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."genres_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE IF NOT EXISTS "public"."publishers" (
    "id" bigint NOT NULL,
    "name" character varying NOT NULL
);


ALTER TABLE "public"."publishers" OWNER TO "postgres";


COMMENT ON TABLE "public"."publishers" IS 'Master data penerbit.';



ALTER TABLE "public"."publishers" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."publishers_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE IF NOT EXISTS "public"."students" (
    "user_id" bigint NOT NULL,
    "nisn" character varying NOT NULL,
    "class_id" bigint
);


ALTER TABLE "public"."students" OWNER TO "postgres";


COMMENT ON TABLE "public"."students" IS 'Data tambahan khusus siswa.';



CREATE TABLE IF NOT EXISTS "public"."teachers" (
    "user_id" bigint NOT NULL,
    "nip" character varying NOT NULL,
    "jabatan" character varying,
    "class_id" bigint
);


ALTER TABLE "public"."teachers" OWNER TO "postgres";


COMMENT ON TABLE "public"."teachers" IS 'Data tambahan khusus guru/staf.';



CREATE TABLE IF NOT EXISTS "public"."transactions" (
    "id" bigint NOT NULL,
    "user_id" bigint,
    "book_id" bigint,
    "type" "public"."transaction_type_enum" NOT NULL,
    "status" "public"."transaction_status_enum" DEFAULT 'active'::"public"."transaction_status_enum" NOT NULL,
    "tanggal" "date" DEFAULT CURRENT_DATE NOT NULL,
    "due_date" "date",
    "book_condition" "public"."book_condition_enum",
    "last_penalty_date" "date",
    "transaction_location" "public"."transaction_location_enum" DEFAULT 'perpustakaan'::"public"."transaction_location_enum" NOT NULL,
    "pic_id" bigint,
    "completed_at" timestamp with time zone,
    "completed_by_id" bigint,
    "is_finished_semester" boolean DEFAULT false NOT NULL,
    "is_test_data" boolean DEFAULT false NOT NULL,
    "created_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    "book_copy_id" bigint
);


ALTER TABLE "public"."transactions" OWNER TO "postgres";


COMMENT ON TABLE "public"."transactions" IS 'Histori peminjaman/pengembalian. Nama petugas TIDAK disimpan di sini -> JOIN ke users lewat pic_id/completed_by_id (aman karena users pakai soft delete).';



ALTER TABLE "public"."transactions" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."transactions_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE IF NOT EXISTS "public"."users" (
    "id" bigint NOT NULL,
    "nama" character varying NOT NULL,
    "role" "public"."user_role" NOT NULL,
    "password" character varying NOT NULL,
    "max_borrow" integer DEFAULT 1 NOT NULL,
    "num_borrows" integer DEFAULT 0 NOT NULL,
    "trust_score" numeric DEFAULT 0.0 NOT NULL,
    "is_freezed" boolean DEFAULT false NOT NULL,
    "is_active" boolean DEFAULT true NOT NULL,
    "is_test_data" boolean DEFAULT false NOT NULL,
    "created_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    "updated_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    "uid" "text",
    CONSTRAINT "users_max_borrow_check" CHECK (("max_borrow" >= 0)),
    CONSTRAINT "users_num_borrows_check" CHECK (("num_borrows" >= 0))
);


ALTER TABLE "public"."users" OWNER TO "postgres";


COMMENT ON TABLE "public"."users" IS 'Data inti semua pengguna (siswa/guru/admin). Field spesifik-role ada di students/teachers.';



COMMENT ON COLUMN "public"."users"."num_borrows" IS 'Dihitung OTOMATIS oleh trigger trg_sync_user_borrow_count. Jangan diupdate manual dari aplikasi.';



COMMENT ON COLUMN "public"."users"."is_active" IS 'Soft delete. User yang keluar/lulus di-nonaktifkan (false), bukan dihapus, agar histori transaksi tetap valid.';



ALTER TABLE "public"."users" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."users_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE OR REPLACE VIEW "public"."users_view" AS
 SELECT "u"."id",
    "u"."nama",
    "u"."role",
    "u"."password",
    "u"."uid",
    "u"."max_borrow",
    "u"."num_borrows",
    "u"."trust_score",
    "u"."is_freezed",
    "u"."is_active",
    "u"."is_test_data",
    "u"."created_at",
    "u"."updated_at",
    "s"."nisn",
    COALESCE("s"."class_id", "t"."class_id") AS "class_id",
    COALESCE("sc"."nama_kelas", "tc"."nama_kelas") AS "nama_kelas",
    "t"."nip",
    "t"."jabatan"
   FROM (((("public"."users" "u"
     LEFT JOIN "public"."students" "s" ON (("s"."user_id" = "u"."id")))
     LEFT JOIN "public"."teachers" "t" ON (("t"."user_id" = "u"."id")))
     LEFT JOIN "public"."classes" "sc" ON (("sc"."id" = "s"."class_id")))
     LEFT JOIN "public"."classes" "tc" ON (("tc"."id" = "t"."class_id")));


ALTER VIEW "public"."users_view" OWNER TO "postgres";


CREATE TABLE IF NOT EXISTS "public"."website_config" (
    "id" bigint NOT NULL,
    "created_at" timestamp with time zone DEFAULT "now"() NOT NULL,
    "site_name" "text",
    "navbar_logo" "text",
    "homepage_logo" "text",
    "login_background_image" "text"
);


ALTER TABLE "public"."website_config" OWNER TO "postgres";


ALTER TABLE "public"."website_config" ALTER COLUMN "id" ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME "public"."website_config_id_seq"
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



ALTER TABLE ONLY "public"."book_copies" ALTER COLUMN "id" SET DEFAULT "nextval"('"public"."book_copies_id_seq"'::"regclass");



ALTER TABLE ONLY "public"."authors"
    ADD CONSTRAINT "authors_name_key" UNIQUE ("name");



ALTER TABLE ONLY "public"."authors"
    ADD CONSTRAINT "authors_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."book_authors"
    ADD CONSTRAINT "book_authors_pkey" PRIMARY KEY ("book_id", "author_id", "role");



ALTER TABLE ONLY "public"."book_copies"
    ADD CONSTRAINT "book_copies_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."book_genres"
    ADD CONSTRAINT "book_genres_pkey" PRIMARY KEY ("book_id", "genre_id");



ALTER TABLE ONLY "public"."book_series"
    ADD CONSTRAINT "book_series_name_key" UNIQUE ("name");



ALTER TABLE ONLY "public"."book_series"
    ADD CONSTRAINT "book_series_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."books"
    ADD CONSTRAINT "books_code_key" UNIQUE ("code");



ALTER TABLE ONLY "public"."books"
    ADD CONSTRAINT "books_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."classes"
    ADD CONSTRAINT "classes_nama_kelas_key" UNIQUE ("nama_kelas");



ALTER TABLE ONLY "public"."classes"
    ADD CONSTRAINT "classes_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."genres"
    ADD CONSTRAINT "genres_name_key" UNIQUE ("name");



ALTER TABLE ONLY "public"."genres"
    ADD CONSTRAINT "genres_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."publishers"
    ADD CONSTRAINT "publishers_name_key" UNIQUE ("name");



ALTER TABLE ONLY "public"."publishers"
    ADD CONSTRAINT "publishers_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."students"
    ADD CONSTRAINT "students_nisn_key" UNIQUE ("nisn");



ALTER TABLE ONLY "public"."students"
    ADD CONSTRAINT "students_pkey" PRIMARY KEY ("user_id");



ALTER TABLE ONLY "public"."teachers"
    ADD CONSTRAINT "teachers_nip_key" UNIQUE ("nip");



ALTER TABLE ONLY "public"."teachers"
    ADD CONSTRAINT "teachers_pkey" PRIMARY KEY ("user_id");



ALTER TABLE ONLY "public"."transactions"
    ADD CONSTRAINT "transactions_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."users"
    ADD CONSTRAINT "users_pkey" PRIMARY KEY ("id");



ALTER TABLE ONLY "public"."website_config"
    ADD CONSTRAINT "website_config_pkey" PRIMARY KEY ("id");



CREATE INDEX "book_copies_book_id_idx" ON "public"."book_copies" USING "btree" ("book_id");



CREATE UNIQUE INDEX "book_copies_uid_unique" ON "public"."book_copies" USING "btree" ("uid");



CREATE INDEX "idx_book_authors_author_id" ON "public"."book_authors" USING "btree" ("author_id");



CREATE INDEX "idx_book_genres_genre_id" ON "public"."book_genres" USING "btree" ("genre_id");



CREATE INDEX "idx_books_isbn" ON "public"."books" USING "btree" ("isbn");



CREATE INDEX "idx_books_publisher" ON "public"."books" USING "btree" ("publisher_id");



CREATE INDEX "idx_books_series" ON "public"."books" USING "btree" ("series_id");



CREATE INDEX "idx_books_title_trgm" ON "public"."books" USING "gin" ("title" "public"."gin_trgm_ops");



CREATE INDEX "idx_students_class_id" ON "public"."students" USING "btree" ("class_id");



CREATE INDEX "idx_transactions_active_lookup" ON "public"."transactions" USING "btree" ("book_id", "user_id") WHERE ("status" = 'active'::"public"."transaction_status_enum");



CREATE INDEX "idx_transactions_book_id" ON "public"."transactions" USING "btree" ("book_id");



CREATE INDEX "idx_transactions_completed_by_id" ON "public"."transactions" USING "btree" ("completed_by_id");



CREATE INDEX "idx_transactions_pic_id" ON "public"."transactions" USING "btree" ("pic_id");



CREATE INDEX "idx_transactions_status" ON "public"."transactions" USING "btree" ("status");



CREATE INDEX "idx_transactions_user_id" ON "public"."transactions" USING "btree" ("user_id");



CREATE INDEX "idx_users_is_active" ON "public"."users" USING "btree" ("is_active");



CREATE INDEX "idx_users_role" ON "public"."users" USING "btree" ("role");



CREATE INDEX "teachers_class_id_idx" ON "public"."teachers" USING "btree" ("class_id");



CREATE INDEX "transactions_book_copy_id_idx" ON "public"."transactions" USING "btree" ("book_copy_id");



CREATE UNIQUE INDEX "users_uid_unique" ON "public"."users" USING "btree" ("uid") WHERE ("uid" IS NOT NULL);



CREATE OR REPLACE VIEW "public"."books_view" AS
 SELECT "b"."id",
    "b"."code",
    "b"."title",
    "b"."publisher_id",
    "b"."series_id",
    "b"."year",
    "b"."isbn",
    "b"."ddc_number",
    "b"."image",
    "b"."synopsis",
    "b"."notes",
    "b"."shelf_position",
    "b"."quantity",
    "b"."available",
    "b"."is_one_day_book",
    "b"."is_in_class",
    "b"."is_test_data",
    "b"."created_at",
    "b"."updated_at",
    COALESCE("array_agg"(DISTINCT "bc"."uid") FILTER (WHERE (("bc"."uid" IS NOT NULL) AND ("bc"."is_active" = true))), ARRAY[]::"text"[]) AS "uid",
    COALESCE("array_agg"(DISTINCT "a"."name") FILTER (WHERE (("ba"."role" = 'penulis'::"public"."book_contributor_role") AND ("a"."name" IS NOT NULL))), (ARRAY[]::"text"[])::character varying[]) AS "authors",
    COALESCE("array_agg"(DISTINCT "a"."name") FILTER (WHERE (("ba"."role" = 'ilustrator'::"public"."book_contributor_role") AND ("a"."name" IS NOT NULL))), (ARRAY[]::"text"[])::character varying[]) AS "illustrators",
    COALESCE("array_agg"(DISTINCT "g"."name") FILTER (WHERE ("g"."name" IS NOT NULL)), (ARRAY[]::"text"[])::character varying[]) AS "genres",
    "p"."name" AS "publisher",
    "bs"."name" AS "series"
   FROM ((((((("public"."books" "b"
     LEFT JOIN "public"."publishers" "p" ON (("p"."id" = "b"."publisher_id")))
     LEFT JOIN "public"."book_series" "bs" ON (("bs"."id" = "b"."series_id")))
     LEFT JOIN "public"."book_copies" "bc" ON (("bc"."book_id" = "b"."id")))
     LEFT JOIN "public"."book_authors" "ba" ON (("ba"."book_id" = "b"."id")))
     LEFT JOIN "public"."authors" "a" ON (("a"."id" = "ba"."author_id")))
     LEFT JOIN "public"."book_genres" "bg" ON (("bg"."book_id" = "b"."id")))
     LEFT JOIN "public"."genres" "g" ON (("g"."id" = "bg"."genre_id")))
  GROUP BY "b"."id", "p"."name", "bs"."name";



CREATE OR REPLACE TRIGGER "trg_books_updated_at" BEFORE UPDATE ON "public"."books" FOR EACH ROW EXECUTE FUNCTION "public"."set_updated_at"();



CREATE OR REPLACE TRIGGER "trg_classes_updated_at" BEFORE UPDATE ON "public"."classes" FOR EACH ROW EXECUTE FUNCTION "public"."set_updated_at"();



CREATE OR REPLACE TRIGGER "trg_sync_book_availability" AFTER INSERT OR DELETE OR UPDATE OF "status", "book_id" ON "public"."transactions" FOR EACH ROW EXECUTE FUNCTION "public"."sync_book_availability"();



CREATE OR REPLACE TRIGGER "trg_sync_user_borrow_count" AFTER INSERT OR DELETE OR UPDATE OF "status", "user_id" ON "public"."transactions" FOR EACH ROW EXECUTE FUNCTION "public"."sync_user_borrow_count"();



CREATE OR REPLACE TRIGGER "trg_users_updated_at" BEFORE UPDATE ON "public"."users" FOR EACH ROW EXECUTE FUNCTION "public"."set_updated_at"();



ALTER TABLE ONLY "public"."book_authors"
    ADD CONSTRAINT "book_authors_author_id_fkey" FOREIGN KEY ("author_id") REFERENCES "public"."authors"("id") ON DELETE RESTRICT;



ALTER TABLE ONLY "public"."book_authors"
    ADD CONSTRAINT "book_authors_book_id_fkey" FOREIGN KEY ("book_id") REFERENCES "public"."books"("id") ON DELETE CASCADE;



ALTER TABLE ONLY "public"."book_copies"
    ADD CONSTRAINT "book_copies_book_id_fkey" FOREIGN KEY ("book_id") REFERENCES "public"."books"("id") ON DELETE CASCADE;



ALTER TABLE ONLY "public"."book_genres"
    ADD CONSTRAINT "book_genres_book_id_fkey" FOREIGN KEY ("book_id") REFERENCES "public"."books"("id") ON DELETE CASCADE;



ALTER TABLE ONLY "public"."book_genres"
    ADD CONSTRAINT "book_genres_genre_id_fkey" FOREIGN KEY ("genre_id") REFERENCES "public"."genres"("id") ON DELETE RESTRICT;



ALTER TABLE ONLY "public"."books"
    ADD CONSTRAINT "books_publisher_id_fkey" FOREIGN KEY ("publisher_id") REFERENCES "public"."publishers"("id") ON DELETE SET NULL;



ALTER TABLE ONLY "public"."books"
    ADD CONSTRAINT "books_series_id_fkey" FOREIGN KEY ("series_id") REFERENCES "public"."book_series"("id") ON DELETE SET NULL;



ALTER TABLE ONLY "public"."students"
    ADD CONSTRAINT "students_class_id_fkey" FOREIGN KEY ("class_id") REFERENCES "public"."classes"("id") ON DELETE SET NULL;



ALTER TABLE ONLY "public"."students"
    ADD CONSTRAINT "students_user_id_fkey" FOREIGN KEY ("user_id") REFERENCES "public"."users"("id") ON DELETE CASCADE;



ALTER TABLE ONLY "public"."teachers"
    ADD CONSTRAINT "teachers_class_id_fkey" FOREIGN KEY ("class_id") REFERENCES "public"."classes"("id") ON DELETE SET NULL;



ALTER TABLE ONLY "public"."teachers"
    ADD CONSTRAINT "teachers_user_id_fkey" FOREIGN KEY ("user_id") REFERENCES "public"."users"("id") ON DELETE CASCADE;



ALTER TABLE ONLY "public"."transactions"
    ADD CONSTRAINT "transactions_book_copy_id_fkey" FOREIGN KEY ("book_copy_id") REFERENCES "public"."book_copies"("id") ON DELETE SET NULL;



ALTER TABLE ONLY "public"."transactions"
    ADD CONSTRAINT "transactions_book_id_fkey" FOREIGN KEY ("book_id") REFERENCES "public"."books"("id") ON DELETE SET NULL;



ALTER TABLE ONLY "public"."transactions"
    ADD CONSTRAINT "transactions_completed_by_id_fkey" FOREIGN KEY ("completed_by_id") REFERENCES "public"."users"("id");



ALTER TABLE ONLY "public"."transactions"
    ADD CONSTRAINT "transactions_pic_id_fkey" FOREIGN KEY ("pic_id") REFERENCES "public"."users"("id");



ALTER TABLE ONLY "public"."transactions"
    ADD CONSTRAINT "transactions_user_id_fkey" FOREIGN KEY ("user_id") REFERENCES "public"."users"("id") ON DELETE SET NULL;



ALTER TABLE "public"."authors" ENABLE ROW LEVEL SECURITY;


CREATE POLICY "authors_public_read" ON "public"."authors" FOR SELECT USING (true);



ALTER TABLE "public"."book_authors" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."book_copies" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."book_genres" ENABLE ROW LEVEL SECURITY;


CREATE POLICY "book_genres_public_read" ON "public"."book_genres" FOR SELECT USING (true);



ALTER TABLE "public"."book_series" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."books" ENABLE ROW LEVEL SECURITY;


CREATE POLICY "books_public_read" ON "public"."books" FOR SELECT USING (true);



CREATE POLICY "books_view_public_read" ON "public"."book_authors" FOR SELECT USING (true);



ALTER TABLE "public"."classes" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."genres" ENABLE ROW LEVEL SECURITY;


CREATE POLICY "genres_public_read" ON "public"."genres" FOR SELECT USING (true);



ALTER TABLE "public"."publishers" ENABLE ROW LEVEL SECURITY;


CREATE POLICY "publishers_public_read" ON "public"."publishers" FOR SELECT USING (true);



ALTER TABLE "public"."students" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."teachers" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."transactions" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."users" ENABLE ROW LEVEL SECURITY;


ALTER TABLE "public"."website_config" ENABLE ROW LEVEL SECURITY;


CREATE POLICY "website_config_public_read" ON "public"."website_config" FOR SELECT USING (true);





ALTER PUBLICATION "supabase_realtime" OWNER TO "postgres";


GRANT USAGE ON SCHEMA "public" TO "postgres";
GRANT USAGE ON SCHEMA "public" TO "anon";
GRANT USAGE ON SCHEMA "public" TO "authenticated";
GRANT USAGE ON SCHEMA "public" TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_in"("cstring") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_in"("cstring") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_in"("cstring") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_in"("cstring") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_out"("public"."gtrgm") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_out"("public"."gtrgm") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_out"("public"."gtrgm") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_out"("public"."gtrgm") TO "service_role";






















































































































































GRANT ALL ON FUNCTION "public"."gin_extract_query_trgm"("text", "internal", smallint, "internal", "internal", "internal", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gin_extract_query_trgm"("text", "internal", smallint, "internal", "internal", "internal", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gin_extract_query_trgm"("text", "internal", smallint, "internal", "internal", "internal", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gin_extract_query_trgm"("text", "internal", smallint, "internal", "internal", "internal", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gin_extract_value_trgm"("text", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gin_extract_value_trgm"("text", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gin_extract_value_trgm"("text", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gin_extract_value_trgm"("text", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gin_trgm_consistent"("internal", smallint, "text", integer, "internal", "internal", "internal", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gin_trgm_consistent"("internal", smallint, "text", integer, "internal", "internal", "internal", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gin_trgm_consistent"("internal", smallint, "text", integer, "internal", "internal", "internal", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gin_trgm_consistent"("internal", smallint, "text", integer, "internal", "internal", "internal", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gin_trgm_triconsistent"("internal", smallint, "text", integer, "internal", "internal", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gin_trgm_triconsistent"("internal", smallint, "text", integer, "internal", "internal", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gin_trgm_triconsistent"("internal", smallint, "text", integer, "internal", "internal", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gin_trgm_triconsistent"("internal", smallint, "text", integer, "internal", "internal", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_compress"("internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_compress"("internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_compress"("internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_compress"("internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_consistent"("internal", "text", smallint, "oid", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_consistent"("internal", "text", smallint, "oid", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_consistent"("internal", "text", smallint, "oid", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_consistent"("internal", "text", smallint, "oid", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_decompress"("internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_decompress"("internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_decompress"("internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_decompress"("internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_distance"("internal", "text", smallint, "oid", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_distance"("internal", "text", smallint, "oid", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_distance"("internal", "text", smallint, "oid", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_distance"("internal", "text", smallint, "oid", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_options"("internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_options"("internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_options"("internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_options"("internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_penalty"("internal", "internal", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_penalty"("internal", "internal", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_penalty"("internal", "internal", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_penalty"("internal", "internal", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_picksplit"("internal", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_picksplit"("internal", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_picksplit"("internal", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_picksplit"("internal", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_same"("public"."gtrgm", "public"."gtrgm", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_same"("public"."gtrgm", "public"."gtrgm", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_same"("public"."gtrgm", "public"."gtrgm", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_same"("public"."gtrgm", "public"."gtrgm", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."gtrgm_union"("internal", "internal") TO "postgres";
GRANT ALL ON FUNCTION "public"."gtrgm_union"("internal", "internal") TO "anon";
GRANT ALL ON FUNCTION "public"."gtrgm_union"("internal", "internal") TO "authenticated";
GRANT ALL ON FUNCTION "public"."gtrgm_union"("internal", "internal") TO "service_role";



GRANT ALL ON FUNCTION "public"."rls_auto_enable"() TO "anon";
GRANT ALL ON FUNCTION "public"."rls_auto_enable"() TO "authenticated";
GRANT ALL ON FUNCTION "public"."rls_auto_enable"() TO "service_role";



GRANT ALL ON FUNCTION "public"."set_limit"(real) TO "postgres";
GRANT ALL ON FUNCTION "public"."set_limit"(real) TO "anon";
GRANT ALL ON FUNCTION "public"."set_limit"(real) TO "authenticated";
GRANT ALL ON FUNCTION "public"."set_limit"(real) TO "service_role";



GRANT ALL ON FUNCTION "public"."set_updated_at"() TO "anon";
GRANT ALL ON FUNCTION "public"."set_updated_at"() TO "authenticated";
GRANT ALL ON FUNCTION "public"."set_updated_at"() TO "service_role";



GRANT ALL ON FUNCTION "public"."show_limit"() TO "postgres";
GRANT ALL ON FUNCTION "public"."show_limit"() TO "anon";
GRANT ALL ON FUNCTION "public"."show_limit"() TO "authenticated";
GRANT ALL ON FUNCTION "public"."show_limit"() TO "service_role";



GRANT ALL ON FUNCTION "public"."show_trgm"("text") TO "postgres";
GRANT ALL ON FUNCTION "public"."show_trgm"("text") TO "anon";
GRANT ALL ON FUNCTION "public"."show_trgm"("text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."show_trgm"("text") TO "service_role";



GRANT ALL ON FUNCTION "public"."similarity"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."similarity"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."similarity"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."similarity"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."similarity_dist"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."similarity_dist"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."similarity_dist"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."similarity_dist"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."similarity_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."similarity_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."similarity_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."similarity_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."strict_word_similarity"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."strict_word_similarity"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."strict_word_similarity"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."strict_word_similarity"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."strict_word_similarity_commutator_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_commutator_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_commutator_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_commutator_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_commutator_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_commutator_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_commutator_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_commutator_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_dist_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."strict_word_similarity_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."strict_word_similarity_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."sync_book_availability"() TO "anon";
GRANT ALL ON FUNCTION "public"."sync_book_availability"() TO "authenticated";
GRANT ALL ON FUNCTION "public"."sync_book_availability"() TO "service_role";



GRANT ALL ON FUNCTION "public"."sync_user_borrow_count"() TO "anon";
GRANT ALL ON FUNCTION "public"."sync_user_borrow_count"() TO "authenticated";
GRANT ALL ON FUNCTION "public"."sync_user_borrow_count"() TO "service_role";



GRANT ALL ON FUNCTION "public"."word_similarity"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."word_similarity"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."word_similarity"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."word_similarity"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."word_similarity_commutator_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."word_similarity_commutator_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."word_similarity_commutator_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."word_similarity_commutator_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."word_similarity_dist_commutator_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."word_similarity_dist_commutator_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."word_similarity_dist_commutator_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."word_similarity_dist_commutator_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."word_similarity_dist_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."word_similarity_dist_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."word_similarity_dist_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."word_similarity_dist_op"("text", "text") TO "service_role";



GRANT ALL ON FUNCTION "public"."word_similarity_op"("text", "text") TO "postgres";
GRANT ALL ON FUNCTION "public"."word_similarity_op"("text", "text") TO "anon";
GRANT ALL ON FUNCTION "public"."word_similarity_op"("text", "text") TO "authenticated";
GRANT ALL ON FUNCTION "public"."word_similarity_op"("text", "text") TO "service_role";


















GRANT ALL ON TABLE "public"."authors" TO "anon";
GRANT ALL ON TABLE "public"."authors" TO "authenticated";
GRANT ALL ON TABLE "public"."authors" TO "service_role";



GRANT ALL ON SEQUENCE "public"."authors_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."authors_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."authors_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."book_authors" TO "anon";
GRANT ALL ON TABLE "public"."book_authors" TO "authenticated";
GRANT ALL ON TABLE "public"."book_authors" TO "service_role";



GRANT ALL ON TABLE "public"."book_copies" TO "anon";
GRANT ALL ON TABLE "public"."book_copies" TO "authenticated";
GRANT ALL ON TABLE "public"."book_copies" TO "service_role";



GRANT ALL ON SEQUENCE "public"."book_copies_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."book_copies_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."book_copies_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."book_genres" TO "anon";
GRANT ALL ON TABLE "public"."book_genres" TO "authenticated";
GRANT ALL ON TABLE "public"."book_genres" TO "service_role";



GRANT ALL ON TABLE "public"."book_series" TO "anon";
GRANT ALL ON TABLE "public"."book_series" TO "authenticated";
GRANT ALL ON TABLE "public"."book_series" TO "service_role";



GRANT ALL ON SEQUENCE "public"."book_series_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."book_series_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."book_series_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."books" TO "anon";
GRANT ALL ON TABLE "public"."books" TO "authenticated";
GRANT ALL ON TABLE "public"."books" TO "service_role";



GRANT ALL ON SEQUENCE "public"."books_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."books_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."books_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."books_view" TO "anon";
GRANT ALL ON TABLE "public"."books_view" TO "authenticated";
GRANT ALL ON TABLE "public"."books_view" TO "service_role";



GRANT ALL ON TABLE "public"."classes" TO "anon";
GRANT ALL ON TABLE "public"."classes" TO "authenticated";
GRANT ALL ON TABLE "public"."classes" TO "service_role";



GRANT ALL ON SEQUENCE "public"."classes_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."classes_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."classes_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."genres" TO "anon";
GRANT ALL ON TABLE "public"."genres" TO "authenticated";
GRANT ALL ON TABLE "public"."genres" TO "service_role";



GRANT ALL ON SEQUENCE "public"."genres_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."genres_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."genres_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."publishers" TO "anon";
GRANT ALL ON TABLE "public"."publishers" TO "authenticated";
GRANT ALL ON TABLE "public"."publishers" TO "service_role";



GRANT ALL ON SEQUENCE "public"."publishers_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."publishers_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."publishers_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."students" TO "anon";
GRANT ALL ON TABLE "public"."students" TO "authenticated";
GRANT ALL ON TABLE "public"."students" TO "service_role";



GRANT ALL ON TABLE "public"."teachers" TO "anon";
GRANT ALL ON TABLE "public"."teachers" TO "authenticated";
GRANT ALL ON TABLE "public"."teachers" TO "service_role";



GRANT ALL ON TABLE "public"."transactions" TO "anon";
GRANT ALL ON TABLE "public"."transactions" TO "authenticated";
GRANT ALL ON TABLE "public"."transactions" TO "service_role";



GRANT ALL ON SEQUENCE "public"."transactions_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."transactions_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."transactions_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."users" TO "anon";
GRANT ALL ON TABLE "public"."users" TO "authenticated";
GRANT ALL ON TABLE "public"."users" TO "service_role";



GRANT ALL ON SEQUENCE "public"."users_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."users_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."users_id_seq" TO "service_role";



GRANT ALL ON TABLE "public"."users_view" TO "anon";
GRANT ALL ON TABLE "public"."users_view" TO "authenticated";
GRANT ALL ON TABLE "public"."users_view" TO "service_role";



GRANT ALL ON TABLE "public"."website_config" TO "anon";
GRANT ALL ON TABLE "public"."website_config" TO "authenticated";
GRANT ALL ON TABLE "public"."website_config" TO "service_role";



GRANT ALL ON SEQUENCE "public"."website_config_id_seq" TO "anon";
GRANT ALL ON SEQUENCE "public"."website_config_id_seq" TO "authenticated";
GRANT ALL ON SEQUENCE "public"."website_config_id_seq" TO "service_role";









ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON SEQUENCES TO "postgres";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON SEQUENCES TO "anon";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON SEQUENCES TO "authenticated";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON SEQUENCES TO "service_role";






ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON FUNCTIONS TO "postgres";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON FUNCTIONS TO "anon";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON FUNCTIONS TO "authenticated";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON FUNCTIONS TO "service_role";






ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON TABLES TO "postgres";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON TABLES TO "anon";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON TABLES TO "authenticated";
ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON TABLES TO "service_role";



































