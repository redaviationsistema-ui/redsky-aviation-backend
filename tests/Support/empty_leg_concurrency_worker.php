<?php

use App\Modelos\Reserva;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\EmptyLegs\EmptyLegAircraftProtection;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$target = DB::selectOne('select current_database() as name, inet_server_addr() is null as socket');
if (! $app->environment('testing') || $target->name !== 'empty_legs_5a_concurrency' || ! $target->socket) {
    exit(2);
}

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
DB::selectOne("select set_config('application_name', ?, false)", [$input['name']]);

if (isset($input['reservation_id'])) {
    try {
        $block = DB::transaction(fn () => app(AircraftAvailabilityService::class)
            ->blockAircraftForPaidReservation(Reserva::query()->findOrFail($input['reservation_id'])), 3);
        echo json_encode(['status' => 201, 'block_id' => $block->id]);
    } catch (RuntimeException $exception) {
        if (! EmptyLegAircraftProtection::isConflict($exception)
            && $exception->getMessage() !== 'Esta aeronave ya no está disponible para el horario seleccionado.') {
            throw $exception;
        }
        echo json_encode(['status' => 409, 'code' => EmptyLegAircraftProtection::isConflict($exception) ? EmptyLegAircraftProtection::CONFLICT : null]);
    }

    exit;
}

$request = Request::create('/api/v1/client/empty-legs/'.$input['leg_id'].'/bookings', 'POST', server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
    'HTTP_IDEMPOTENCY_KEY' => $input['key'],
], content: json_encode(['quantity' => $input['quantity']]));
$kernel = $app->make(HttpKernel::class);
$response = $kernel->handle($request);
$body = json_decode($response->getContent(), true);
echo json_encode([
    'status' => $response->getStatusCode(),
    'booking_id' => $body['booking']['id'] ?? null,
    'inventory' => $body['inventory'] ?? null,
    'code' => $body['code'] ?? null,
]);
