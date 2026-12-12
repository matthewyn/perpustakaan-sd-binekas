"""Fixed production target. The restricted QA command cannot select this root."""
from pathlib import Path
import re
from release_lib import dotenv_values

PROD_ROOT = Path('/var/www/perpustakaan-sd-binekas')
PROD_ORIGIN = 'https://perpus.sekolahbinekas.sch.id'
PROD_HELPERS = Path('/usr/local/lib/perpus-production')
DATABASE_ENV = Path('/etc/perpus-production/database.env')
BACKUPS = Path('/var/backups/perpus-production')
SERVICE = 'perpus-production-php'


def check_production_environment(path, project_ref):
    if not re.fullmatch(r'[a-z]{20}', project_ref):
        raise ValueError('Invalid production project reference')
    values = dotenv_values(path)
    if (values.get('APP_ENV') != 'production' or values.get('CI_ENVIRONMENT') != 'production' or
            values.get('CI_BASE_URL', '').rstrip('/') != PROD_ORIGIN or
            values.get('SUPABASE_URL', '').rstrip('/') != f'https://{project_ref}.supabase.co'):
        raise ValueError('Server configuration is not the expected production application/backend')
    return values
