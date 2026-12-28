<?php

namespace App\Servicios\Pagos;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Fail-closed proof that a DEMO service is attached to its dedicated PostgreSQL. */
class FinancialEnvironmentIdentityResolver
{
    /** @return array{verified:bool,reasons:array<int,string>} */
    public function demoIdentity(): array
    {
        $connectionName = (string) config('database.default');
        $connectionConfig = (array) config('database.connections.'.$connectionName, []);
        $expectedDatabase = trim((string) config('financial_environment.demo_database_name'));
        $expectedHost = trim((string) config('financial_environment.demo_database_host'));
        $expectedServerAddress = trim((string) config('financial_environment.demo_database_server_address'));
        $expectedUsername = trim((string) config('financial_environment.demo_database_username'));
        $marker = trim((string) config('financial_environment.demo_isolation_marker'));
        $commercialDatabases = array_values(array_filter(array_map('strval', (array) config('financial_environment.commercial_database_names', []))));
        $reasons = [];

        if (($connectionConfig['driver'] ?? null) !== 'pgsql') $reasons[] = 'demo_database_must_be_postgresql';
        if ($expectedDatabase === '' || $expectedHost === '' || $expectedServerAddress === '' || $expectedUsername === '' || $marker === '' || $commercialDatabases === []) {
            $reasons[] = 'demo_database_identity_configuration_missing';
        }
        if (! hash_equals($expectedDatabase, (string) ($connectionConfig['database'] ?? ''))) $reasons[] = 'demo_database_name_mismatch';
        if (! hash_equals($expectedHost, (string) ($connectionConfig['host'] ?? ''))) $reasons[] = 'demo_database_host_mismatch';
        if (! hash_equals($expectedUsername, (string) ($connectionConfig['username'] ?? ''))) $reasons[] = 'demo_database_user_mismatch';
        if ($expectedDatabase !== '' && collect($commercialDatabases)->contains(fn (string $name): bool => hash_equals($expectedDatabase, $name))) {
            $reasons[] = 'demo_database_not_distinct_from_production';
        }

        if ($reasons !== []) return ['verified' => false, 'reasons' => array_values(array_unique($reasons))];

        try {
            $connection = DB::connection($connectionName);
            $row = $connection->selectOne(
                "select current_database() as db_name, current_user as db_user, host(inet_server_addr()) as server_host,
                        exists(select 1 from pg_roles r where pg_has_role(current_user, r.oid, 'USAGE')
                            and (r.rolsuper or r.rolcreatedb or r.rolcreaterole or r.rolbypassrls)) as privileged",
            );
            if (! $row || ! hash_equals($expectedDatabase, (string) $row->db_name)) $reasons[] = 'demo_database_connected_identity_mismatch';
            if (! $row || ! hash_equals($expectedUsername, (string) $row->db_user)) $reasons[] = 'demo_database_connected_user_mismatch';
            if (! $row || ! hash_equals($expectedServerAddress, (string) $row->server_host)) $reasons[] = 'demo_database_connected_host_mismatch';
            if (! $row || (bool) $row->privileged) $reasons[] = 'demo_database_user_is_privileged';
            foreach ($commercialDatabases as $commercialDatabase) {
                $commercialDatabaseIdentity = $connection->selectOne(
                    "select has_database_privilege(current_user, datname, 'CONNECT') as allowed
                     from pg_database where datname = ? and datallowconn = true",
                    [$commercialDatabase],
                );
                if ($commercialDatabaseIdentity && (bool) $commercialDatabaseIdentity->allowed) {
                    $reasons[] = 'demo_database_user_can_connect_to_commercial_database';
                    break;
                }
            }

            if (! Schema::connection($connectionName)->hasTable('financial_environment_identity')) {
                $reasons[] = 'demo_database_isolation_marker_missing';
            } else {
                $identity = $connection->table('financial_environment_identity')->where('singleton', 1)->first();
                if (! $identity || $identity->environment !== 'demo' || ! is_string($identity->isolation_marker)
                    || ! hash_equals($marker, $identity->isolation_marker)) {
                    $reasons[] = 'demo_database_isolation_marker_mismatch';
                }
            }
        } catch (Throwable) {
            $reasons[] = 'demo_database_unavailable_or_identity_unverifiable';
        }

        return ['verified' => $reasons === [], 'reasons' => array_values(array_unique($reasons))];
    }

    public function assertDemoIdentity(): void
    {
        $result = $this->demoIdentity();
        abort_unless($result['verified'], 503, 'FINANCIAL_DEMO_ISOLATION_UNVERIFIED');
    }
}
