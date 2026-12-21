<?php

require dirname(__DIR__).'/vendor/autoload.php';

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\Support\A1PreparedSchemaGuard;

if (! A1PreparedSchemaGuard::enabled()
    || getenv('APP_ENV') !== 'testing'
    || getenv('A1_PGSQL_ISOLATED') !== '1'
    || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '55433'
    || getenv('DB_DATABASE') !== 'skygroup_a1_charter_test_fresh'
    || getenv('DB_USERNAME') !== 'skygroup_a1_test'
    || ! getenv('DB_PASSWORD')) {
    throw new RuntimeException('A1 prepared tests blocked: explicit isolated DB configuration is incomplete.');
}

$pdo = new PDO(
    'pgsql:host=127.0.0.1;port=55433;dbname=skygroup_a1_charter_test_fresh',
    'skygroup_a1_test',
    (string) getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);
A1PreparedSchemaGuard::assertPreparedEnvironment([
    'default' => 'pgsql',
    'connections' => ['pgsql' => [
        'host' => '127.0.0.1', 'port' => 55433, 'database' => 'skygroup_a1_charter_test_fresh',
        'username' => 'skygroup_a1_test', 'password' => (string) getenv('DB_PASSWORD'), 'url' => null,
    ]],
], 'testing', A1PreparedSchemaGuard::identity($pdo));
A1PreparedSchemaGuard::assertSchema($pdo, dirname(__DIR__).'/database/migrations');

// This flag is set only after database identity and schema checks passed.
RefreshDatabaseState::$migrated = true;
