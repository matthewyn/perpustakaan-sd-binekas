"""Administrator-invoked private snapshot; not exposed by the restricted SSH key."""
import argparse
import json
from production_config import PROD_ROOT, check_production_environment
from production_db import Database

if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--project-ref', required=True)
    parser.add_argument('--release-id', required=True)
    parser.add_argument('--operation', required=True)
    args = parser.parse_args()
    check_production_environment(PROD_ROOT / 'shared/.env', args.project_ref)
    result = Database(args.project_ref).backup(args.release_id, args.operation)
    print(json.dumps(result))
