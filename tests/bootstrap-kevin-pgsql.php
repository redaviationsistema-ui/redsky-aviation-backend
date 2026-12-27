<?php

require dirname(__DIR__).'/vendor/autoload.php';

use Illuminate\Foundation\Testing\RefreshDatabaseState;

if (getenv('APP_ENV') !== 'testing'
    || getenv('KEVIN_PGSQL_ISOLATED') !== '1'
    || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '55439'
    || getenv('DB_DATABASE') !== 'uber_aviones_kevin_test'
    || getenv('DB_USERNAME') !== 'kevin_test'
    || getenv('A1_PGSQL_ISOLATED')
    || getenv('PHASE_G_PGSQL_ISOLATED')
    || getenv('EMPTY_LEG_CONCURRENCY_ISOLATED')) {
    throw new RuntimeException('Kevin PostgreSQL test profile identity flags are incomplete or mixed with another runner.');
}

$pdo = new PDO(
    'pgsql:host=127.0.0.1;port=55439;dbname=uber_aviones_kevin_test;sslmode=disable',
    'kevin_test',
    (string) getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);
$identity = $pdo->query("select current_database() db, current_user usr, inet_server_port() port, current_setting('data_directory') data_directory, current_setting('server_version_num') server_version_num")->fetch();
if ($identity['db'] !== 'uber_aviones_kevin_test'
    || $identity['usr'] !== 'kevin_test'
    || (int) $identity['port'] !== 5432
    || $identity['data_directory'] !== '/var/lib/postgresql/data'
    || (int) $identity['server_version_num'] !== 170012) {
    throw new RuntimeException('Kevin PostgreSQL test profile connected to an unexpected server.');
}

// The disposable schema is migrated once by prepare-kevin-contract-pgsql.sh.
// Re-running migrate:fresh from legacy RefreshDatabase traits can race other
// independent workers and destroys the isolated baseline between test classes.
RefreshDatabaseState::$migrated = true;
