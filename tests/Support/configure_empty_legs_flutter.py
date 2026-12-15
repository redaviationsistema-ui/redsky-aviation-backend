#!/usr/bin/env python3
"""Select one private synthetic fixture for the real Flutter integration tests."""
import argparse
import json
import os
import pathlib
import tempfile

root = pathlib.Path(__file__).resolve().parents[2]
private = (root / 'storage/app/private').resolve()
parser = argparse.ArgumentParser()
parser.add_argument('--scenario', required=True, choices=('listing', 'bookings', '8a3-ttl'))
parser.add_argument('--manifest', required=True, type=pathlib.Path)
args = parser.parse_args()
if os.getenv('APP_ENV') != 'testing' or os.getenv('DB_CONNECTION') != 'pgsql' \
        or os.getenv('DB_HOST') != '127.0.0.1' or os.getenv('DB_PORT') != '5432' \
        or os.getenv('DB_DATABASE') not in ('empty_legs_8a_tests', 'empty_legs_8a1_profile') \
        or os.getenv('DB_USERNAME') != 'sky_legs_7a_local' \
        or os.getenv('PGOPTIONS') != '-c timezone=UTC' \
        or os.getenv('DATABASE_URL') or os.getenv('DB_URL'):
    raise SystemExit('refusing non-local Flutter fixture configuration')
manifest_path = args.manifest.resolve()
if not manifest_path.is_relative_to(private) or manifest_path.stat().st_mode & 0o077:
    raise SystemExit('refusing non-private fixture manifest')
manifest = json.loads(manifest_path.read_text())
if manifest.get('scenario') != args.scenario or manifest.get('environment') != 'testing' \
        or manifest.get('database') != os.getenv('DB_DATABASE') or manifest.get('synthetic_only') is not True:
    raise SystemExit('fixture does not match the requested local scenario')
if (args.scenario == '8a3-ttl' and manifest.get('database') != 'empty_legs_8a1_profile') \
        or (args.scenario != '8a3-ttl' and manifest.get('database') != 'empty_legs_8a_tests'):
    raise SystemExit('fixture is on an unexpected local database')
accounts = {(row.get('role'), row.get('label')): row for row in manifest.get('accounts', [])}
client_a, client_b = accounts.get(('client', 'A')), accounts.get(('client', 'B'))
if not client_a or not client_b or not client_a.get('password') or client_a['password'] != client_b.get('password'):
    raise SystemExit('fixture must include two clients with the shared synthetic password')
config_path = private / 'empty-legs-8a1-local-driver-config.json'
defines_path = private / 'empty-legs-8a1-flutter-defines.json'
for path in (config_path, defines_path):
    if not path.is_file() or path.stat().st_mode & 0o077:
        raise SystemExit('local driver config and Flutter defines must remain private (0600)')
config = json.loads(config_path.read_text())
if len(config.get('driver_key', '')) < 32 or config.get('api_base') != 'http://127.0.0.1:8765/api/v1':
    raise SystemExit('invalid local driver config')
defines = json.loads(defines_path.read_text())
defines.update({
    'API_BASE_URL': config['api_base'],
    'ALLOW_HTTP_API': 'true',
    'EMPTY_LEGS_LOCAL_DRIVER': 'http://127.0.0.1:8791',
    'EMPTY_LEGS_LOCAL_DRIVER_KEY': config['driver_key'],
    'EMPTY_LEGS_LOCAL_EMAIL': client_a['email'],
    'EMPTY_LEGS_LOCAL_USER_ID': str(client_a['user_id']),
    'EMPTY_LEGS_LOCAL_SECOND_EMAIL': client_b['email'],
    'EMPTY_LEGS_LOCAL_PASSWORD': client_a['password'],
    'EMPTY_LEG_LOCAL_TRACE': 'true',
    'EMPTY_LEG_LOCAL_RUN_ID': manifest['batch'],
        'EMPTY_LEGS_LOCAL_LEG_ID': str(manifest['empty_leg_id']),
        'EMPTY_LEGS_LOCAL_SCENARIO': args.scenario,
})
config['fixture_file'] = str(manifest_path)

def atomic_private_write(path: pathlib.Path, value: dict) -> None:
    descriptor, temporary = tempfile.mkstemp(prefix='.empty-legs-8a1-', dir=private)
    try:
        os.fchmod(descriptor, 0o600)
        with os.fdopen(descriptor, 'w') as handle:
            handle.write(json.dumps(value, indent=2) + '\n')
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, path)
        os.chmod(path, 0o600)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)

atomic_private_write(config_path, config)
atomic_private_write(defines_path, defines)
print(f"Configured private {args.scenario} fixture for Flutter; leg ID {manifest['empty_leg_id']}.")
