"""Real PostgreSQL regression in a disposable local cluster, never Supabase."""
import argparse
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tempfile

REPO = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(REPO / 'scripts/cd'))
from production_db import Database, DatabaseFailure, migration_plan
from release_lib import sha256


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--pg-bin-dir', default=os.environ.get('CD_PG_BIN_DIR'))
    args = parser.parse_args()
    binaries = Path(args.pg_bin_dir) if args.pg_bin_dir else Path(shutil.which('psql') or '').parent
    if any(not (binaries / name).is_file() for name in ('initdb', 'pg_ctl', 'psql', 'pg_dump', 'pg_restore')):
        raise ValueError('Install local PostgreSQL tools or set CD_PG_BIN_DIR; no remote DB is permitted')
    with tempfile.TemporaryDirectory(prefix='perpus-cd-db-', dir='/tmp') as temporary:
        root = Path(temporary)
        data = root / 'data'
        subprocess.run([str(binaries / 'initdb'), '-D', str(data), '-A', 'trust', '-U', 'postgres', '--no-locale', '-E', 'UTF8'],
                       check=True, capture_output=True)
        with socket.socket() as port_probe:
            port_probe.bind(('127.0.0.1', 0))
            port = port_probe.getsockname()[1]
        # All libpq variables are constructed here; ignored .env files and cloud credentials are never loaded.
        environment = {key: value for key, value in os.environ.items() if not key.startswith('PG')}
        environment.update(PGHOST=str(root), PGPORT=str(port), PGUSER='postgres', PGDATABASE='postgres', PGSSLMODE='disable')
        database = Database.__new__(Database)
        database.env, database.binaries = environment, binaries
        database.backup_root = root / 'backups'
        database.backup_root.mkdir(mode=0o700)
        started = False
        try:
            subprocess.run([str(binaries / 'pg_ctl'), '-D', str(data), '-l', str(root / 'server.log'),
                            '-o', f'-h 127.0.0.1 -p {port} -k {root}', '-w', 'start'], check=True, capture_output=True)
            started = True
            database.query('CREATE ROLE anon; CREATE ROLE authenticated; CREATE ROLE service_role BYPASSRLS;', readonly=False)
            for name in ('source', 'restored', 'after_restore', 'failed_migration'):
                database.query('CREATE DATABASE ' + name + ';', readonly=False)
            baseline = '''CREATE EXTENSION pg_trgm WITH SCHEMA public;
CREATE TYPE public.book_condition_enum AS ENUM ('baik','rusak','hilang');
CREATE TABLE public.users(id bigint PRIMARY KEY, name text, is_active boolean DEFAULT true, role text DEFAULT 'siswa',
    max_borrow int DEFAULT 3, is_freezed boolean DEFAULT false, trust_score numeric DEFAULT 0);
CREATE TABLE public.books(id bigint PRIMARY KEY, name text, is_test_data boolean DEFAULT false,
    available int DEFAULT 1, quantity int DEFAULT 1, is_one_day_book boolean DEFAULT false);
CREATE TABLE public.transactions(id bigint PRIMARY KEY, user_id bigint, book_id bigint, book_copy_id bigint,
    type text, status text, tanggal date, due_date date, pic_id bigint, transaction_location text,
    completed_at timestamptz, completed_by_id bigint, book_condition public.book_condition_enum,
    is_finished_semester boolean DEFAULT false);
CREATE INDEX book_names_trgm ON public.books USING gin(name gin_trgm_ops);
INSERT INTO public.users(id,name) VALUES (1, 'local sentinel user');
INSERT INTO public.books(id,name) VALUES (1, 'local sentinel book');
INSERT INTO public.transactions(id,user_id) VALUES (1, 1);'''
            database.env['PGDATABASE'] = 'source'
            database.query(baseline, readonly=False)
            migration = REPO / 'supabase/migrations/20261204000100_atomic_library_loans.sql'
            release_id = 'a' * 40 + '-100-1'
            manifest = {'releaseId': release_id, 'migrations': {migration.relative_to(REPO).as_posix(): sha256(migration)}}
            migration_plan(REPO, manifest)
            try:
                database.migrate(REPO, manifest, 'verify')
            except ValueError:
                pass
            else:
                raise AssertionError('Missing migration must fail verify mode')
            assert database.query("SELECT to_regclass('public.perpus_cd_migrations') IS NULL;") == 't'

            backup = database.backup(release_id, '1000-1')
            assert backup['archiveReadable'] is True
            archive = database.backup_root / (release_id + '-1000-1') / 'public.dump'
            def restore(target, archive):
                database.env['PGDATABASE'] = target
                database.query('CREATE EXTENSION pg_trgm WITH SCHEMA public;', readonly=False)
                # Target public already contains its required extension. Keep it, restore all other entries including ACLs.
                listing = database.run([str(binaries / 'pg_restore'), '--list', str(archive)])
                selected = root / (target + '.list')
                selected.write_text('\n'.join(line for line in listing.splitlines() if ' SCHEMA - public ' not in line) + '\n')
                database.run([str(binaries / 'pg_restore'), '--exit-on-error', '--no-owner', '--use-list=' + str(selected),
                              '--dbname=' + target, str(archive)], readonly=False)
            restore('restored', archive)
            database.env['PGDATABASE'] = 'restored'
            assert database.query('SELECT name FROM public.books WHERE id = 1;') == 'local sentinel book'
            assert database.query('SELECT count(*) FROM public.transactions;') == '1'
            database.env['PGDATABASE'] = 'source'
            results = database.migrate(REPO, manifest, 'apply')
            assert results[0]['state'] == 'applied'
            assert database.migrate(REPO, manifest, 'verify')[0]['state'] == 'verified'
            database.migrate(REPO, manifest, 'apply')
            assert database.query('SELECT count(*) FROM public.perpus_cd_migrations;') == '1'
            assert database.query('SELECT count(*) FROM public.transactions;') == '1'
            database.backup(release_id, '1000-2')
            restore('after_restore', database.backup_root / (release_id + '-1000-2') / 'public.dump')
            assert database.migrate(REPO, manifest, 'verify')[0]['state'] == 'verified'
            assert database.query("SELECT has_function_privilege('anon', 'public.library_return(bigint,bigint,text)', 'EXECUTE');") == 'f'
            database.env['PGDATABASE'] = 'source'
            try:
                database.query("UPDATE public.books SET name = 'must not change';")
            except DatabaseFailure:
                pass
            else:
                raise AssertionError('Read-only libpq query accepted a mutation')
            assert database.query('SELECT name FROM public.books WHERE id = 1;') == 'local sentinel book'

            # Drift must be detected even if a ledger row still claims the approved checksum.
            database.query("CREATE OR REPLACE FUNCTION public.library_return(p_actor_id bigint,p_loan_id bigint,p_condition text DEFAULT 'baik') RETURNS jsonb LANGUAGE plpgsql AS $$BEGIN RETURN '{}'::jsonb; END;$$;", readonly=False)
            try:
                database.migrate(REPO, manifest, 'verify')
            except ValueError:
                pass
            else:
                raise AssertionError('Function drift escaped migration verification')
            database.migrate(REPO, manifest, 'apply')
            database.migrate(REPO, manifest, 'verify')
            database.query('ALTER TABLE public.users RENAME is_active TO is_active_old;', readonly=False)
            for mode in ('verify', 'apply'):
                try:
                    database.migrate(REPO, manifest, mode)
                except ValueError:
                    pass
                else:
                    raise AssertionError('Incompatible schema baseline must stop deployment')
            database.query('ALTER TABLE public.users RENAME is_active_old TO is_active;', readonly=False)

            database.env['PGDATABASE'] = 'failed_migration'
            database.query(baseline + '''
CREATE TABLE public.perpus_cd_migrations(path text PRIMARY KEY, sha256 text NOT NULL, release_id text NOT NULL);
CREATE FUNCTION public.reject_cd_ledger() RETURNS trigger LANGUAGE plpgsql AS $$BEGIN RAISE EXCEPTION 'injected ledger failure'; END;$$;
CREATE TRIGGER reject_cd_ledger BEFORE INSERT ON public.perpus_cd_migrations FOR EACH ROW EXECUTE FUNCTION public.reject_cd_ledger();''', readonly=False)
            try:
                database.migrate(REPO, manifest, 'apply')
            except DatabaseFailure:
                pass
            else:
                raise AssertionError('Injected ledger failure must abort the transaction')
            assert database.query("SELECT to_regclass('public.library_borrow_requests') IS NULL;") == 't'
            assert database.query("SELECT count(*) FROM pg_attribute WHERE attrelid = 'public.transactions'::regclass AND attname = 'returned_borrow_id';") == '0'
            assert database.query('SELECT count(*) FROM public.transactions;') == '1'
            result = {'passed': True, 'isolatedLocalCluster': True, 'cloudDatabaseAccessed': False,
                      'verified': ['verify mode refuses missing SQL without writes', 'private real pg_dump archive',
                                   'restore to separate databases preserves data, extensions and function ACLs', 'approved migration and idempotent adoption',
                                   'read-only sessions reject writes', 'function/baseline drift detection and canonical repair',
                                   'DDL and ledger roll back together on injected failure']}
            output = REPO / 'build/cd-database'
            output.mkdir(parents=True, exist_ok=True)
            (output / 'rehearsal.json').write_text(json.dumps(result, indent=2) + '\n')
            print(json.dumps(result))
        finally:
            if started:
                subprocess.run([str(binaries / 'pg_ctl'), '-D', str(data), '-m', 'immediate', '-w', 'stop'], capture_output=True, check=True)


if __name__ == '__main__':
    try:
        main()
    except subprocess.CalledProcessError as error:
        print((error.stderr or b'').decode(errors='replace') if isinstance(error.stderr, bytes) else error.stderr, file=sys.stderr)
        raise
    except DatabaseFailure as error:
        print(error.private_detail, file=sys.stderr)  # Only this disposable, synthetic local cluster.
        raise
