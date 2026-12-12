"""Administrator-only production layout setup; never runs in Actions."""
from bootstrap_qa import main as bootstrap
from production_config import PROD_ROOT, PROD_HELPERS, check_production_environment

if __name__ == '__main__':
    bootstrap(root=PROD_ROOT, install_root=PROD_HELPERS,
              environment_check=check_production_environment,
              helper_files=['release_lib.py', 'qa_deploy.py', 'production_config.py',
                            'production_db.py', 'prod_deploy.py'],
              project_option='--production-project-ref')
