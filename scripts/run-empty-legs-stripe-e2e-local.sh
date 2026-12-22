#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

read -r -s -p 'Stripe test publishable key (pk_test_…): ' STRIPE_PUBLISHABLE_KEY
printf '\n'
read -r -s -p 'Stripe test secret key (sk_test_…): ' STRIPE_SECRET_KEY
printf '\n'
[[ "$STRIPE_PUBLISHABLE_KEY" =~ ^pk_test_[A-Za-z0-9]+$ ]] || { echo 'Publishable key must be a test key.' >&2; exit 2; }
[[ "$STRIPE_SECRET_KEY" =~ ^sk_test_[A-Za-z0-9]+$ ]] || { echo 'Secret key must be a test key.' >&2; exit 2; }

read -r -s -p 'Isolated PostgreSQL test password: ' DB_PASSWORD
printf '\n'
export PGPASSWORD="$DB_PASSWORD"
IDENTITY="$(psql -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh -Atc \
  "select current_database() || '|' || current_user || '|' || host(inet_server_addr()) || '|' || inet_server_port() || '|' || current_setting('data_directory') || '|' || current_setting('transaction_isolation')")"
EXPECTED='skygroup_a1_charter_test_fresh|skygroup_a1_test|127.0.0.1|55433|/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data|read committed'
[[ "$IDENTITY" == "$EXPECTED" ]] || { echo 'PostgreSQL identity mismatch; refusing to start.' >&2; exit 3; }
echo 'PostgreSQL isolated target verified.'

export APP_ENV=testing
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55433
export DB_DATABASE=skygroup_a1_charter_test_fresh DB_USERNAME=skygroup_a1_test DB_PASSWORD
export DB_URL= DATABASE_URL=
export EMPTY_LEG_BOOKINGS_ENABLED=true EMPTY_LEG_PAYMENTS_ENABLED=true
export EMPTY_LEG_LIVE_PAYMENTS_ENABLED=false EMPTY_LEG_BALANCE_DUE_DAYS=3
export STRIPE_PUBLISHABLE_KEY STRIPE_SECRET_KEY
export STRIPE_API_KEY="$STRIPE_SECRET_KEY"
export A1_PGSQL_ISOLATED=1
export APP_DEBUG=false

# Stripe CLI creates this signing secret for its local forwarding session.
export STRIPE_WEBHOOK_SECRET="$(stripe listen --print-secret)"
[[ "$STRIPE_WEBHOOK_SECRET" == whsec_* ]] || { echo 'Stripe CLI did not return a webhook signing secret.' >&2; exit 4; }

echo 'Starting Laravel on 0.0.0.0:8000; webhook: /api/v1/webhooks/stripe'
php artisan tinker --execute='if (!str_starts_with((string)config("services.stripe.secret"), "sk_test_") || !str_starts_with((string)config("services.stripe.publishable"), "pk_test_") || !str_starts_with((string)config("services.stripe.webhook_secret"), "whsec_") || config("empty_legs.payments_enabled") !== true || config("empty_legs.live_payments_enabled") !== false) { fwrite(STDERR, "Effective local Stripe configuration failed validation.\n"); exit(6); } echo "Effective Stripe config verified: test mode, webhook configured, live disabled.\n";'
php artisan serve --host=0.0.0.0 --port=8000 &
LARAVEL_PID=$!
cleanup() {
  kill "$LARAVEL_PID" 2>/dev/null || true
  wait "$LARAVEL_PID" 2>/dev/null || true
}
trap cleanup EXIT INT TERM

for _ in {1..40}; do
  if curl -fsS http://127.0.0.1:8000/up >/dev/null; then break; fi
  sleep 0.25
done
curl -fsS http://127.0.0.1:8000/up >/dev/null || { echo 'Laravel did not become ready.' >&2; exit 5; }

echo 'Forwarding Stripe test webhooks to local Laravel.'
stripe listen --forward-to http://127.0.0.1:8000/api/v1/webhooks/stripe
