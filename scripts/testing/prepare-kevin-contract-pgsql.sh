#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."

container='uber-aviones-kevin-testing'
secret_file='/tmp/uber-aviones-kevin-pg.6PrNln/password'
target_migration='2026_12_26_000001_add_empty_leg_template_rejection_and_scoped_activation.php'
target_db='uber_aviones_kevin_test'
target_user='kevin_test'
target_port='55439'

command -v docker >/dev/null || { echo 'Docker CLI unavailable.' >&2; exit 2; }
command -v psql >/dev/null || { echo 'PostgreSQL client unavailable.' >&2; exit 2; }
[[ -r "$secret_file" ]] || { echo 'Kevin local PostgreSQL password file unavailable.' >&2; exit 2; }
[[ "$(docker inspect --format '{{.State.Running}}' "$container" 2>/dev/null)" == 'true' ]] || { echo 'Expected disposable Docker container is not running.' >&2; exit 2; }
[[ "$(docker port "$container" 5432/tcp)" == '127.0.0.1:55439' ]] || { echo 'Container port mapping does not match the authorized loopback target.' >&2; exit 2; }
[[ "$(docker inspect --format '{{index .Config.Labels "codex.owner"}}|{{index .Config.Labels "codex.purpose"}}|{{index .Config.Labels "codex.disposable"}}' "$container")" == 'kevindj|empty-legs-contract-validation|true' ]] || { echo 'Container authorization labels do not match.' >&2; exit 2; }

password="$(cat "$secret_file")"
export PGPASSWORD="$password"
export APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$target_port" DB_DATABASE="$target_db"
export DB_USERNAME="$target_user" DB_PASSWORD="$password" DB_URL='' DATABASE_URL='' DB_SSLMODE=disable KEVIN_PGSQL_ISOLATED=1
export EMPTY_LEG_DOCUSIGN_TEST_ENABLED=false EMPTY_LEG_DOCUSIGN_LIVE_ENABLED=false EMPTY_LEG_LIVE_PAYMENTS_ENABLED=false
export STRIPE_SECRET_KEY='' STRIPE_PUBLISHABLE_KEY='' STRIPE_WEBHOOK_SECRET=''
export STRIPE_TEST_SECRET_KEY='' STRIPE_TEST_PUBLISHABLE_KEY='' STRIPE_TEST_WEBHOOK_SECRET=''
export DOCUSIGN_INTEGRATION_KEY='' DOCUSIGN_USER_ID='' DOCUSIGN_ACCOUNT_ID='' DOCUSIGN_PRIVATE_KEY=''
unset A1_PGSQL_ISOLATED A1_PGSQL_PREPARED_SCHEMA PHASE_G_PGSQL_ISOLATED EMPTY_LEG_CONCURRENCY_ISOLATED

identity="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -AtF '|' -c "select current_database(),current_user,inet_server_port(),current_setting('data_directory'),current_setting('server_version_num')")"
[[ "$identity" == 'uber_aviones_kevin_test|kevin_test|5432|/var/lib/postgresql/data|170012' ]] || { echo 'SQL identity check failed.' >&2; exit 3; }
tables="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -Atc "select count(*) from pg_tables where schemaname='public'")"
fixture_id=''
if [[ "$tables" == '0' ]]; then
    tmp_migrations="$(mktemp -d database/migrations/.kevin-pgsql.XXXXXX)"
    cleanup() {
        case "$tmp_migrations" in database/migrations/.kevin-pgsql.*) rm -rf "$tmp_migrations" ;; *) echo 'Refusing to remove unexpected migration path.' >&2 ;; esac
    }
    trap cleanup EXIT
    while IFS= read -r migration; do
        [[ "$(basename "$migration")" == "$target_migration" ]] && continue
        cp -p "$migration" "$tmp_migrations/$(basename "$migration")"
    done < <(find database/migrations -maxdepth 1 -type f -name '*.php' | sort)
    php artisan migrate --database=pgsql --path="$tmp_migrations" --force --no-interaction

    view_hash="$(shasum -a 256 resources/views/pdf/empty_leg_contract.blade.php | awk '{print $1}')"
    snapshot_hash="$(printf '%s' '{"legal_name":"Synthetic Kevin migration fixture"}' | shasum -a 256 | awk '{print $1}')"
    legal_hash="$(printf '%s' '[{"title":"Synthetic","body":"Synthetic fixture content used only to validate the scoped activation migration."}]' | shasum -a 256 | awk '{print $1}')"
    fixture_id="$(psql -X -qAt -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -c "insert into empty_leg_contract_templates (version,status,view_name,view_sha256,company_snapshot,legal_sections,legal_content_sha256,company_snapshot_sha256,activated_at,created_at,updated_at) values ('kevin-legacy-active-fixture','active','pdf.empty_leg_contract','$view_hash','{\"legal_name\":\"Synthetic Kevin migration fixture\"}'::jsonb,'[{\"title\":\"Synthetic\",\"body\":\"Synthetic fixture content used only to validate the scoped activation migration.\"}]'::jsonb,'$legal_hash','$snapshot_hash','2026-12-20 00:00:00+00',now(),now()) returning id")"
else
    baseline_count="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -Atc 'select count(*) from migrations')"
    expected_baseline="$(($(find database/migrations -maxdepth 1 -type f -name '*.php' | wc -l | tr -d ' ') - 1))"
    [[ "$baseline_count" == "$expected_baseline" ]] || { echo 'Refusing to resume: migration ledger does not match this pre-target baseline.' >&2; exit 5; }
    fixture_id="$(psql -X -qAt -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -c "select id from empty_leg_contract_templates where version='kevin-legacy-active-fixture' and status='active'")"
fi
[[ "$fixture_id" =~ ^[0-9]+$ ]] || { echo 'Could not identify exactly one synthetic legacy active template fixture.' >&2; exit 6; }

pretarget="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -Atc "select count(*) from migrations where migration='2026_12_26_000001_add_empty_leg_template_rejection_and_scoped_activation'")"
[[ "$pretarget" == '0' ]] || { echo 'Target migration unexpectedly appeared in baseline ledger.' >&2; exit 7; }

php artisan migrate --database=pgsql --path="database/migrations/$target_migration" --force --no-interaction

legacy_state="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -AtF '|' -c "select status,coalesce(test_activated_at::text,'null'),coalesce(live_activated_at::text,'null'),activated_at::text from empty_leg_contract_templates where id=$fixture_id")"
[[ "$legacy_state" == 'approved|null|null|2026-12-20 00:00:00+00' ]] || { echo "Legacy active transition check failed: $legacy_state" >&2; exit 8; }
indexes="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -Atc "select count(*) from pg_indexes where schemaname='public' and indexname in ('empty_leg_contract_one_test_active_template_unique','empty_leg_contract_one_live_active_template_unique')")"
[[ "$indexes" == '2' ]] || { echo 'Expected TEST and LIVE scoped unique indexes are missing.' >&2; exit 9; }
ledger="$(psql -X -h 127.0.0.1 -p "$target_port" -U "$target_user" -d "$target_db" -Atc "select count(*) from migrations where migration='2026_12_26_000001_add_empty_leg_template_rejection_and_scoped_activation'")"
[[ "$ledger" == '1' ]] || { echo 'Target migration ledger verification failed.' >&2; exit 10; }

echo "Prepared isolated PostgreSQL schema; baseline migrations completed, target migration applied, synthetic legacy fixture id=$fixture_id transitioned to approved with no TEST/LIVE scope, historical activated_at retained, scoped unique indexes present."
