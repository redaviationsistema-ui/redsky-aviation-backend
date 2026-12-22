#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."

if [[ ! -f .env.integration ]]; then
    echo 'A1 fixture runner is blocked: local .env.integration is missing.' >&2
    exit 2
fi
set -a
# Use the authorized local synthetic key/settings, never the normal .env values.
source .env.integration
set +a

if [[ ! -f "$HOME/.pgpass" ]]; then
    echo 'A1 fixture runner is blocked: ~/.pgpass is missing.' >&2
    exit 2
fi
db_password="$(awk -F: '$1=="127.0.0.1" && $2=="55433" && $3=="skygroup_a1_charter_test_fresh" && $4=="skygroup_a1_test" {print $5; exit}' "$HOME/.pgpass")"
if [[ -z "$db_password" ]]; then
    echo 'A1 fixture runner is blocked: exact A1 ~/.pgpass entry is missing.' >&2
    exit 2
fi

export APP_ENV=testing
export APP_DEBUG=false
export APP_URL=http://127.0.0.1:8000
export DB_CONNECTION=pgsql
export DB_HOST=127.0.0.1
export DB_PORT=55433
export DB_DATABASE=skygroup_a1_charter_test_fresh
export DB_USERNAME=skygroup_a1_test
export DB_PASSWORD="$db_password"
export DB_URL=
export DATABASE_URL=
export DB_SSLMODE=disable
export QUEUE_CONNECTION=sync
export MAIL_MAILER=log
export EMPTY_LEG_A1_FIXTURES=1
export STRIPE_SECRET_KEY=sk_test_a1fixtureonly
export STRIPE_PUBLISHABLE_KEY=pk_test_a1fixtureonly
export STRIPE_WEBHOOK_SECRET=whsec_a1fixtureonly
unset db_password

php artisan skygroup:empty-legs-a1-fixtures "$@"
