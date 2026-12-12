"""Server-only, pinned production DB access, private dumps and reviewed migrations."""
from datetime import datetime, timezone
import hashlib
import grp
import json
import os
from pathlib import Path
import re
import subprocess
from release_lib import DIGEST, RELEASE_ID, dotenv_values, json_write, sha256
from production_config import BACKUPS, DATABASE_ENV

APPROVED = {'supabase/migrations/20261204000100_atomic_library_loans.sql':
            '40c2d3407e77c87814244af29d71cecd31e253172f5f65dae7a6380784122402'}
OPERATION = re.compile(r'^[1-9][0-9]*-[1-9][0-9]*$')


class DatabaseFailure(RuntimeError):
    def __init__(self, detail):
        super().__init__('PostgreSQL operation failed; inspect the private production deployment log')
        self.private_detail = detail


def database_environment(path, project_ref):
    path = Path(path)
    info = path.stat()
    if (path.is_symlink() or info.st_uid != 0 or info.st_gid != grp.getgrnam('perpus').gr_gid or
            info.st_mode & 0o027):
        raise ValueError('Production database.env must be root:perpus, private and not group-writable')
    values = dotenv_values(path)
    host, user = values.get('PGHOST', ''), values.get('PGUSER', '')
    direct = host == f'db.{project_ref}.supabase.co' and user == 'postgres'
    pooled = (re.fullmatch(r'[a-z0-9-]+(?:\.[a-z0-9-]+)*\.pooler\.supabase\.com', host)
              and user == f'postgres.{project_ref}')
    if (not re.fullmatch(r'[a-z]{20}', project_ref) or not (direct or pooled) or
            values.get('PGPORT') != '5432' or values.get('PGDATABASE') != 'postgres' or
            values.get('PGSSLMODE') != 'verify-full' or not values.get('PGPASSWORD') or
            not Path(values.get('PGSSLROOTCERT', '')).is_file()):
        raise ValueError('Database connection must pin the production project, session port and verified TLS')
    binaries = Path(values.get('PG_BIN_DIR', ''))
    if not binaries.is_absolute() or any(not (binaries / name).is_file() for name in ('psql', 'pg_dump', 'pg_restore')):
        raise ValueError('Configure an installed PostgreSQL client directory')
    env = {key: value for key, value in os.environ.items() if not key.startswith('PG')}
    for key in ('PGHOST', 'PGPORT', 'PGDATABASE', 'PGUSER', 'PGPASSWORD', 'PGSSLMODE', 'PGSSLROOTCERT'):
        env[key] = values[key]
    env.update(PGCONNECT_TIMEOUT='15', PGAPPNAME='perpus-production-cd')
    return env, binaries


def migration_plan(release, manifest):
    release = Path(release)
    actual = {path.relative_to(release).as_posix(): sha256(path)
              for path in release.glob('supabase/migrations/*.sql')}
    if actual != manifest.get('migrations') or not actual:
        raise ValueError('Packaged migration files do not match the release manifest')
    policy = json.loads((release / 'supabase/migrations/cd-policy.json').read_text())
    if policy.get('format') != 1 or set(policy.get('migrations', {})) != set(actual):
        raise ValueError('Every migration requires an explicit release policy')
    plan = []
    for name, digest in sorted(actual.items()):
        entry = policy['migrations'][name]
        if (APPROVED.get(name) != digest or entry.get('sha256') != digest or
                entry.get('rollbackCompatible') is not True or entry.get('verification') != 'atomic-library-loans-v1'):
            raise ValueError('Migration is not approved by the installed server helper for compatible rollback')
        sql = (release / name).read_text()
        # Only this exact, SHA-256 approved SQL format is supported. Arbitrary SQL is never accepted over SSH.
        match = re.fullmatch(r'\s*--[^\n]*\nBEGIN;\s*(.*?)\s*COMMIT;\s*', sql, re.S)
        if not match:
            raise ValueError('Unsupported migration transaction envelope')
        bodies = re.findall(r'CREATE OR REPLACE FUNCTION public\.(library_borrow|library_return)\(.*?AS \$\$(.*?)\$\$;', sql, re.S)
        if len(bodies) != 2:
            raise ValueError('Missing migration verification bodies')
        plan.append({'path': name, 'sha256': digest, 'body': match[1],
                     'functions': {name: hashlib.md5(body.strip().encode()).hexdigest() for name, body in bodies}})
    return plan


def verification_sql(entry):
    functions = entry['functions']
    checks = []
    for name, signature in [('library_borrow', 'bigint,bigint,bigint,date,text'),
                            ('library_return', 'bigint,bigint,text')]:
        checks.append(f"""EXISTS (SELECT 1 FROM pg_proc p
          WHERE p.oid = to_regprocedure('public.{name}({signature})') AND NOT p.prosecdef
          AND md5(btrim(p.prosrc, E' \\t\\n\\r')) = '{functions[name]}'
          AND has_function_privilege('service_role', p.oid, 'EXECUTE')
          AND NOT has_function_privilege('anon', p.oid, 'EXECUTE')
          AND NOT has_function_privilege('authenticated', p.oid, 'EXECUTE'))""")
    checks += ["""EXISTS (SELECT 1 FROM pg_class c WHERE c.oid = to_regclass('public.library_borrow_requests') AND c.relrowsecurity
                    AND has_table_privilege('service_role', c.oid, 'SELECT') AND has_table_privilege('service_role', c.oid, 'INSERT')
                    AND NOT has_table_privilege('anon', c.oid, 'SELECT,INSERT,UPDATE,DELETE')
                    AND NOT has_table_privilege('authenticated', c.oid, 'SELECT,INSERT,UPDATE,DELETE'))""",
               """EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('public.transactions')
                    AND attname = 'returned_borrow_id' AND atttypid = 'bigint'::regtype AND NOT attisdropped AND NOT attnotnull)""",
               """EXISTS (SELECT 1 FROM pg_index WHERE indexrelid = to_regclass('public.transactions_one_return_per_borrow')
                    AND indrelid = to_regclass('public.transactions') AND indisunique AND indisvalid AND indnkeyatts = 1
                    AND indkey[0] = (SELECT attnum FROM pg_attribute WHERE attrelid = to_regclass('public.transactions') AND attname = 'returned_borrow_id')
                    AND pg_get_expr(indpred, indrelid) = '(returned_borrow_id IS NOT NULL)')""",
               """(SELECT count(*) = 6 FROM pg_attribute a JOIN (VALUES
                    ('actor_id', 'bigint'::regtype), ('idempotency_key', 'text'::regtype),
                    ('request_payload', 'jsonb'::regtype), ('response', 'jsonb'::regtype),
                    ('transaction_id', 'bigint'::regtype), ('created_at', 'timestamptz'::regtype)) expected(name, type)
                    ON a.attname = expected.name AND a.atttypid = expected.type
                    WHERE a.attrelid = to_regclass('public.library_borrow_requests') AND a.attnotnull AND NOT a.attisdropped)"""]
    return ' AND '.join(checks)


def baseline_ready_sql():
    required = {
        'users': ['id', 'is_active', 'role', 'max_borrow', 'is_freezed', 'trust_score'],
        'books': ['id', 'is_test_data', 'available', 'quantity', 'is_one_day_book'],
        'transactions': ['id', 'user_id', 'book_id', 'book_copy_id', 'type', 'status', 'tanggal', 'due_date',
                         'pic_id', 'transaction_location', 'completed_at', 'completed_by_id', 'book_condition', 'is_finished_semester'],
    }
    values = ','.join(f"('{table}','{column}')" for table, columns in required.items() for column in columns)
    return f"""NOT EXISTS (SELECT 1 FROM (VALUES {values}) needed(table_name, column_name)
        WHERE NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('public.' || needed.table_name)
                          AND attname = needed.column_name AND NOT attisdropped))
        AND (SELECT count(*) = 3 FROM pg_enum WHERE enumtypid = to_regtype('public.book_condition_enum')
             AND enumlabel IN ('baik','rusak','hilang'))"""


class Database:
    def __init__(self, project_ref, environment_file=DATABASE_ENV, backup_root=BACKUPS):
        self.env, self.binaries = database_environment(environment_file, project_ref)
        self.backup_root = Path(backup_root)

    def run(self, command, sql=None, readonly=False, timeout=180):
        env = {**self.env, 'PGOPTIONS': '-c lock_timeout=10000 -c statement_timeout=120000' +
               (' -c default_transaction_read_only=on' if readonly else '')}
        result = subprocess.run(command, input=sql, env=env, capture_output=True, text=True, timeout=timeout)
        if result.returncode:
            detail = (result.stderr or result.stdout)[-16000:].replace(self.env.get('PGPASSWORD', '\0'), '[REDACTED]')
            raise DatabaseFailure(detail)
        return result.stdout.strip()

    def query(self, sql, readonly=True):
        return self.run([str(self.binaries / 'psql'), '-X', '--no-password', '-qAt', '-v', 'ON_ERROR_STOP=1'],
                        sql, readonly)

    def backup(self, release_id, operation):
        if not RELEASE_ID.fullmatch(release_id) or not OPERATION.fullmatch(operation):
            raise ValueError('Invalid backup identity')
        if self.backup_root.is_symlink() or not self.backup_root.is_dir() or self.backup_root.stat().st_mode & 0o077:
            raise ValueError('Production backup root must exist with mode 0700 outside the web root')
        server = int(self.query("SELECT current_setting('server_version_num')::int / 10000;"))
        version = subprocess.check_output([str(self.binaries / 'pg_dump'), '--version'], text=True)
        match = re.search(r'(\d+)\.', version)
        if not match or int(match[1]) < server:
            raise ValueError('pg_dump must be at least as new as the production PostgreSQL server')
        folder = self.backup_root / (release_id + '-' + operation)
        if folder.exists():
            receipt = json.loads((folder / 'backup.json').read_text())
            if receipt.get('includesAcl') is not True or sha256(folder / 'public.dump') != receipt['sha256']:
                raise ValueError('Existing backup checksum mismatch')
            return receipt
        folder.mkdir(mode=0o700)
        archive = folder / 'public.dump'
        self.run([str(self.binaries / 'pg_dump'), '--no-password', '--format=custom', '--schema=public',
                  '--no-owner', '--lock-wait-timeout=10000', '--file=' + str(archive)], timeout=600)
        archive.chmod(0o600)
        # Decode the complete archive without executing SQL; --list alone does not read every data block.
        self.run([str(self.binaries / 'pg_restore'), '--exit-on-error', '--file=' + os.devnull, str(archive)], timeout=600)
        receipt = {'scope': 'public schema including data', 'sha256': sha256(archive),
                   'archiveReadable': True, 'includesAcl': True, 'serverMajor': server,
                   'createdAt': datetime.now(timezone.utc).isoformat()}
        json_write(folder / 'backup.json', receipt)
        return receipt

    def migrate(self, release, manifest, mode):
        if mode not in ('verify', 'apply') or not RELEASE_ID.fullmatch(manifest.get('releaseId', '')):
            raise ValueError('Choose migration mode verify or apply with a valid release ID')
        plan = migration_plan(release, manifest)
        if self.query('SELECT ' + baseline_ready_sql() + ';') != 't':
            raise ValueError('Production schema baseline is incompatible; review missing columns/types before migration')
        ledger = self.query("SELECT to_regclass('public.perpus_cd_migrations') IS NOT NULL;") == 't'
        existing = json.loads(self.query("SELECT coalesce(json_object_agg(path, sha256), '{}'::json) FROM public.perpus_cd_migrations;")) if ledger else {}
        for path, digest in existing.items():
            if APPROVED.get(path) != digest:
                raise ValueError('Production migration ledger contains an unknown or modified migration')
        results = []
        for entry in plan:
            ready = self.query('SELECT ' + verification_sql(entry) + ';') == 't'
            if mode == 'verify' and not ready:
                raise ValueError('Production schema is not ready; reviewed migration application is required')
            results.append({'path': entry['path'], 'sha256': entry['sha256'],
                            'state': 'verified' if ready else 'applied'})
        if mode == 'verify':
            return results
        sql = """BEGIN;
SELECT pg_advisory_xact_lock(734109251);
CREATE TABLE IF NOT EXISTS public.perpus_cd_migrations (
    path text PRIMARY KEY, sha256 text NOT NULL, release_id text NOT NULL, applied_at timestamptz NOT NULL DEFAULT now());
ALTER TABLE public.perpus_cd_migrations ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.perpus_cd_migrations FROM PUBLIC, anon, authenticated;
"""
        for entry, result in zip(plan, results):
            # Re-check inside the same lock/transaction to make retries and concurrent adoption safe.
            path, digest = entry['path'], entry['sha256']
            sql += f"""DO $cd$ BEGIN
IF EXISTS (SELECT 1 FROM public.perpus_cd_migrations WHERE path = '{path}' AND sha256 <> '{digest}')
THEN RAISE EXCEPTION 'Migration checksum changed'; END IF;
END $cd$;
"""
            if result['state'] == 'applied':
                sql += entry['body'] + '\n'
            sql += f"""DO $cd$ BEGIN
IF NOT ({verification_sql(entry)}) THEN RAISE EXCEPTION 'Migration postconditions failed'; END IF;
END $cd$;
INSERT INTO public.perpus_cd_migrations(path, sha256, release_id)
VALUES ('{path}', '{digest}', '{manifest['releaseId']}') ON CONFLICT(path) DO NOTHING;
"""
        self.query(sql + "NOTIFY pgrst, 'reload schema';\nCOMMIT;", readonly=False)
        return results
