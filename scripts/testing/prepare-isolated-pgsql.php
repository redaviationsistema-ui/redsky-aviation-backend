<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$profile = simplexml_load_file($root.'/phpunit.pgsql.xml');
if ($profile === false) {
    fwrite(STDERR, "Cannot read the isolated PHPUnit PostgreSQL profile.\n");
    exit(2);
}

$values = [];
foreach ($profile->php->env as $entry) {
    $values[(string) $entry['name']] = (string) $entry['value'];
}
$expected = [
    'APP_ENV' => 'testing', 'A1_PGSQL_ISOLATED' => '1', 'DB_CONNECTION' => 'pgsql',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55433',
    'DB_DATABASE' => 'skygroup_a1_charter_test_fresh', 'DB_USERNAME' => 'skygroup_a1_test',
];
foreach ($expected as $key => $value) {
    if (($values[$key] ?? null) !== $value) {
        fwrite(STDERR, "Refusing PostgreSQL reset: PHPUnit profile does not match the authorized disposable target.\n");
        exit(2);
    }
}
if (($values['DB_URL'] ?? '') !== '' || ($values['DATABASE_URL'] ?? '') !== '') {
    fwrite(STDERR, "Refusing PostgreSQL reset: connection URLs are not allowed.\n");
    exit(2);
}

try {
    $pdo = new PDO(
        'pgsql:host=127.0.0.1;port=55433;dbname=skygroup_a1_charter_test_fresh;connect_timeout=3',
        'skygroup_a1_test',
        $values['DB_PASSWORD'] ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $identity = $pdo->query('SELECT current_database() AS db, current_user AS usr, inet_server_port() AS port, current_setting(\'data_directory\') AS data_dir')->fetch(PDO::FETCH_ASSOC);
    if (($identity['db'] ?? null) !== 'skygroup_a1_charter_test_fresh'
        || ($identity['usr'] ?? null) !== 'skygroup_a1_test'
        || (int) ($identity['port'] ?? 0) !== 55433
        || ! \Tests\Support\A1PreparedSchemaGuard::isAuthorizedDataDirectory($identity['data_dir'] ?? null)) {
        throw new RuntimeException('Connected PostgreSQL server identity is not the authorized disposable cluster.');
    }

    $pdo->exec('DROP SCHEMA public CASCADE');
    $pdo->exec('CREATE SCHEMA public AUTHORIZATION skygroup_a1_test');
    $pdo->exec('GRANT ALL ON SCHEMA public TO skygroup_a1_test');
    fwrite(STDOUT, "Verified isolated PostgreSQL identity; disposable public schema reset for this test run.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'PostgreSQL test preparation failed: '.$exception->getMessage()."\n");
    exit(2);
}
