<?php

use App\Servicios\EmptyLegs\EmptyLegContractService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\A1PreparedSchemaGuard;
use Tests\Support\TestDatabaseIsolationGuard;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
A1PreparedSchemaGuard::installConsoleKernel($app);
$app->make(Kernel::class)->bootstrap();
if (A1PreparedSchemaGuard::enabled()) {
    try {
        TestDatabaseIsolationGuard::assertAllowed(app()->environment(), config('database'), getenv('A1_PGSQL_ISOLATED') ?: null);
        A1PreparedSchemaGuard::assertLaravelApplication($app);
    } catch (\Throwable) {
        exit(2);
    }
}
$identity = DB::connection('pgsql')->selectOne('SELECT current_database() db, current_user usr, inet_server_port() port, current_setting(\'data_directory\') data_dir');
if (! $app->environment('testing') || $identity->db !== 'skygroup_a1_charter_test_fresh' || $identity->usr !== 'skygroup_a1_test'
    || (int) $identity->port !== 55433 || $identity->data_dir !== '/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data') {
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
