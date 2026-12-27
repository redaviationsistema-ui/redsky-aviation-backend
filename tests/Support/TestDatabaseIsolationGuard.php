<?php

namespace Tests\Support;

use RuntimeException;

final class TestDatabaseIsolationGuard
{
    public static function assertLocalIntegrationApiTarget(?string $target): string
    {
        $raw = trim((string) $target);
        $url = filter_var($raw, FILTER_VALIDATE_URL) ? parse_url($raw) : false;
        if (! is_array($url) || ! in_array(strtolower((string) ($url['scheme'] ?? '')), ['http', 'https'], true)
            || isset($url['user']) || isset($url['pass']) || empty($url['host'])) {
            throw new RuntimeException('Integration blocked: an explicit HTTP(S) API base URL without credentials is required.');
        }

        $host = strtolower(rtrim((string) $url['host'], '.'));
        $allowed = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (! $allowed) {
            throw new RuntimeException('Integration blocked: API target must resolve to an explicit loopback host.');
        }
        return rtrim($raw, '/');
    }

    /** @return 'sqlite'|'pgsql'|'phase-g-pgsql'|'phase-g2-pgsql'|'empty-leg-concurrency-pgsql'|'kevin-pgsql' */
    public static function assertAllowed(string $environment, array $configuration, ?string $isolatedFlag, ?string $phaseGFlag = null, ?string $concurrencyFlag = null, ?string $kevinFlag = null): string
    {
        if ($environment !== 'testing') {
            throw new RuntimeException('Tests blocked: APP_ENV must be testing.');
        }

        foreach (['pgsql', 'mysql', 'sqlsrv'] as $name) {
            if (filled(data_get($configuration, "connections.{$name}.url"))) {
                throw new RuntimeException('Tests blocked: database connection URLs are not allowed.');
            }
        }

        $driver = (string) data_get($configuration, 'default');
        if ($driver === 'sqlite'
            && data_get($configuration, 'connections.sqlite.database') === ':memory:'
            && blank(data_get($configuration, 'connections.sqlite.url'))) {
            return 'sqlite';
        }

        $host = explode(';', (string) data_get($configuration, 'connections.pgsql.host', ''))[0];
        $allowedPostgres = $isolatedFlag === '1'
            && $driver === 'pgsql'
            && blank(data_get($configuration, 'connections.pgsql.url'))
            && $host === '127.0.0.1'
            && (string) data_get($configuration, 'connections.pgsql.port') === '55433'
            && data_get($configuration, 'connections.pgsql.database') === 'skygroup_a1_charter_test_fresh'
            && data_get($configuration, 'connections.pgsql.username') === 'skygroup_a1_test';

        if ($allowedPostgres) {
            return 'pgsql';
        }

        $allowedKevinPostgres = $kevinFlag === '1'
            && $driver === 'pgsql'
            && blank(data_get($configuration, 'connections.pgsql.url'))
            && $host === '127.0.0.1'
            && (string) data_get($configuration, 'connections.pgsql.port') === '55439'
            && data_get($configuration, 'connections.pgsql.database') === 'uber_aviones_kevin_test'
            && data_get($configuration, 'connections.pgsql.username') === 'kevin_test';

        if ($allowedKevinPostgres) {
            return 'kevin-pgsql';
        }

        $allowedPhaseGPostgres = $phaseGFlag === '1'
            && $driver === 'pgsql'
            && blank(data_get($configuration, 'connections.pgsql.url'))
            && $host === '/tmp/phase_g_uber_20261217_socket'
            && (string) data_get($configuration, 'connections.pgsql.port') === '55434'
            && in_array(data_get($configuration, 'connections.pgsql.database'), [
                'phase_g_empty_legs_concurrency', 'phase_g_full_regression', 'phase_g_laravel_regression', 'phase_g_original_migrations',
            ], true)
            && data_get($configuration, 'connections.pgsql.username') === 'phase_g_test';

        if ($allowedPhaseGPostgres) {
            return 'phase-g-pgsql';
        }

        $allowedPhaseG2Postgres = $phaseGFlag === '2'
            && $driver === 'pgsql'
            && blank(data_get($configuration, 'connections.pgsql.url'))
            && $host === '/tmp/phase_g2_uber_20261218_socket'
            && (string) data_get($configuration, 'connections.pgsql.port') === '55435'
            && in_array(data_get($configuration, 'connections.pgsql.database'), ['phase_g2_laravel', 'phase_g2_laravel_clean', 'phase_g2_portal_verify', 'phase_g2_ui', 'phase_g2_final_regression', 'phase_g2_final_regression_20261218'], true)
            && data_get($configuration, 'connections.pgsql.username') === 'phase_g2_test';

        if ($allowedPhaseG2Postgres) {
            return 'phase-g2-pgsql';
        }

        $allowedEmptyLegConcurrencyPostgres = $concurrencyFlag === '1'
            && $driver === 'pgsql'
            && blank(data_get($configuration, 'connections.pgsql.url'))
            && $host === '127.0.0.1'
            && (string) data_get($configuration, 'connections.pgsql.port') === '55439'
            && data_get($configuration, 'connections.pgsql.database') === 'empty_legs_8a_concurrency'
            && data_get($configuration, 'connections.pgsql.username') === 'empty_legs_concurrency_test';

        if ($allowedEmptyLegConcurrencyPostgres) {
            return 'empty-leg-concurrency-pgsql';
        }

        throw new RuntimeException('Tests blocked: effective database target is not an explicitly authorized isolated target.');
    }
}
