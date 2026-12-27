#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."

container='uber-aviones-kevin-testing'
secret_file='/tmp/uber-aviones-kevin-pg.6PrNln/password'
target_db='uber_aviones_kevin_test'
target_user='kevin_test'
target_port='55439'

command -v docker >/dev/null || { echo 'Docker CLI unavailable.' >&2; exit 2; }
[[ -r "$secret_file" ]] || { echo 'Kevin local PostgreSQL password file unavailable.' >&2; exit 2; }
[[ "$(docker inspect --format '{{.State.Running}}' "$container" 2>/dev/null)" == 'true' ]] || { echo 'Expected disposable Docker container is not running.' >&2; exit 2; }
[[ "$(docker port "$container" 5432/tcp)" == '127.0.0.1:55439' ]] || { echo 'Container port mapping does not match the authorized loopback target.' >&2; exit 2; }
[[ "$(docker inspect --format '{{index .Config.Labels "codex.owner"}}|{{index .Config.Labels "codex.purpose"}}|{{index .Config.Labels "codex.disposable"}}' "$container")" == 'kevindj|empty-legs-contract-validation|true' ]] || { echo 'Container authorization labels do not match.' >&2; exit 2; }

password="$(cat "$secret_file")"
export PGPASSWORD="$password"
export APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$target_port" DB_DATABASE="$target_db"
export DB_USERNAME="$target_user" DB_PASSWORD="$password" DB_URL='' DATABASE_URL='' DB_SSLMODE=disable KEVIN_PGSQL_ISOLATED=1
export EMPTY_LEG_DOCUSIGN_TEST_ENABLED=false EMPTY_LEG_DOCUSIGN_LIVE_ENABLED=false EMPTY_LEG_LIVE_PAYMENTS_ENABLED=false
export EMPTY_LEG_CONCURRENCY_TEST=1
export STRIPE_SECRET_KEY='' STRIPE_PUBLISHABLE_KEY='' STRIPE_WEBHOOK_SECRET=''
export STRIPE_TEST_SECRET_KEY='' STRIPE_TEST_PUBLISHABLE_KEY='' STRIPE_TEST_WEBHOOK_SECRET=''
export DOCUSIGN_INTEGRATION_KEY='' DOCUSIGN_USER_ID='' DOCUSIGN_ACCOUNT_ID='' DOCUSIGN_PRIVATE_KEY=''
unset A1_PGSQL_ISOLATED A1_PGSQL_PREPARED_SCHEMA PHASE_G_PGSQL_ISOLATED EMPTY_LEG_CONCURRENCY_ISOLATED

identity="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -AtF '|' -c "select current_database(),current_user,inet_server_port(),current_setting('data_directory'),current_setting('server_version_num')")"
[[ "$identity" == 'uber_aviones_kevin_test|kevin_test|5432|/var/lib/postgresql/data|170012' ]] || { echo 'SQL identity check failed.' >&2; exit 3; }

echo 'Kevin disposable PostgreSQL identity verified.'
exec php -d "memory_limit=${PHPUNIT_MEMORY_LIMIT:-512M}" vendor/bin/phpunit --configuration=phpunit.kevin-pgsql.xml "$@"
