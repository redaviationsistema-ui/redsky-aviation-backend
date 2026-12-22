#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."

if [[ ! -f .env.integration ]]; then
    echo 'Blocked: local .env.integration is missing.' >&2
    exit 2
fi
set -a
# This file is created locally, ignored by Git, and contains synthetic settings only.
source .env.integration
set +a
# Keep the local synthetic APP_KEY and service settings while enforcing test mode.
export APP_ENV=testing
export APP_DEBUG=false
export CACHE_STORE=array
export SESSION_DRIVER=array
export BROADCAST_CONNECTION=null
export MAIL_MAILER=array
export QUEUE_CONNECTION=sync
export FILESYSTEM_DISK=local
export CHARTER_PAYMENT_WRITES_ENABLED=true
export DB_CONNECTION=pgsql
export DB_HOST=127.0.0.1
export DB_PORT=55433
export DB_DATABASE=skygroup_a1_charter_test_fresh
export DB_USERNAME=skygroup_a1_test
export DB_PERSISTENT=false
export DB_URL=
export DATABASE_URL=
export EMPTY_LEG_CONCURRENCY_DATABASE=skygroup_a1_charter_test_fresh
export EMPTY_LEG_CONCURRENCY_TCP_A1=1
export EMPTY_LEG_CONCURRENCY_TEST=1

expected_identity='skygroup_a1_charter_test_fresh|skygroup_a1_test|127.0.0.1|55433|/Users/kevindj/Library/Application Support/UBERAVIONES/postgresql-a1-55433/data'
read_identity() {
    psql -X -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh -Atc \
        "select current_database()||'|'||current_user||'|'||host(inet_server_addr())||'|'||inet_server_port()||'|'||(select setting from pg_settings where name='data_directory')"
}
read_ledger() {
    psql -X -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh -Atc \
        "select md5(coalesce(string_agg(migration||':'||batch::text,',' order by migration),'')) from migrations"
}
read_schema_fingerprint() {
    psql -X -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh -Atc \
        "select md5((select coalesce(string_agg(table_name||'.'||column_name||':'||data_type,',' order by table_name,column_name),'') from information_schema.columns where table_schema='public') || (select coalesce(string_agg(indexname||':'||indexdef,',' order by indexname),'') from pg_indexes where schemaname='public') || (select coalesce(string_agg(conname||':'||pg_get_constraintdef(oid),',' order by conname),'') from pg_constraint where connamespace=current_schema()::regnamespace) || (select coalesce(string_agg(tgname||':'||tgenabled::text,',' order by tgname),'') from pg_trigger where not tgisinternal))"
}
read_data_counts() {
    psql -X -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh -Atc \
        "select json_build_object('users',(select count(*) from users),'providers',(select count(*) from providers),'reservations',(select count(*) from reservations),'payments',(select count(*) from payments),'reservation_contracts',(select count(*) from reservation_contracts),'charter_payment_operations',(select count(*) from charter_payment_operations),'charter_payment_exceptions',(select count(*) from charter_payment_exceptions),'charter_refunds',(select count(*) from charter_refunds),'manual_receipts',(select count(*) from charter_manual_payment_receipts),'empty_leg_bookings',(select count(*) from empty_leg_bookings),'empty_leg_passengers',(select count(*) from empty_leg_passengers),'empty_leg_attempts',(select count(*) from empty_leg_payment_attempts),'empty_leg_refunds',(select count(*) from empty_leg_refunds),'empty_leg_financial_exceptions',(select count(*) from empty_leg_financial_exceptions),'empty_leg_contract_templates',(select count(*) from empty_leg_contract_templates),'empty_leg_contracts',(select count(*) from empty_leg_contracts),'empty_leg_contract_documents',(select count(*) from empty_leg_contract_documents),'empty_leg_contract_events',(select count(*) from empty_leg_contract_events),'audit_logs',(select count(*) from audit_logs))::text"
}
read_rows_fingerprint() {
    pg_dump -h 127.0.0.1 -p 55433 -U skygroup_a1_test -d skygroup_a1_charter_test_fresh --data-only --no-owner --no-privileges \
        | sed -e '/^SELECT pg_catalog.setval/d' -e '/^\\restrict /d' -e '/^\\unrestrict /d' \
        | shasum -a 256 | awk '{print $1}'
}

identity_before="$(read_identity)" || { echo 'Blocked: A1 PostgreSQL is unavailable.' >&2; exit 2; }
if [[ "$identity_before" != "$expected_identity" ]]; then
    echo 'Blocked: A1 PostgreSQL identity mismatch.' >&2
    exit 3
fi
ledger_before="$(read_ledger)"
schema_before="$(read_schema_fingerprint)"
data_before="$(read_data_counts)"
rows_before="$(read_rows_fingerprint)"

db_password="$(awk -F: '$1=="127.0.0.1" && $2=="55433" && $3=="skygroup_a1_charter_test_fresh" && $4=="skygroup_a1_test" {print $5; exit}' "$HOME/.pgpass")"
if [[ -z "$db_password" ]]; then
    echo 'Blocked: exact A1 entry is missing from ~/.pgpass.' >&2
    exit 4
fi
export DB_PASSWORD="$db_password"
unset db_password

set +e
vendor/bin/phpunit --configuration=phpunit.a1-prepared.xml "$@"
phpunit_status=$?
set -e

identity_after="$(read_identity)" || { echo 'Error: A1 PostgreSQL identity could not be rechecked.' >&2; exit 5; }
ledger_after="$(read_ledger)"
schema_after="$(read_schema_fingerprint)"
data_after="$(read_data_counts)"
rows_after="$(read_rows_fingerprint)"
if [[ "$identity_after" != "$identity_before" || "$ledger_after" != "$ledger_before" || "$schema_after" != "$schema_before" || "$data_after" != "$data_before" || "$rows_after" != "$rows_before" ]]; then
    echo 'Error: A1 target identity, migration ledger, schema, or table rows changed during prepared-schema tests.' >&2
    echo "identity: $identity_before -> $identity_after" >&2
    echo "migration ledger: $ledger_before -> $ledger_after" >&2
    echo "schema fingerprint: $schema_before -> $schema_after" >&2
    echo "tracked row counts: $data_before -> $data_after" >&2
    echo "all-row fingerprint: $rows_before -> $rows_after" >&2
    exit 6
fi

exit "$phpunit_status"
