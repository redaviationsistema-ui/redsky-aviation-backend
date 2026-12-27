<?php

use App\Modelos\EmptyLegContractTemplate;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestDatabaseIsolationGuard;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
try {
    TestDatabaseIsolationGuard::assertAllowed(app()->environment(), config('database'), null, null, null, getenv('KEVIN_PGSQL_ISOLATED') ?: null);
} catch (Throwable) {
    exit(2);
}
$identity = DB::connection('pgsql')->selectOne('SELECT current_database() AS database_name, current_user AS user_name, inet_server_port() AS port, current_setting(\'data_directory\') AS data_directory');
if (! $app->environment('testing') || $identity->database_name !== 'uber_aviones_kevin_test'
    || $identity->user_name !== 'kevin_test' || (int) $identity->port !== 5432
    || $identity->data_directory !== '/var/lib/postgresql/data') {
    exit(2);
}
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
DB::selectOne('SELECT set_config(?, ?, false)', ['application_name', 'kevin-empty-leg-activation-'.getmypid()]);
file_put_contents($input['ready_path'], 'ready');
$deadline = microtime(true) + 15;
while (! file_exists($input['go_path']) && microtime(true) < $deadline) usleep(10000);
if (! file_exists($input['go_path'])) exit(3);
$template = app(EmptyLegContractTemplateRegistry::class)->activate(
    EmptyLegContractTemplate::query()->findOrFail((int) $input['template_id']),
    (string) $input['scope'],
);
echo json_encode(['id' => (int) $template->id, 'status' => (string) $template->status], JSON_THROW_ON_ERROR);
