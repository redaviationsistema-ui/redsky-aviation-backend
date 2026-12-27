<?php

namespace Tests;

use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\A1PreparedSchemaGuard;
use Tests\Support\TestDatabaseIsolationGuard;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        A1PreparedSchemaGuard::installConsoleKernel($app);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        $target = TestDatabaseIsolationGuard::assertAllowed(
            app()->environment(),
            config('database'),
            getenv('A1_PGSQL_ISOLATED') ?: null,
            getenv('PHASE_G_PGSQL_ISOLATED') ?: null,
            getenv('EMPTY_LEG_CONCURRENCY_ISOLATED') ?: null,
            getenv('KEVIN_PGSQL_ISOLATED') ?: null,
        );

        if ($target === 'sqlite') {
            \Illuminate\Support\Facades\Http::preventStrayRequests();
        }

        if ($target === 'kevin-pgsql') {
            $identity = $app->make('db')->connection('pgsql')->selectOne(
                'SELECT current_database() AS database_name, current_user AS user_name, inet_server_port() AS port, current_setting(\'data_directory\') AS data_directory, current_setting(\'server_version_num\')::integer AS server_version_num'
            );
            if ($identity->database_name !== 'uber_aviones_kevin_test'
                || $identity->user_name !== 'kevin_test'
                || (int) $identity->port !== 5432
                || $identity->data_directory !== '/var/lib/postgresql/data'
                || (int) $identity->server_version_num < 170000) {
                throw new \RuntimeException('Tests blocked: PostgreSQL identity does not match Kevin’s disposable Docker PostgreSQL 17 instance.');
            }
        } elseif ($target === 'phase-g-pgsql') {
            $identity = $app->make('db')->connection('pgsql')->selectOne(
                'SELECT current_database() AS database_name, current_user AS user_name, current_setting(\'port\')::integer AS port, current_setting(\'data_directory\') AS data_directory, inet_server_addr() IS NULL AS socket'
            );
            if (! in_array($identity->database_name, [
                'phase_g_empty_legs_concurrency', 'phase_g_full_regression', 'phase_g_laravel_regression', 'phase_g_original_migrations',
            ], true)
                || $identity->user_name !== 'phase_g_test'
                || (int) $identity->port !== 55434
                || $identity->data_directory !== '/tmp/phase_g_uber_20261217_pgdata'
                || ! $identity->socket) {
                throw new \RuntimeException('Tests blocked: PostgreSQL server identity does not match the dedicated Phase G concurrency cluster.');
            }
        } elseif ($target === 'phase-g2-pgsql') {
            $identity = $app->make('db')->connection('pgsql')->selectOne(
                'SELECT current_database() AS database_name, current_user AS user_name, current_setting(\'port\')::integer AS port, current_setting(\'data_directory\') AS data_directory, inet_server_addr() IS NULL AS socket'
            );
            if (! in_array($identity->database_name, ['phase_g2_laravel', 'phase_g2_laravel_clean', 'phase_g2_portal_verify', 'phase_g2_ui', 'phase_g2_final_regression', 'phase_g2_final_regression_20261218'], true)
                || $identity->user_name !== 'phase_g2_test'
                || (int) $identity->port !== 55435
                || $identity->data_directory !== '/tmp/phase_g2_uber_20261218_pgdata'
                || ! $identity->socket) {
                throw new \RuntimeException('Tests blocked: PostgreSQL server identity does not match the new disposable Phase G cluster.');
            }
        } elseif ($target === 'empty-leg-concurrency-pgsql') {
            $identity = $app->make('db')->connection('pgsql')->selectOne(
                'SELECT current_database() AS database_name, current_user AS user_name, current_setting(\'port\')::integer AS port, current_setting(\'data_directory\') AS data_directory, host(inet_server_addr()) AS host, CASE WHEN inet_server_addr() IS NULL THEN 1 ELSE 0 END AS socket'
            );
            if ($identity->database_name !== 'empty_legs_8a_concurrency'
                || $identity->user_name !== 'empty_legs_concurrency_test'
                || (int) $identity->port !== 55439
                || $identity->host !== '127.0.0.1'
                || (int) $identity->socket !== 0
                || ! str_starts_with($identity->data_directory, '/tmp/skygroup-empty-leg-concurrency.')) {
                throw new \RuntimeException('Tests blocked: PostgreSQL identity does not match the disposable Empty Legs concurrency cluster: '
                    .$identity->database_name.'|'.$identity->user_name.'|'.$identity->host.'|'.$identity->port.'|'.$identity->data_directory
                    .'|socket='.(int) $identity->socket.'|prefix='.(int) str_starts_with($identity->data_directory, '/tmp/skygroup-empty-leg-concurrency.')
                    .'|db='.(int) ($identity->database_name === 'empty_legs_8a_concurrency')
                    .'|user='.(int) ($identity->user_name === 'empty_legs_concurrency_test')
                    .'|port='.(int) ((int) $identity->port === 55439)
                    .'|host='.(int) ($identity->host === '127.0.0.1').'.');
            }
        } elseif ($target === 'pgsql') {
            $identity = $app->make('db')->connection('pgsql')->selectOne(
                'SELECT current_database() AS database_name, current_user AS user_name, inet_server_port() AS port, current_setting(\'data_directory\') AS data_directory'
            );
            if ($identity->database_name !== 'skygroup_a1_charter_test_fresh'
                || $identity->user_name !== 'skygroup_a1_test'
                || (int) $identity->port !== 55433
                || ! A1PreparedSchemaGuard::isAuthorizedDataDirectory($identity->data_directory)) {
                throw new \RuntimeException('Tests blocked: PostgreSQL server identity does not match the disposable A.1 cluster.');
            }

            if (A1PreparedSchemaGuard::enabled()) {
                A1PreparedSchemaGuard::assertLaravelApplication($app);
            }

            // The historical July migration searches for any CHECK definition
            // containing "status", which also matches workflow_status. Make
            // its disposable-schema upgrade deterministic; the later Charter
            // test migration recreates the workflow constraint.
            \Illuminate\Support\Facades\Event::listen(
                \Illuminate\Database\Events\MigrationStarted::class,
                function (\Illuminate\Database\Events\MigrationStarted $event) use ($app): void {
                    $file = (new \ReflectionClass($event->migration))->getFileName();
                    if ($event->method !== 'up'
                        || basename((string) $file) !== '2026_07_18_120000_fix_status_check_on_flight_requests.php') {
                        return;
                    }
                    $connection = $app->make('db')->connection('pgsql');
                    $check = $connection->selectOne(
                        'SELECT current_database() AS database_name, current_user AS user_name, inet_server_port() AS port, current_setting(\'data_directory\') AS data_directory'
                    );
                    if ($check->database_name !== 'skygroup_a1_charter_test_fresh'
                        || $check->user_name !== 'skygroup_a1_test'
                        || (int) $check->port !== 55433
                        || ! A1PreparedSchemaGuard::isAuthorizedDataDirectory($check->data_directory)) {
                        throw new \RuntimeException('Refusing test-only migration preparation outside the disposable PostgreSQL cluster.');
                    }
                    $connection->statement('ALTER TABLE flight_requests DROP CONSTRAINT IF EXISTS flight_requests_workflow_status_check');
                },
            );
        }

        return $app;
    }

    protected function authenticateAsUsuario(Usuario|string $user): Usuario
    {
        if (is_string($user)) {
            $user = Usuario::query()
                ->where('email', $user)
                ->firstOrFail();
        }

        return $user;
    }
}
