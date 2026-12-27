<?php

namespace Tests\Unit;

use RuntimeException;
use Tests\Support\TestDatabaseIsolationGuard;
use Tests\TestCase;

class TestDatabaseIsolationGuardTest extends TestCase
{
    public function test_sqlite_memory_is_allowed(): void
    {
        self::assertSame('sqlite', TestDatabaseIsolationGuard::assertAllowed('testing', $this->configuration('sqlite'), null));
    }

    public function test_exact_disposable_postgres_target_is_allowed_without_connecting(): void
    {
        self::assertSame('pgsql', TestDatabaseIsolationGuard::assertAllowed('testing', $this->configuration('pgsql'), '1'));
    }

    public function test_exact_kevin_docker_postgres_target_requires_its_own_gate(): void
    {
        $config = $this->configuration('pgsql');
        $config['connections']['pgsql'] = [
            ...$config['connections']['pgsql'], 'port' => '55439',
            'database' => 'uber_aviones_kevin_test', 'username' => 'kevin_test',
        ];
        self::assertSame('kevin-pgsql', TestDatabaseIsolationGuard::assertAllowed('testing', $config, null, null, null, '1'));

        foreach ([['database' => 'skygroup_a1_charter_test_fresh'], ['username' => 'other_user'], ['port' => '55433'], ['host' => 'db.example.test']] as $override) {
            $changed = $config;
            $changed['connections']['pgsql'] = [...$changed['connections']['pgsql'], ...$override];
            try {
                TestDatabaseIsolationGuard::assertAllowed('testing', $changed, null, null, null, '1');
                self::fail('A changed Kevin PostgreSQL identity was allowed.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not an explicitly authorized', $exception->getMessage());
            }
        }
    }

    public function test_exact_phase_g_concurrency_postgres_target_is_allowed_without_connecting(): void
    {
        foreach (['phase_g_empty_legs_concurrency', 'phase_g_full_regression', 'phase_g_laravel_regression', 'phase_g_original_migrations'] as $database) {
            $config = $this->configuration('pgsql');
            $config['connections']['pgsql'] = [
                ...$config['connections']['pgsql'],
                'host' => '/tmp/phase_g_uber_20261217_socket', 'port' => '55434',
                'database' => $database, 'username' => 'phase_g_test',
            ];
            self::assertSame('phase-g-pgsql', TestDatabaseIsolationGuard::assertAllowed('testing', $config, null, '1'));
        }
    }

    public function test_exact_new_phase_g_postgres_target_is_allowed_without_connecting(): void
    {
        foreach (['phase_g2_laravel', 'phase_g2_laravel_clean', 'phase_g2_portal_verify', 'phase_g2_ui', 'phase_g2_final_regression', 'phase_g2_final_regression_20261218'] as $database) {
            $this->assertSame('phase-g2-pgsql', TestDatabaseIsolationGuard::assertAllowed('testing', [
                'default' => 'pgsql',
                'connections' => ['pgsql' => [
                    'url' => null, 'host' => '/tmp/phase_g2_uber_20261218_socket',
                    'port' => 55435, 'database' => $database, 'username' => 'phase_g2_test',
                ]],
            ], null, '2'));
        }
    }

    public function test_empty_leg_concurrency_target_requires_its_own_explicit_identity_gate(): void
    {
        $config = $this->configuration('pgsql');
        $config['connections']['pgsql'] = [
            ...$config['connections']['pgsql'], 'port' => '55439',
            'database' => 'empty_legs_8a_concurrency', 'username' => 'empty_legs_concurrency_test',
        ];
        $this->assertSame('empty-leg-concurrency-pgsql', TestDatabaseIsolationGuard::assertAllowed('testing', $config, null, null, '1'));

        foreach ([null, 'skygroup_a1_charter_test_fresh'] as $gateAndDatabase) {
            $gate = $gateAndDatabase === null ? null : '1';
            if ($gateAndDatabase !== null) {
                $config['connections']['pgsql']['database'] = $gateAndDatabase;
            }
            try {
                TestDatabaseIsolationGuard::assertAllowed('testing', $config, null, null, $gate);
                self::fail('A1 or an ungated concurrency database was allowed.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not an explicitly authorized', $exception->getMessage());
            }
        }
    }

    public function test_phase_g_postgres_target_rejects_any_identity_drift(): void
    {
        foreach ([
            ['host' => '127.0.0.1'], ['port' => '55433'],
            ['database' => 'empty_legs_7a_local_20261212'], ['username' => 'production_user'],
        ] as $override) {
            $config = $this->configuration('pgsql');
            $config['connections']['pgsql'] = [
                ...$config['connections']['pgsql'], 'host' => '/tmp/phase_g_uber_20261217_socket',
                'port' => '55434', 'database' => 'phase_g_empty_legs_concurrency', 'username' => 'phase_g_test',
                ...$override,
            ];
            try {
                TestDatabaseIsolationGuard::assertAllowed('testing', $config, null, '1');
                self::fail('Changed Phase G PostgreSQL identity was allowed.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not an explicitly authorized', $exception->getMessage());
            }
        }
    }

    public function test_postgres_targets_with_unapproved_host_port_database_or_user_are_rejected(): void
    {
        foreach ([
            ['host' => 'db.production.internal'],
            ['port' => '5432'],
            ['database' => 'empty_legs_7a_local_20261212'],
            ['username' => 'production_user'],
        ] as $override) {
            $config = $this->configuration('pgsql');
            $config['connections']['pgsql'] = [...$config['connections']['pgsql'], ...$override];
            try {
                TestDatabaseIsolationGuard::assertAllowed('testing', $config, '1');
                self::fail('Unapproved PostgreSQL target was allowed.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not an explicitly authorized', $exception->getMessage());
            }
        }
    }

    public function test_unexpected_database_urls_and_production_environment_are_rejected(): void
    {
        foreach ([
            ['environment' => 'production', 'config' => $this->configuration('pgsql')],
            ['environment' => 'testing', 'config' => $this->configuration('pgsql', 'postgres://protected')],
            ['environment' => 'testing', 'config' => $this->configuration('sqlite', null, 'mysql://protected')],
        ] as $case) {
            try {
                TestDatabaseIsolationGuard::assertAllowed($case['environment'], $case['config'], '1');
                self::fail('Unsafe test database configuration was allowed.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Tests blocked', $exception->getMessage());
            }
        }
    }

    private function configuration(string $driver, ?string $pgsqlUrl = null, ?string $mysqlUrl = null): array
    {
        return [
            'default' => $driver,
            'connections' => [
                'sqlite' => ['database' => ':memory:', 'url' => null],
                'pgsql' => [
                    'host' => '127.0.0.1', 'port' => '55433',
                    'database' => 'skygroup_a1_charter_test_fresh',
                    'username' => 'skygroup_a1_test', 'url' => $pgsqlUrl,
                ],
                'mysql' => ['url' => $mysqlUrl],
                'sqlsrv' => ['url' => null],
            ],
        ];
    }
}
