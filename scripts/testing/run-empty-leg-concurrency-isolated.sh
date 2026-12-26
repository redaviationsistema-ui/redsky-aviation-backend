#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."

: "${EMPTY_LEG_CONCURRENCY_BASELINE_DUMP:?Set the validated clean PostgreSQL custom-format backup path.}"
: "${EMPTY_LEG_CONCURRENCY_BASELINE_SHA256:?Set the expected SHA-256 for that backup.}"

if [[ ! -f "$EMPTY_LEG_CONCURRENCY_BASELINE_DUMP" ]]; then
    echo 'Blocked: the validated Empty Legs concurrency baseline dump is missing.' >&2
    exit 2
fi
actual_backup_sha="$(shasum -a 256 "$EMPTY_LEG_CONCURRENCY_BASELINE_DUMP" | awk '{print $1}')"
if [[ "$actual_backup_sha" != "$EMPTY_LEG_CONCURRENCY_BASELINE_SHA256" ]]; then
    echo 'Blocked: baseline backup SHA-256 did not match the supplied reference.' >&2
    exit 3
fi

if pg_isready -h 127.0.0.1 -p 55439 >/dev/null 2>&1; then
    echo 'Blocked: port 55439 is already serving PostgreSQL; identity is not assumed.' >&2
    exit 4
fi

if [[ ! -f .env.integration ]]; then
    echo 'Blocked: local synthetic .env.integration is required for the Laravel bootstrap.' >&2
    exit 5
fi
set -a
source .env.integration
set +a

root="$(mktemp -d /tmp/skygroup-empty-leg-concurrency.XXXXXX)"
chmod 700 "$root"
mkdir -m 700 "$root/data" "$root/logs"
pg_bin="$(pg_config --bindir)"
started=0
keep_root=0

cleanup() {
    local status=$?
    if [[ "$started" == '1' ]]; then
        if [[ "$keep_root" == '0' ]]; then
            "$pg_bin/pg_ctl" -D "$root/data" -m fast -w stop >/dev/null 2>&1 || status=1
            case "$root" in
                /tmp/skygroup-empty-leg-concurrency.*) rm -rf "$root" ;;
                *) echo 'Refusing to remove an unexpected temporary path.' >&2; status=1 ;;
            esac
        else
            echo "Preserved isolated PostgreSQL evidence at $root" >&2
        fi
    fi
    exit "$status"
}
trap cleanup EXIT

"$pg_bin/initdb" -D "$root/data" --auth=trust --encoding=UTF8 --locale=C > "$root/logs/initdb.log" 2>&1
"$pg_bin/pg_ctl" -D "$root/data" -l "$root/logs/postgres.log" -o '-h 127.0.0.1 -p 55439' -w start > "$root/logs/start.log" 2>&1
started=1
createuser --superuser -h 127.0.0.1 -p 55439 -U redaviation empty_legs_concurrency_test
createdb -h 127.0.0.1 -p 55439 -U redaviation -O empty_legs_concurrency_test empty_legs_8a_concurrency
pg_restore --no-owner --no-privileges --exit-on-error -h 127.0.0.1 -p 55439 -U empty_legs_concurrency_test \
    -d empty_legs_8a_concurrency "$EMPTY_LEG_CONCURRENCY_BASELINE_DUMP" > "$root/logs/restore.log" 2>&1

export APP_ENV=testing APP_DEBUG=false
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55439 DB_DATABASE=empty_legs_8a_concurrency
export DB_USERNAME=empty_legs_concurrency_test DB_PASSWORD='' DB_URL='' DATABASE_URL=''
export EMPTY_LEG_CONCURRENCY_DATABASE=empty_legs_8a_concurrency
export EMPTY_LEG_CONCURRENCY_TEST=1 EMPTY_LEG_CONCURRENCY_ISOLATED=1
unset A1_PGSQL_ISOLATED A1_PGSQL_PREPARED_SCHEMA PHASE_G_PGSQL_ISOLATED EMPTY_LEG_CONCURRENCY_TCP_A1
export EMPTY_LEG_DOCUSIGN_TEST_ENABLED=false EMPTY_LEG_DOCUSIGN_LIVE_ENABLED=false EMPTY_LEG_LIVE_PAYMENTS_ENABLED=false
export STRIPE_SECRET_KEY='' STRIPE_PUBLISHABLE_KEY='' STRIPE_WEBHOOK_SECRET=''
export STRIPE_TEST_SECRET_KEY='' STRIPE_TEST_PUBLISHABLE_KEY='' STRIPE_TEST_WEBHOOK_SECRET=''
export DOCUSIGN_INTEGRATION_KEY='' DOCUSIGN_USER_ID='' DOCUSIGN_ACCOUNT_ID='' DOCUSIGN_PRIVATE_KEY=''

php artisan migrate --database=pgsql --path=database/migrations/2026_12_23_130000_create_empty_leg_terms_acceptances.php --force --no-interaction
php artisan migrate --database=pgsql --path=database/migrations/2026_12_23_140000_create_empty_leg_cancellation_controls.php --force --no-interaction

identity="$(psql -X -h 127.0.0.1 -p 55439 -U empty_legs_concurrency_test -d empty_legs_8a_concurrency -Atc \
    "select current_database()||'|'||current_user||'|'||host(inet_server_addr())||'|'||inet_server_port()||'|'||current_setting('data_directory')")"
case "$identity" in
    "empty_legs_8a_concurrency|empty_legs_concurrency_test|127.0.0.1|55439|$root/data") ;;
    *) echo 'Blocked: isolated PostgreSQL identity did not match the disposable test target.' >&2; exit 6 ;;
esac

schema_fingerprint() {
    psql -X -h 127.0.0.1 -p 55439 -U empty_legs_concurrency_test -d empty_legs_8a_concurrency -Atc \
        "select md5((select coalesce(string_agg(table_name||'.'||column_name||':'||data_type,',' order by table_name,column_name),'') from information_schema.columns where table_schema='public') || (select coalesce(string_agg(indexname||':'||indexdef,',' order by indexname),'') from pg_indexes where schemaname='public') || (select coalesce(string_agg(conname||':'||pg_get_constraintdef(oid),',' order by conname),'') from pg_constraint where connamespace=current_schema()::regnamespace) || (select coalesce(string_agg(tgname||':'||tgenabled::text,',' order by tgname),'') from pg_trigger where not tgisinternal))"
}
ledger_fingerprint() {
    psql -X -h 127.0.0.1 -p 55439 -U empty_legs_concurrency_test -d empty_legs_8a_concurrency -Atc \
        "select md5(coalesce(string_agg(migration||':'||batch::text,',' order by migration),'')) from migrations"
}
rows_fingerprint() {
    pg_dump -h 127.0.0.1 -p 55439 -U empty_legs_concurrency_test -d empty_legs_8a_concurrency --data-only --no-owner --no-privileges \
        | sed -e '/^SELECT pg_catalog.setval/d' -e '/^\\restrict /d' -e '/^\\unrestrict /d' \
        | shasum -a 256 | awk '{print $1}'
}
schema_before="$(schema_fingerprint)"
ledger_before="$(ledger_fingerprint)"
rows_before="$(rows_fingerprint)"

set +e
vendor/bin/phpunit --configuration=phpunit.empty-leg-concurrency.xml
phpunit_status=$?
set -e

schema_after="$(schema_fingerprint)"
ledger_after="$(ledger_fingerprint)"
rows_after="$(rows_fingerprint)"
if [[ "$schema_after" != "$schema_before" || "$ledger_after" != "$ledger_before" || "$rows_after" != "$rows_before" ]]; then
    echo 'Error: isolated concurrency tests left schema, ledger, or row changes.' >&2
    echo "schema: $schema_before -> $schema_after" >&2
    echo "ledger: $ledger_before -> $ledger_after" >&2
    echo "rows: $rows_before -> $rows_after" >&2
    pg_dump -Fc --no-owner --no-privileges -h 127.0.0.1 -p 55439 -U empty_legs_concurrency_test \
        -d empty_legs_8a_concurrency -f "$root/logs/dirty-after-test.dump"
    keep_root=1
    exit 7
fi

if [[ "$phpunit_status" != '0' ]]; then
    echo 'PHPUnit reported a test failure, but the isolated database returned to its pre-test fingerprints.' >&2
    exit "$phpunit_status"
fi

echo "Isolated PostgreSQL regression suite passed; schema=$schema_after ledger=$ledger_after rows=$rows_after"
