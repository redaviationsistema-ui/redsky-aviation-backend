<?php

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Modelos\Reserva;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\EmptyLegs\EmptyLegAircraftProtection;
use App\Servicios\EmptyLegs\EmptyLegBookingService;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegRefundService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\ConcurrentFakeEmptyLegPaymentGateway;
use Tests\Support\A1PreparedSchemaGuard;
use Tests\Support\TestDatabaseIsolationGuard;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
A1PreparedSchemaGuard::installConsoleKernel($app);
$app->make(ConsoleKernel::class)->bootstrap();

$target = DB::selectOne('select current_database() as name, current_user as user_name, current_setting(\'port\')::integer as port, current_setting(\'data_directory\') as data_directory, host(inet_server_addr()) as host, inet_server_addr() is null as socket');
$expectedDatabase = getenv('EMPTY_LEG_CONCURRENCY_DATABASE') ?: 'empty_legs_8a_concurrency';
if (A1PreparedSchemaGuard::enabled()) {
    try {
        TestDatabaseIsolationGuard::assertAllowed(app()->environment(), config('database'), getenv('A1_PGSQL_ISOLATED') ?: null);
        A1PreparedSchemaGuard::assertLaravelApplication($app);
    } catch (\Throwable) {
        exit(2);
    }
}
$tcpA1 = getenv('EMPTY_LEG_CONCURRENCY_TCP_A1') === '1';
if (! $app->environment('testing') || $target->name !== $expectedDatabase
    || ($tcpA1 && ($target->name !== 'skygroup_a1_charter_test_fresh' || $target->user_name !== 'skygroup_a1_test'
        || $target->host !== '127.0.0.1' || (int) $target->port !== 55433
        || $target->data_directory !== '/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data' || $target->socket))
    || (! $tcpA1 && ! $target->socket)) {
    exit(2);
}
if ($expectedDatabase === 'phase_g_empty_legs_concurrency'
    && ($target->user_name !== 'phase_g_test'
        || (int) $target->port !== 55434
        || $target->data_directory !== '/tmp/phase_g_uber_20261217_pgdata')) {
    exit(2);
}

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
DB::selectOne("select set_config('application_name', ?, false)", [$input['name']]);

if (getenv('EMPTY_LEG_PAYMENT_RACE_FAKE') === 'true') {
    config([
        'app.env' => 'testing',
        'empty_legs.bookings_enabled' => true,
        'empty_legs.payments_enabled' => true,
        'empty_legs.live_payments_enabled' => true,
        'empty_legs.balance_due_days' => 30,
        'services.stripe.secret' => 'sk_live_concurrencyfake',
        'services.stripe.publishable' => 'pk_live_concurrencyfake',
        'services.stripe.webhook_secret' => 'whsec_live_concurrency_fake',
    ]);
    app()->instance(EmptyLegPaymentGateway::class, new ConcurrentFakeEmptyLegPaymentGateway);
    if (isset($input['financial_admin_user_id'])) {
        config(['empty_legs.financial_admin_user_ids' => [(int) $input['financial_admin_user_id']]]);
    }
}

if (isset($input['permanent_delete_id'])) {
    $request = Request::create('/api/v1/operator/empty-legs/'.$input['permanent_delete_id'].'/permanent', 'DELETE', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$input['provider_token'],
    ], content: json_encode(['confirmation' => 'ELIMINAR']));
    $response = $app->make(HttpKernel::class)->handle($request);
    echo json_encode(['status' => $response->getStatusCode()]);
    exit;
}

if (isset($input['publish_leg_id'])) {
    $request = Request::create('/api/v1/operator/empty-legs/'.$input['publish_leg_id'].'/publish', 'POST', server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$input['provider_token'],
    ]);
    $response = $app->make(HttpKernel::class)->handle($request);
    echo json_encode(['status' => $response->getStatusCode()]);
    exit;
}

if (isset($input['refund_payment_uuid'])) {
    $request = Request::create('/api/v1/admin/empty-leg-payments/'.$input['refund_payment_uuid'].'/refunds', 'POST',
        ['amount_minor' => $input['amount_minor'], 'reason' => 'Concurrent finance refund request'], server: [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
            'HTTP_IDEMPOTENCY_KEY' => $input['key'],
        ]);
    $response = $app->make(HttpKernel::class)->handle($request);
    $body = json_decode($response->getContent(), true);
    echo json_encode(['status' => $response->getStatusCode(), 'refund_id' => $body['refund']['id'] ?? null,
        'code' => $body['code'] ?? null, 'message' => $body['message'] ?? null]);
    exit;
}

if (isset($input['payment_booking_id'])) {
    $request = Request::create('/api/v1/client/empty-leg-bookings/'.$input['payment_booking_id'].'/payment-intents', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
        'HTTP_IDEMPOTENCY_KEY' => $input['key'],
    ], content: json_encode(['purpose' => $input['purpose']]));
    $response = $app->make(HttpKernel::class)->handle($request);
    $body = json_decode($response->getContent(), true);
    echo json_encode([
        'status' => $response->getStatusCode(),
        'payment_id' => $body['payment']['id'] ?? null,
        'code' => $body['code'] ?? null,
        'message' => $body['message'] ?? null,
        'reasons' => $body['reasons'] ?? [],
    ]);

    exit;
}

if (isset($input['payment_event_attempt_uuid'])) {
    $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $input['payment_event_attempt_uuid'])->firstOrFail();
    $intent = (object) [
        'id' => $attempt->stripe_payment_intent_id,
        'status' => 'succeeded',
        'amount' => (int) $attempt->amount_requested_minor,
        'amount_received' => (int) $attempt->amount_requested_minor,
        'currency' => strtolower((string) $attempt->currency),
        'livemode' => (bool) $attempt->livemode,
        'created' => now('UTC')->timestamp,
        'metadata' => (object) [
            'domain' => 'empty_leg', 'booking_id' => (string) $attempt->booking_id,
            'payment_attempt_id' => (string) $attempt->uuid, 'purpose' => $attempt->purpose->value,
            'payment_mode' => (string) $attempt->stripe_mode,
            'financial_scope' => (string) $attempt->financial_scope,
        ],
    ];
    app(EmptyLegPaymentWebhookService::class)->applyIntent(
        $intent, 'payment_intent.succeeded', $input['event_id'], now('UTC')->timestamp, 'concurrency_test',
    );
    echo json_encode(['status' => 200]);

    exit;
}

if (isset($input['reconcile_booking_id'])) {
    $request = Request::create('/api/v1/client/empty-leg-bookings/'.$input['reconcile_booking_id'].'/payments/'.$input['attempt_uuid'].'/reconcile', 'POST', server: [
        'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
    ]);
    $response = $app->make(HttpKernel::class)->handle($request);
    $body = json_decode($response->getContent(), true);
    echo json_encode(['status' => $response->getStatusCode(), 'code' => $body['code'] ?? null]);

    exit;
}

if (isset($input['expire_booking_id'])) {
    app(EmptyLegBookingService::class)->expire();
    echo json_encode(['status' => 200, 'booking_status' => EmptyLegBooking::query()->findOrFail($input['expire_booking_id'])->status->value]);

    exit;
}

if (isset($input['cancel_booking_id'])) {
    $booking = EmptyLegBooking::query()->findOrFail($input['cancel_booking_id']);
    try {
        app(EmptyLegBookingService::class)->cancel((int) $booking->client_id, (int) $booking->id, 'concurrency test');
        echo json_encode(['status' => 200, 'booking_status' => $booking->fresh()->status->value]);
    } catch (HttpResponseException|HttpExceptionInterface $exception) {
        $status = $exception instanceof HttpResponseException
            ? $exception->getResponse()->getStatusCode()
            : $exception->getStatusCode();
        echo json_encode(['status' => $status, 'booking_status' => $booking->fresh()->status->value]);
    }

    exit;
}

if (isset($input['refund_id'])) {
    app(EmptyLegRefundService::class)->process((int) $input['refund_id']);
    $refund = EmptyLegRefund::query()->findOrFail($input['refund_id']);
    echo json_encode(['status' => 200, 'refund_status' => $refund->status->value]);

    exit;
}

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
    'message' => $body['message'] ?? null,
]);
