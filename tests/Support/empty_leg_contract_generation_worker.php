<?php

use App\Servicios\EmptyLegs\EmptyLegContractService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestDatabaseIsolationGuard;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
try {
    TestDatabaseIsolationGuard::assertAllowed(app()->environment(), config('database'), getenv('A1_PGSQL_ISOLATED') ?: null,
        getenv('PHASE_G_PGSQL_ISOLATED') ?: null, getenv('EMPTY_LEG_CONCURRENCY_ISOLATED') ?: null, getenv('KEVIN_PGSQL_ISOLATED') ?: null);
} catch (\Throwable) {
    exit(2);
}
$identity = DB::connection('pgsql')->selectOne('SELECT current_database() db, current_user usr, host(inet_server_addr()) host, inet_server_port() port, current_setting(\'data_directory\') data_dir');
$kevinTarget = getenv('KEVIN_PGSQL_ISOLATED') === '1';
$identityAllowed = $kevinTarget
    ? $identity->db === 'uber_aviones_kevin_test' && $identity->usr === 'kevin_test'
        && (int) $identity->port === 5432 && $identity->data_dir === '/var/lib/postgresql/data'
    : getenv('EMPTY_LEG_CONCURRENCY_ISOLATED') === '1'
        && $identity->db === 'empty_legs_8a_concurrency' && $identity->usr === 'empty_legs_concurrency_test'
        && $identity->host === '127.0.0.1' && (int) $identity->port === 55439
        && str_starts_with($identity->data_dir, '/tmp/skygroup-empty-leg-concurrency.');
if (! $app->environment('testing') || ! $identityAllowed) {
    exit(2);
}
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['filesystems.disks.charter_private' => ['driver' => 'local', 'root' => $input['storage_root'], 'visibility' => 'private', 'throw' => true]]);
Storage::forgetDisk('charter_private');
DB::selectOne('SELECT set_config(?, ?, false)', ['application_name', $input['worker_name']]);
file_put_contents($input['ready_path'], 'ready');
$deadline = microtime(true) + 15;
while (! file_exists($input['go_path']) && microtime(true) < $deadline) {
    usleep(10000);
}
if (! file_exists($input['go_path'])) {
    exit(3);
}
$result = app(EmptyLegContractService::class)->requestGeneration(
    (int) $input['booking_id'], (int) $input['client_id'], (int) $input['client_id'], (string) $input['idempotency_key'],
);
echo json_encode(['status_code' => $result['status_code'], 'state' => $result['state']], JSON_THROW_ON_ERROR);
