<?php

require dirname(__DIR__).'/vendor/autoload.php';

use Illuminate\Foundation\Testing\RefreshDatabaseState;

if (getenv('APP_ENV') !== 'testing'
    || getenv('EMPTY_LEG_CONCURRENCY_ISOLATED') !== '1'
    || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '55439'
    || getenv('DB_DATABASE') !== 'empty_legs_8a_concurrency'
    || getenv('DB_USERNAME') !== 'empty_legs_concurrency_test'
    || trim((string) getenv('DB_URL')) !== '' || trim((string) getenv('DATABASE_URL')) !== '') {
    throw new RuntimeException('Isolated PostgreSQL regression bootstrap rejected the configured database target.');
}

$pdo = new PDO(
    'pgsql:host=127.0.0.1;port=55439;dbname=empty_legs_8a_concurrency',
    'empty_legs_concurrency_test',
    (string) getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);
$identity = $pdo->query("select current_database() as db, current_user as usr, host(inet_server_addr()) as host, inet_server_port() as port, current_setting('data_directory') as data_directory")->fetch();
if ($identity['db'] !== 'empty_legs_8a_concurrency'
    || $identity['usr'] !== 'empty_legs_concurrency_test'
    || $identity['host'] !== '127.0.0.1'
    || (int) $identity['port'] !== 55439
    || ! str_starts_with($identity['data_directory'], '/tmp/skygroup-empty-leg-concurrency.')) {
    throw new RuntimeException('Isolated PostgreSQL regression bootstrap rejected the connected database identity.');
}

$migrationCount = (int) $pdo->query('select count(*) from migrations')->fetchColumn();
$requiredTables = ['empty_leg_terms_versions', 'empty_leg_terms_acceptances', 'empty_leg_refund_policies', 'empty_leg_cancellation_cases'];
$placeholders = implode(',', array_fill(0, count($requiredTables), '?'));
$statement = $pdo->prepare("select count(*) from information_schema.tables where table_schema='public' and table_type='BASE TABLE' and table_name in ($placeholders)");
$statement->execute($requiredTables);
if ($migrationCount !== 167 || (int) $statement->fetchColumn() !== count($requiredTables)) {
    throw new RuntimeException('Isolated PostgreSQL regression bootstrap rejected the prepared 167-migration schema.');
}

// RefreshDatabase traits must use transactions against this verified prepared schema.
RefreshDatabaseState::$migrated = true;
