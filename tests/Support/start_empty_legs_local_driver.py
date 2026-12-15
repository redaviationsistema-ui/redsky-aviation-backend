#!/usr/bin/env python3
"""Start the restricted loopback integration coordinator from its private manifest config."""
import json, os, pathlib

root = pathlib.Path(__file__).resolve().parents[2]
private = (root / 'storage/app/private').resolve()
config_path = private / 'empty-legs-8a1-local-driver-config.json'
if os.getenv('APP_ENV') != 'testing' or os.getenv('DB_CONNECTION') != 'pgsql' \
        or os.getenv('DB_HOST') != '127.0.0.1' or os.getenv('DB_PORT') != '5432' \
        or os.getenv('DB_DATABASE') not in ('empty_legs_8a_tests', 'empty_legs_8a1_profile') \
        or os.getenv('DB_USERNAME') != 'sky_legs_7a_local' \
        or os.getenv('PGOPTIONS') != '-c timezone=UTC' \
        or os.getenv('DATABASE_URL') or os.getenv('DB_URL'):
    raise SystemExit('refusing non-local Laravel test environment')
if config_path.stat().st_mode & 0o077:
    raise SystemExit('driver config must be private (mode 0600)')
config = json.loads(config_path.read_text())
manifest_path = pathlib.Path(config['fixture_file']).resolve()
if not manifest_path.is_relative_to(private) or manifest_path.stat().st_mode & 0o077:
    raise SystemExit('refusing non-private fixture manifest')
manifest = json.loads(manifest_path.read_text())
if os.getenv('DB_DATABASE') != manifest.get('database') or manifest.get('database') not in ('empty_legs_8a_tests', 'empty_legs_8a1_profile') or manifest.get('environment') != 'testing' \
        or manifest.get('synthetic_only') is not True or config.get('api_base') != 'http://127.0.0.1:8765/api/v1' \
        or len(config.get('driver_key', '')) < 32:
    raise SystemExit('refusing invalid driver fixture configuration')
if (manifest.get('scenario') == '8a3-ttl' and manifest.get('database') != 'empty_legs_8a1_profile') \
        or (manifest.get('scenario') != '8a3-ttl' and manifest.get('database') != 'empty_legs_8a_tests'):
    raise SystemExit('refusing fixture on an unexpected database')
env = os.environ.copy()
env.update({'EMPTY_LEG_LOCAL_DRIVER_KEY': config['driver_key'],
            'EMPTY_LEG_LOCAL_FIXTURE_FILE': str(manifest_path),
            'EMPTY_LEG_LOCAL_API_BASE': config['api_base']})
os.chdir(root)
os.execvpe('php', ['php', '-S', '127.0.0.1:8791', 'tests/Support/empty_legs_local_driver.php'], env)
