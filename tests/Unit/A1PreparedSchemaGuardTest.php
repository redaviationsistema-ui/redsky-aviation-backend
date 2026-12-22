<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Illuminate\Foundation\Application;
use Illuminate\Events\Dispatcher;
use Tests\Support\A1PreparedConsoleKernel;
use Tests\Support\A1PreparedSchemaGuard;

class A1PreparedSchemaGuardTest extends TestCase
{
    public static function destructiveCommands(): array
    {
        $commands = ['db:wipe', 'migrate', 'migrate:fresh', 'migrate:install', 'migrate:refresh', 'migrate:reset', 'migrate:rollback'];
        $cases = [];
        foreach ($commands as $command) $cases[$command] = [$command];
        return $cases;
    }

    #[DataProvider('destructiveCommands')]
    public function test_prepared_mode_blocks_destructive_artisan_commands(string $command): void
    {
        $this->expectException(RuntimeException::class);
        A1PreparedSchemaGuard::assertArtisanCommandAllowed($command, true);
    }

    public function test_prepared_mode_allows_read_only_status_and_does_not_change_other_test_modes(): void
    {
        A1PreparedSchemaGuard::assertArtisanCommandAllowed('migrate:status', true);
        A1PreparedSchemaGuard::assertArtisanCommandAllowed('migrate:fresh', false);
        $this->assertTrue(true);
    }

    public function test_wrong_database_identity_is_rejected(): void
    {
        $this->withPreparedEnvironment(function (): void {
            $this->expectException(RuntimeException::class);
            A1PreparedSchemaGuard::assertPreparedEnvironment([
                'default' => 'pgsql',
                'connections' => ['pgsql' => [
                    'host' => '127.0.0.1', 'port' => 55433, 'database' => 'production', 'username' => 'skygroup_a1_test',
                    'password' => 'test-only', 'url' => null,
                ]],
            ], 'testing', [
                'database' => 'production', 'user' => 'skygroup_a1_test', 'host' => '127.0.0.1',
                'port' => 55433, 'data_directory' => '/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data',
            ]);
        });
    }

    public function test_exact_tcp_a1_target_is_the_only_prepared_postgres_target(): void
    {
        $this->withPreparedEnvironment(function (): void {
            A1PreparedSchemaGuard::assertPreparedEnvironment([
                'default' => 'pgsql',
                'connections' => ['pgsql' => [
                    'host' => '127.0.0.1', 'port' => 55433, 'database' => 'skygroup_a1_charter_test_fresh',
                    'username' => 'skygroup_a1_test', 'password' => 'test-only', 'url' => null,
                ]],
            ], 'testing', [
                'database' => 'skygroup_a1_charter_test_fresh', 'user' => 'skygroup_a1_test', 'host' => '127.0.0.1',
                'port' => 55433, 'data_directory' => '/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data',
            ]);
            $this->assertTrue(true);
        });
    }

    public function test_non_testing_environment_is_rejected_even_with_the_a1_address(): void
    {
        $this->withPreparedEnvironment(function (): void {
            $this->expectException(RuntimeException::class);
            A1PreparedSchemaGuard::assertPreparedEnvironment([
                'default' => 'pgsql',
                'connections' => ['pgsql' => [
                    'host' => '127.0.0.1', 'port' => 55433, 'database' => 'skygroup_a1_charter_test_fresh',
                    'username' => 'skygroup_a1_test', 'password' => 'test-only', 'url' => null,
                ]],
            ], 'production', [
                'database' => 'skygroup_a1_charter_test_fresh', 'user' => 'skygroup_a1_test', 'host' => '127.0.0.1',
                'port' => 55433, 'data_directory' => '/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data',
            ]);
        });
    }

    public static function unauthorizedIdentities(): array
    {
        return [
            'wrong configured host' => ['config', 'host', 'localhost'],
            'wrong configured port' => ['config', 'port', 5432],
            'wrong configured user' => ['config', 'username', 'postgres'],
            'wrong server host' => ['identity', 'host', '10.0.0.4'],
            'wrong server port' => ['identity', 'port', 5432],
            'wrong data directory' => ['identity', 'data_directory', '/tmp/other-postgres'],
        ];
    }

    #[DataProvider('unauthorizedIdentities')]
    public function test_prepared_guard_rejects_each_non_a1_connection_identity(string $target, string $field, mixed $value): void
    {
        $this->withPreparedEnvironment(function () use ($target, $field, $value): void {
            $config = [
                'default' => 'pgsql',
                'connections' => ['pgsql' => [
                    'host' => '127.0.0.1', 'port' => 55433, 'database' => 'skygroup_a1_charter_test_fresh',
                    'username' => 'skygroup_a1_test', 'password' => 'test-only', 'url' => null,
                ]],
            ];
            $identity = [
                'database' => 'skygroup_a1_charter_test_fresh', 'user' => 'skygroup_a1_test', 'host' => '127.0.0.1',
                'port' => 55433, 'data_directory' => '/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data',
            ];
            if ($target === 'config') $config['connections']['pgsql'][$field] = $value;
            else $identity[$field] = $value;

            $this->expectException(RuntimeException::class);
            A1PreparedSchemaGuard::assertPreparedEnvironment($config, 'testing', $identity);
        });
    }

    public function test_installed_console_kernel_refuses_migration_commands_before_bootstrap(): void
    {
        $this->withPreparedEnvironment(function (): void {
            $app = new Application(sys_get_temp_dir());
            $kernel = new A1PreparedConsoleKernel($app, new Dispatcher($app));
            $this->expectException(RuntimeException::class);
            $kernel->call('migrate:fresh');
        });
    }

    public function test_incomplete_schema_is_rejected_before_tests_start(): void
    {
        $this->expectException(RuntimeException::class);
        A1PreparedSchemaGuard::assertSchemaSnapshot([
            'migrations' => [], 'migration_files' => ['2026_12_17_000001_create_charter_payment_operations'],
            'columns' => [], 'indexes' => [], 'triggers' => [],
        ]);
    }

    private function withPreparedEnvironment(callable $callback): void
    {
        $previousPrepared = getenv('A1_PGSQL_PREPARED_SCHEMA');
        $previousIsolated = getenv('A1_PGSQL_ISOLATED');
        putenv('A1_PGSQL_PREPARED_SCHEMA=1');
        putenv('A1_PGSQL_ISOLATED=1');
        try {
            $callback();
        } finally {
            putenv($previousPrepared === false ? 'A1_PGSQL_PREPARED_SCHEMA' : 'A1_PGSQL_PREPARED_SCHEMA='.$previousPrepared);
            putenv($previousIsolated === false ? 'A1_PGSQL_ISOLATED' : 'A1_PGSQL_ISOLATED='.$previousIsolated);
        }
    }
}
