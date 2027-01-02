<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\PaymentIntent as StripePaymentIntent;
use Tests\TestCase;

class StripeFlightCheckoutFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // This suite explicitly exercises Stripe creation using mocked SDK aliases.
        config([
            'charter_payments.payment_writes_enabled' => true,
            'charter_payments.test_payments_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_backend_checkout',
            'services.stripe.test_publishable' => 'pk_test_backendcheckout',
            'services.stripe.test_webhook_secret' => 'whsec_backend_checkout',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_closed_charter_write_switch_blocks_checkout_intent_and_wire_creation(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config(['charter_payments.payment_writes_enabled' => false]);

        foreach ([
            ['/api/v1/cliente/stripe/payment-intent', []],
            ['/api/v1/cliente/stripe/checkout/create', [
                'success_url' => 'https://example.test/success',
                'cancel_url' => 'https://example.test/cancel',
            ]],
            ['/api/v1/cliente/stripe/wire-intent', []],
        ] as [$path, $extra]) {
            $this->withToken($context['token'])
                ->postJson($path, ['flight_request_id' => $context['flightRequest']->id, ...$extra])
                ->assertStatus(423)
                ->assertJsonPath('code', 'PAYMENT_WRITES_DISABLED');
        }

        $this->assertDatabaseMissing('charter_payment_operations', ['reservation_id' => $context['reservation']->id]);
        $this->assertSame(0, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    public function test_closed_switch_does_not_replay_uncertain_persisted_operation_to_stripe(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        $service = app(\App\Servicios\Pagos\CharterPaymentOperationService::class);
        $payload = ['amount' => 1599000, 'currency' => 'usd'];
        $created = $service->acquire($context['reservation'], $context['flightRequest'], $context['user']->id,
            'payment_intent', 1599000, 'USD', $payload);
        self::assertTrue($created['should_call_stripe']);
        $operation = $created['operation'];
        $operation->forceFill(['state' => 'uncertain', 'last_attempt_at' => now()->subMinutes(5)])->save();

        config(['charter_payments.payment_writes_enabled' => false]);
        $recovery = $service->acquire($context['reservation'], $context['flightRequest'], $context['user']->id,
            'payment_intent', 1599000, 'USD', $payload);

        self::assertSame('PAYMENT_WRITES_DISABLED', $recovery['conflict']);
        self::assertSame('uncertain', $operation->fresh()->state);
        self::assertSame(1, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->count());
        self::assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    public function test_render_test_policy_does_not_require_a_per_user_authorization_record(): void
    {
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        CharterTestPaymentAuthorization::query()->where('user_id', $context['user']->id)->delete();

        $scope = app(\App\Servicios\Pagos\CharterStripeModeResolver::class)
            ->forNewOperation($context['reservation']->fresh(), $context['user']->id);

        self::assertSame('test', $scope['mode']);
        self::assertFalse($scope['livemode']);
        self::assertNull($scope['authorization_id']);
        $this->assertDatabaseMissing('charter_test_payment_authorizations', ['user_id' => $context['user']->id]);
    }

    public function test_create_checkout_returns_checkout_url_and_updates_pending_state(): void
    {
        $this->seed();
        $this->configureStripe();

        $context = $this->createFlightPaymentContext();
        CharterTestPaymentAuthorization::query()->where('user_id', $context['user']->id)->delete();

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $parameters) use ($context): bool {
                return data_get($parameters, 'line_items.0.price_data.unit_amount') === 1599000
                    && CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->where('state', 'creating')->exists()
                    && Pago::query()->where('reservation_id', $context['reservation']->id)->count() === 1;
            }), Mockery::on(function (array $options): bool {
                return str_starts_with((string) ($options['idempotency_key'] ?? ''), 'charter-reservation-');
            }))
            ->andReturnUsing(fn (array $parameters): object => $this->makeCreatedCheckoutResponse(
                'cs_test_reservation_create', $parameters,
            ));

        $response = $this
            ->withHeader('Authorization', 'Bearer '.$context['token'])
            ->withHeader('Idempotency-Key', 'client-controlled-key-one')
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'contact_email' => $context['user']->email,
                'success_url' => 'https://example.com/success',
                'cancel_url' => 'https://example.com/cancel',
                'amount' => 1,
                'currency' => 'CAD',
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('checkout_session_id', 'cs_test_reservation_create')
            ->assertJsonPath(
                'checkout_url',
                'https://checkout.stripe.com/c/pay/cs_test_reservation_create',
            )
            ->assertJsonPath('reservation_id', $context['reservation']->id)
            ->assertJsonPath('payment_status', 'pending');

        $this->assertDatabaseHas('flight_requests', [
            'id' => $context['flightRequest']->id,
            'payment_method' => 'stripe_checkout',
            'payment_status' => 'pending',
            'stripe_checkout_session_id' => 'cs_test_reservation_create',
        ]);

        $this->assertDatabaseHas('payments', [
            'reservation_id' => $context['reservation']->id,
            'flight_request_id' => $context['flightRequest']->id,
            'provider' => 'stripe',
            'payment_type' => 'reservation',
            'status' => 'pending',
            'stripe_checkout_session_id' => 'cs_test_reservation_create',
        ]);
        $this->assertSame(1, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertDatabaseHas('charter_payment_operations', [
            'reservation_id' => $context['reservation']->id,
            'channel' => 'checkout',
            'state' => 'pending',
            'stripe_checkout_session_id' => 'cs_test_reservation_create',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_live_reservation_uses_the_shared_checkout_flow_with_mocked_live_credentials(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        config([
            'financial_environment.environment' => 'live',
            'charter_payments.mode' => 'live',
            'charter_payments.live_payments_enabled' => true,
            'services.stripe.secret' => 'sk_live_backend_checkout',
            'services.stripe.publishable' => 'pk_live_backendcheckout',
            'services.stripe.webhook_secret' => 'whsec_backend_checkout_live',
            'services.stripe.webhook_secret_mode' => 'live',
        ]);
        $context = $this->createFlightPaymentContext();
        $context['provider']->forceFill(['is_test' => false])->save();
        $context['aircraft']->forceFill(['is_test' => false])->save();
        $context['flightRequest']->forceFill(['is_test' => false])->save();
        $context['quote']->forceFill(['is_test' => false])->save();
        $context['reservation']->forceFill(['is_test' => false])->save();
        $context['reservation']->contract()->update(['is_test' => false]);

        Mockery::mock('alias:Stripe\\Checkout\\Session')
            ->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $parameters): bool {
                return data_get($parameters, 'metadata.payment_mode') === 'live';
            }), Mockery::on(fn (array $options): bool => str_starts_with(
                (string) ($options['idempotency_key'] ?? ''), 'charter-reservation-',
            )))
            ->andReturnUsing(fn (array $parameters): object => $this->makeCreatedCheckoutResponse(
                'cs_live_mocked_reservation', $parameters,
            ));

        $response = $this->withToken($context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'success_url' => 'https://example.com/success',
                'cancel_url' => 'https://example.com/cancel',
            ]);
        self::assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonPath('checkout_session_id', 'cs_live_mocked_reservation');

        $this->assertDatabaseHas('charter_payment_operations', [
            'reservation_id' => $context['reservation']->id,
            'stripe_mode' => 'live',
            'livemode' => true,
        ]);
    }

    public function test_checkout_preflight_returns_safe_configuration_code_before_creating_an_operation(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config(['services.stripe.test_webhook_secret_mode' => 'live']);

        $this->withToken($context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'success_url' => 'https://example.com/success',
                'cancel_url' => 'https://example.com/cancel',
            ])
            ->assertStatus(503)
            ->assertJsonPath('code', 'STRIPE_WEBHOOK_SECRET_MODE_MISMATCH')
            ->assertJsonPath('message', 'Stripe no está disponible para esta reserva. Contacta a soporte con el código de error.');

        $this->assertDatabaseMissing('charter_payment_operations', [
            'reservation_id' => $context['reservation']->id,
        ]);
    }

    public function test_payment_authorization_and_checkout_reject_a_stripe_key_from_the_other_mode(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config(['services.stripe.test_secret' => 'sk_live_wrong_mode_for_test']);

        $message = 'La configuración de pagos Stripe para el ambiente asignado no está disponible. No se inició ningún cobro; inténtalo más tarde o contacta a soporte.';

        $this->withToken($context['token'])
            ->getJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/payment-authorization')
            ->assertStatus(503)
            ->assertJsonPath('authorized', false)
            ->assertJsonPath('can_pay', false)
            ->assertJsonPath('code', 'STRIPE_SECRET_KEY_MODE_MISMATCH')
            ->assertJsonPath('message', $message);

        $this->withToken($context['token'])
            ->getJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/payment-availability')
            ->assertOk()
            ->assertJsonPath('can_pay', false)
            ->assertJsonPath('payments_available', false)
            ->assertJsonPath('code', 'STRIPE_SECRET_KEY_MODE_MISMATCH')
            ->assertJsonPath('message', $message);

        $this->withToken($context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'success_url' => 'https://example.com/success',
                'cancel_url' => 'https://example.com/cancel',
            ])
            ->assertStatus(503)
            ->assertJsonPath('code', 'STRIPE_SECRET_KEY_MODE_MISMATCH');

        $this->assertDatabaseMissing('charter_payment_operations', [
            'reservation_id' => $context['reservation']->id,
        ]);
        $this->assertSame(0, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    public function test_reservation_creation_preserves_a_complete_synthetic_test_scope(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config(['financial_environment.environment' => 'test']);
        $context['reservation']->forceFill(['is_test' => false])->save();

        app(\App\Servicios\Pagos\FinancialEnvironmentScopeService::class)
            ->markReservationScope($context['reservation']->fresh());

        self::assertTrue($context['reservation']->fresh()->is_test);
    }

    public function test_mixed_test_and_live_source_records_cannot_assign_test_reservation_scope(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config(['financial_environment.environment' => 'test']);
        $context['reservation']->forceFill(['is_test' => false])->save();
        $context['quote']->forceFill(['is_test' => false])->save();

        try {
            app(\App\Servicios\Pagos\FinancialEnvironmentScopeService::class)
                ->markReservationScope($context['reservation']->fresh());
            self::fail('Mixed financial source scope must fail closed.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            self::assertSame('CHARTER_TEST_RESERVATION_SOURCE_SCOPE_MISMATCH', $exception->getMessage());
        }

        self::assertFalse((bool) $context['reservation']->fresh()->is_test);
    }

    public function test_test_deployment_setting_does_not_promote_commercial_source_records(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config(['financial_environment.environment' => 'test']);
        foreach (['flightRequest', 'provider', 'aircraft', 'quote', 'reservation'] as $key) {
            $context[$key]->forceFill(['is_test' => false])->save();
        }

        app(\App\Servicios\Pagos\FinancialEnvironmentScopeService::class)
            ->markReservationScope($context['reservation']->fresh());

        self::assertFalse((bool) $context['reservation']->fresh()->is_test);
    }

    public function test_unmarked_reservation_in_test_named_deployment_is_not_silently_reclassified(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config([
            'financial_environment.environment' => 'test',
            'charter_payments.live_payments_enabled' => false,
        ]);
        foreach (['flightRequest', 'provider', 'aircraft', 'quote', 'reservation'] as $key) {
            $context[$key]->forceFill(['is_test' => false])->save();
        }

        try {
            app(\App\Servicios\Pagos\CharterStripeModeResolver::class)
                ->forNewOperation($context['reservation']->fresh(), $context['user']->id);
            self::fail('Unmarked commercial reservation must not be reclassified as TEST.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            self::assertSame('CHARTER_LIVE_PAYMENTS_DISABLED', $exception->getMessage());
        }
    }

    public function test_checkout_preflight_identifies_disabled_test_scope_without_creating_an_operation(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext();
        config(['charter_payments.test_payments_enabled' => false]);

        $this->withToken($context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'success_url' => 'https://example.com/success',
                'cancel_url' => 'https://example.com/cancel',
            ])
            ->assertStatus(503)
            ->assertJsonPath('code', 'CHARTER_TEST_PAYMENTS_DISABLED');

        $this->assertDatabaseMissing('charter_payment_operations', [
            'reservation_id' => $context['reservation']->id,
        ]);
    }

    #[RunInSeparateProcess]
    public function test_uncertain_checkout_recovers_with_same_server_key_and_single_payment_row(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        $keys = [];
        $attempt = 0;
        Mockery::mock('alias:Stripe\\Checkout\\Session')
            ->shouldReceive('create')
            ->twice()
            ->with(Mockery::type('array'), Mockery::on(function (array $options) use (&$keys): bool {
                $keys[] = $options['idempotency_key'] ?? null;
                return str_starts_with((string) ($options['idempotency_key'] ?? ''), 'charter-reservation-');
            }))
            ->andReturnUsing(function (array $parameters) use (&$attempt) {
                $attempt++;
                if ($attempt === 1) {
                    throw new \RuntimeException('Simulated timeout after request dispatch.');
                }

                return $this->makeCreatedCheckoutResponse('cs_test_recovered_operation', $parameters);
            });

        $payload = [
            'flight_request_id' => $context['flightRequest']->id,
            'success_url' => 'https://example.test/success',
            'cancel_url' => 'https://example.test/cancel',
        ];
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->withHeader('Idempotency-Key', 'client-key-first')
            ->postJson('/api/v1/cliente/stripe/checkout/create', $payload)
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENT_OPERATION_UNCERTAIN');

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->withHeader('Idempotency-Key', 'different-client-key')
            ->postJson('/api/v1/cliente/stripe/checkout/create', $payload)
            ->assertOk()
            ->assertJsonPath('checkout_session_id', 'cs_test_recovered_operation');

        self::assertCount(2, $keys);
        self::assertSame($keys[0], $keys[1]);
        self::assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertDatabaseHas('charter_payment_operations', [
            'reservation_id' => $context['reservation']->id,
            'state' => 'pending',
            'stripe_checkout_session_id' => 'cs_test_recovered_operation',
            'generation' => 1,
        ]);
    }

    #[RunInSeparateProcess]
    public function test_stale_uncertain_checkout_is_blocked_after_stripe_idempotency_retention_window(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        Mockery::mock('alias:Stripe\\Checkout\\Session')
            ->shouldReceive('create')->once()
            ->andThrow(new \RuntimeException('Simulated lost Stripe response.'));

        $payload = [
            'flight_request_id' => $context['flightRequest']->id,
            'success_url' => 'https://example.test/success', 'cancel_url' => 'https://example.test/cancel',
        ];
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', $payload)
            ->assertStatus(503);
        CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->update([
            'last_attempt_at' => now()->subHours(24),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_OPERATION_REQUIRES_RECONCILIATION');

        self::assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertDatabaseHas('charter_payment_operations', [
            'reservation_id' => $context['reservation']->id,
            'state' => 'uncertain',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_unidentified_legacy_pending_stripe_payment_blocks_new_charge(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        Pago::query()->create([
            'user_id' => $context['user']->id,
            'reservation_id' => $context['reservation']->id,
            'flight_request_id' => $context['flightRequest']->id,
            'payment_type' => 'reservation', 'amount' => '15990.00', 'currency' => 'USD',
            'provider' => 'stripe', 'status' => 'pending',
        ]);
        Mockery::mock('alias:Stripe\\PaymentIntent')->shouldNotReceive('create');
        Mockery::mock('alias:Stripe\\Checkout\\Session')->shouldNotReceive('create');

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/payment-intent', [
                'flight_request_id' => $context['flightRequest']->id,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_RECONCILIATION_REQUIRED');

        self::assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        self::assertSame('pending_payment', $context['reservation']->fresh()->status);
        self::assertSame('completed', $context['reservation']->fresh()->contract->docusign_status);
    }

    #[RunInSeparateProcess]
    public function test_checkout_retry_rotates_key_only_after_stripe_confirms_session_expired(): void
    {
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        $idempotencyKeys = [];
        $checkoutCreateCount = 0;
        $checkoutAlias = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkoutAlias->shouldReceive('create')->twice()
            ->with(Mockery::type('array'), Mockery::on(function (array $options) use (&$idempotencyKeys): bool {
                $idempotencyKeys[] = $options['idempotency_key'] ?? null;
                return str_starts_with((string) ($options['idempotency_key'] ?? ''), 'charter-reservation-');
            }))
            ->andReturnUsing(function (array $parameters) use (&$checkoutCreateCount): object {
                $checkoutCreateCount++;
                return $this->makeCreatedCheckoutResponse(
                    $checkoutCreateCount === 1 ? 'cs_test_expiring_a2' : 'cs_test_retried_a2',
                    $parameters,
                );
            });
        $checkoutAlias->shouldReceive('retrieve')->once()
            ->with(Mockery::on(fn (array $parameters): bool => ($parameters['id'] ?? null) === 'cs_test_expiring_a2'))
            ->andReturnUsing(function () use ($context): StripeCheckoutSession {
                $operation = CharterPaymentOperation::query()
                    ->where('reservation_id', $context['reservation']->id)
                    ->where('stripe_checkout_session_id', 'cs_test_expiring_a2')->firstOrFail();
                return $this->makeVerifiedCheckoutSession('cs_test_expiring_a2', $operation, 'expired');
            });

        $payload = [
            'flight_request_id' => $context['flightRequest']->id,
            'success_url' => 'https://example.test/success', 'cancel_url' => 'https://example.test/cancel',
        ];
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', $payload)
            ->assertOk()->assertJsonPath('checkout_session_id', 'cs_test_expiring_a2');
        $retryResponse = $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', $payload);
        $retryResponse
            ->assertOk()->assertJsonPath('checkout_session_id', 'cs_test_retried_a2');

        self::assertCount(2, $idempotencyKeys);
        self::assertNotSame($idempotencyKeys[0], $idempotencyKeys[1]);
        self::assertSame(2, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->count());
        self::assertSame(2, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->max('generation'));
        self::assertSame(2, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertDatabaseHas('payments', [
            'reservation_id' => $context['reservation']->id,
            'stripe_checkout_session_id' => 'cs_test_expiring_a2',
            'status' => 'cancelled',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_payment_intent_uses_server_identity_and_blocks_checkout_until_canceled(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        $intentKeys = [];
        $intentAlias = Mockery::mock('alias:Stripe\\PaymentIntent');
        $intentAlias->shouldReceive('create')->once()
            ->with(Mockery::type('array'), Mockery::on(function (array $options) use (&$intentKeys): bool {
                $intentKeys[] = $options['idempotency_key'] ?? null;
                return str_starts_with((string) ($options['idempotency_key'] ?? ''), 'charter-reservation-');
            }))
            ->andReturnUsing(fn (array $parameters): object => $this->makeCreatedPaymentIntentResponse(
                'pi_test_server_owned_a2', $parameters,
            ));
        $intent = $this->makeCreatedPaymentIntentResponse('pi_test_server_owned_a2', [
            'amount' => (int) round((float) $context['reservation']->commercial_snapshot['total_amount'] * 100),
            'currency' => strtolower((string) $context['reservation']->commercial_snapshot['currency']),
            'metadata' => ['payment_mode' => 'test', 'financial_product' => 'charter_reservation'],
        ]);
        $intentAlias->shouldReceive('retrieve')->twice()
            ->with('pi_test_server_owned_a2')
            ->andReturn($intent);
        Mockery::mock('alias:Stripe\\Checkout\\Session')->shouldNotReceive('create');

        $payload = ['flight_request_id' => $context['flightRequest']->id];
        $first = $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->withHeader('Idempotency-Key', 'client-key-one')
            ->postJson('/api/v1/cliente/stripe/payment-intent', $payload)
            ->assertOk()
            ->assertJsonPath('payment_intent_id', 'pi_test_server_owned_a2');
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->withHeader('Idempotency-Key', 'client-key-two')
            ->postJson('/api/v1/cliente/stripe/payment-intent', $payload)
            ->assertOk()
            ->assertJsonPath('payment_intent_id', 'pi_test_server_owned_a2');
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                ...$payload, 'success_url' => 'https://example.test/success', 'cancel_url' => 'https://example.test/cancel',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_CHANNEL_ALREADY_ACTIVE');

        self::assertCount(1, $intentKeys);
        self::assertSame(1, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->count());
        self::assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        self::assertSame('pi_test_server_owned_a2_secret_test', $first->json('client_secret'));
        self::assertNull(data_get(Pago::query()->where('reservation_id', $context['reservation']->id)->first()->gateway_response, 'client_secret'));
        $operation = CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->firstOrFail();
        self::assertSame('pi_test_server_owned_a2_secret_test', $operation->client_secret);
        self::assertNotSame(
            'pi_test_server_owned_a2_secret_test',
            DB::table('charter_payment_operations')->where('id', $operation->id)->value('client_secret'),
        );
    }

    #[RunInSeparateProcess]
    public function test_demo_system_principal_cannot_use_a_synthetic_contract_to_authorize_test_payment(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        $principal = CharterTestPaymentAuthorization::query()->create([
            'user_id' => $admin->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'verified_demo_environment_system_principal', 'authorized_at' => now(),
        ]);
        CharterTestPaymentAuthorization::query()->where('user_id', $context['user']->id)->delete();
        $context['provider']->forceFill(['is_test' => true])->save();
        $context['aircraft']->forceFill(['is_test' => true])->save();
        $context['flightRequest']->forceFill(['is_test' => true])->save();
        $context['quote']->forceFill(['is_test' => true])->save();
        $context['reservation']->forceFill(['is_test' => true])->save();
        $context['reservation']->contract->forceFill(['is_test' => true, 'docusign_envelope_id' => null])->save();
        config(['financial_environment.environment' => 'demo', 'financial_environment.demo_system_admin_user_id' => $admin->id,
            'charter_payments.test_payments_enabled' => true, 'charter_payments.payment_writes_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_demo_payment_only',
            'services.stripe.test_publishable' => 'pk_test_demopaymentonly',
            'services.stripe.test_webhook_secret' => 'whsec_demo_payment_only',
            'services.stripe.test_webhook_secret_mode' => 'test']);
        $identity = $this->createMock(FinancialEnvironmentIdentityResolver::class);
        $identity->method('demoIdentity')->willReturn(['verified' => true, 'reasons' => []]);
        $this->app->instance(FinancialEnvironmentIdentityResolver::class, $identity);

        $authorization = $this->withToken($context['token'])
            ->getJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/payment-authorization')
            ->assertStatus(409)
            ->assertJsonPath('authorized', false);
        self::assertContains('CONTRACT_NOT_COMPLETED', $authorization->json('blocking_reasons'));
        $this->assertDatabaseMissing('charter_test_payment_authorizations', ['user_id' => $context['user']->id]);
        $this->assertDatabaseMissing('charter_payment_operations', ['reservation_id' => $context['reservation']->id]);
    }

    #[RunInSeparateProcess]
    public function test_payment_intent_gets_new_generation_only_after_cancellation_is_confirmed(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        $keys = [];
        $intentAlias = Mockery::mock('alias:Stripe\\PaymentIntent');
        $attempt = 0;
        $intentAlias->shouldReceive('create')->twice()
            ->with(Mockery::type('array'), Mockery::on(function (array $options) use (&$keys): bool {
                $keys[] = $options['idempotency_key'] ?? null;
                return str_starts_with((string) ($options['idempotency_key'] ?? ''), 'charter-reservation-');
            }))
            ->andReturnUsing(function (array $parameters) use (&$attempt): object {
                $attempt++;
                return $this->makeCreatedPaymentIntentResponse(
                    $attempt === 1 ? 'pi_test_cancelled_a2' : 'pi_test_retried_a2', $parameters,
                );
            });
        $intentAlias->shouldReceive('retrieve')->once()->with('pi_test_cancelled_a2')
            ->andReturnUsing(function () use ($context): object {
                $operation = CharterPaymentOperation::query()
                    ->where('reservation_id', $context['reservation']->id)
                    ->where('stripe_payment_intent_id', 'pi_test_cancelled_a2')->firstOrFail();
                return $this->makeVerifiedPaymentIntent('pi_test_cancelled_a2', $operation, 'canceled');
            });

        $payload = ['flight_request_id' => $context['flightRequest']->id];
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/payment-intent', $payload)
            ->assertOk()->assertJsonPath('payment_intent_id', 'pi_test_cancelled_a2');
        $retryResponse = $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/payment-intent', $payload)
            ;
        $retryResponse
            ->assertOk()->assertJsonPath('payment_intent_id', 'pi_test_retried_a2');

        self::assertCount(2, $keys);
        self::assertNotSame($keys[0], $keys[1]);
        self::assertSame(2, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->count());
        self::assertSame(2, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->max('generation'));
        self::assertSame(2, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertDatabaseHas('payments', [
            'reservation_id' => $context['reservation']->id,
            'stripe_payment_intent_id' => 'pi_test_cancelled_a2',
            'status' => 'cancelled',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_financial_review_blocks_payment_intent_and_checkout_before_stripe_creation(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        Pago::query()->create([
            'user_id' => $context['user']->id,
            'reservation_id' => $context['reservation']->id,
            'flight_request_id' => $context['flightRequest']->id,
            'payment_type' => 'reservation',
            'amount' => '100.00',
            'currency' => 'USD',
            'provider' => 'stripe',
            'status' => 'paid',
            'stripe_payment_intent_id' => 'pi_partial_review',
        ]);

        $intentAlias = Mockery::mock('alias:Stripe\\PaymentIntent');
        $intentAlias->shouldNotReceive('create');
        $checkoutAlias = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkoutAlias->shouldNotReceive('create');

        foreach ([
            ['/api/v1/cliente/stripe/payment-intent', []],
            ['/api/v1/cliente/stripe/checkout/create', [
                'success_url' => 'https://example.test/success',
                'cancel_url' => 'https://example.test/cancel',
            ]],
        ] as [$path, $extra]) {
            $this->withHeader('Authorization', 'Bearer '.$context['token'])
                ->postJson($path, ['flight_request_id' => $context['flightRequest']->id, ...$extra])
                ->assertStatus(409)
                ->assertJsonPath('code', 'FINANCIAL_REVIEW_REQUIRED')
                ->assertJsonFragment(['FINANCIAL_REVIEW_REQUIRED']);
        }

        $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertSame('pending_payment', $context['reservation']->fresh()->status);
        $this->assertSame('completed', $context['reservation']->fresh()->contract->docusign_status);
    }

    #[RunInSeparateProcess]
    public function test_invalid_commercial_snapshot_blocks_both_stripe_creation_endpoints(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        $context['reservation']->update([
            'commercial_snapshot' => ['total_amount' => '1.00', 'currency' => 'USD'],
            'commercial_snapshot_hash' => 'invalid-hash',
        ]);

        Mockery::mock('alias:Stripe\\PaymentIntent')->shouldNotReceive('create');
        Mockery::mock('alias:Stripe\\Checkout\\Session')->shouldNotReceive('create');

        foreach ([
            ['/api/v1/cliente/stripe/payment-intent', []],
            ['/api/v1/cliente/stripe/checkout/create', [
                'success_url' => 'https://example.test/success',
                'cancel_url' => 'https://example.test/cancel',
            ]],
        ] as [$path, $extra]) {
            $this->withHeader('Authorization', 'Bearer '.$context['token'])
                ->postJson($path, ['flight_request_id' => $context['flightRequest']->id, ...$extra])
                ->assertStatus(409)
                ->assertJsonPath('code', 'INVALID_COMMERCIAL_SNAPSHOT')
                ->assertJsonPath('blocking_reasons.0', 'COMMERCIAL_SNAPSHOT_INVALID')
                ->assertJsonPath('message', 'El snapshot comercial de la reserva no superó la validación de integridad.');
        }

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/pagar', [
                'transaction_reference' => 'must-not-be-stored',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_COMMERCIAL_SNAPSHOT')
            ->assertJsonPath('blocking_reasons.0', 'COMMERCIAL_SNAPSHOT_INVALID');

        $this->assertSame(0, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertSame('pending_payment', $context['reservation']->fresh()->status);
        $this->assertSame('completed', $context['reservation']->fresh()->contract->docusign_status);
    }

    public static function financialReviewScenarios(): array
    {
        return [
            'two different paid PaymentIntents' => [[['pi_a', '15990.00', 'USD', 'paid'], ['pi_b', '15990.00', 'USD', 'paid']]],
            'partial payment' => [[['pi_partial', '100.00', 'USD', 'paid']]],
            'overpayment' => [[['pi_over', '16000.00', 'USD', 'paid']]],
            'currency mismatch' => [[['pi_currency', '15990.00', 'MXN', 'paid']]],
            'missing financial identity' => [[['', '15990.00', 'USD', 'paid']]],
            'refunded payment' => [[['pi_refunded', '15990.00', 'USD', 'refunded']]],
            'shared identity with different amounts' => [[['pi_shared_amount', '15990.00', 'USD', 'paid'], ['pi_shared_amount', '100.00', 'USD', 'paid']]],
            'shared identity with different currencies' => [[['pi_shared_currency', '15990.00', 'USD', 'paid'], ['pi_shared_currency', '15990.00', 'MXN', 'paid']]],
            'reservation and snapshot currency mismatch' => [[['__reservation_currency_mismatch__', '0.00', 'USD', 'pending']]],
        ];
    }

    #[DataProvider('financialReviewScenarios')]
    #[RunInSeparateProcess]
    public function test_financial_review_blocks_all_reservation_payment_routes_before_writes(array $records): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();

        foreach ($records as [$intentId, $amount, $currency, $status]) {
            if ($intentId === '__reservation_currency_mismatch__') {
                app(\App\Servicios\Reservas\CommercialSnapshotService::class)->persistIfMissing($context['reservation']->fresh());
                $context['reservation']->update(['currency' => 'MXN']);
                continue;
            }
            Pago::query()->create([
                'user_id' => $context['user']->id,
                'reservation_id' => $context['reservation']->id,
                'flight_request_id' => $context['flightRequest']->id,
                'payment_type' => 'reservation',
                'amount' => $amount,
                'currency' => $currency,
                'provider' => 'stripe',
                'status' => $status,
                'stripe_payment_intent_id' => $intentId !== '' ? $intentId : null,
            ]);
        }

        Mockery::mock('alias:Stripe\\PaymentIntent')->shouldNotReceive('create');
        Mockery::mock('alias:Stripe\\Checkout\\Session')->shouldNotReceive('create');
        $expectedPayments = Pago::query()->where('reservation_id', $context['reservation']->id)->count();
        $headers = ['Authorization' => 'Bearer '.$context['token']];

        $this->withHeaders($headers)->postJson('/api/v1/cliente/stripe/payment-intent', [
            'flight_request_id' => $context['flightRequest']->id,
        ])->assertStatus(409)->assertJsonPath('code', 'FINANCIAL_REVIEW_REQUIRED')->assertJsonFragment(['FINANCIAL_REVIEW_REQUIRED']);

        $this->withHeaders($headers)->postJson('/api/v1/cliente/stripe/checkout/create', [
            'flight_request_id' => $context['flightRequest']->id,
            'success_url' => 'https://example.test/success', 'cancel_url' => 'https://example.test/cancel',
        ])->assertStatus(409)->assertJsonPath('code', 'FINANCIAL_REVIEW_REQUIRED')->assertJsonFragment(['FINANCIAL_REVIEW_REQUIRED']);

        $this->withHeaders($headers)->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/pagar', [
            'transaction_reference' => 'client-submitted-reference',
        ])->assertStatus(409)->assertJsonPath('code', 'FINANCIAL_REVIEW_REQUIRED')->assertJsonFragment(['FINANCIAL_REVIEW_REQUIRED']);

        $this->withHeaders($headers)->getJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/payment-authorization')
            ->assertStatus(409)->assertJsonPath('blocking_reasons.0', 'FINANCIAL_REVIEW_REQUIRED');

        $this->assertSame($expectedPayments, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertSame('pending_payment', $context['reservation']->fresh()->status);
        $this->assertSame('completed', $context['reservation']->fresh()->contract->docusign_status);
        $this->assertSame('pending', $context['flightRequest']->fresh()->payment_status);
    }

    #[RunInSeparateProcess]
    public function test_another_client_cannot_create_intent_or_checkout_for_the_request(): void
    {
        config()->set('logging.default', 'null');
        $this->seed();
        $this->configureStripe();
        $context = $this->createFlightPaymentContext();
        $other = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $otherToken = TokenApi::issue($other, 'other-client-stripe-test');

        Mockery::mock('alias:Stripe\\PaymentIntent')->shouldNotReceive('create');
        Mockery::mock('alias:Stripe\\Checkout\\Session')->shouldNotReceive('create');

        foreach ([
            ['/api/v1/cliente/stripe/payment-intent', []],
            ['/api/v1/cliente/stripe/checkout/create', [
                'success_url' => 'https://example.test/success',
                'cancel_url' => 'https://example.test/cancel',
            ]],
        ] as [$path, $extra]) {
            $this->withHeader('Authorization', 'Bearer '.$otherToken)
                ->postJson($path, ['flight_request_id' => $context['flightRequest']->id, ...$extra])
                ->assertForbidden();
        }

        $this->assertSame(0, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertSame('pending_payment', $context['reservation']->fresh()->status);
    }

    public function test_create_checkout_reuses_existing_pending_session_instead_of_creating_another_one(): void
    {
        $this->seed();
        $this->configureStripe();

        $context = $this->createFlightPaymentContext(
            checkoutSessionId: 'cs_test_reservation_reused',
        );

        $operation = $this->createPendingCheckoutOperation($context, 'cs_test_reservation_reused');

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('retrieve')
            ->once()
            ->with([
                'id' => 'cs_test_reservation_reused',
                'expand' => ['payment_intent'],
            ])
            ->andReturn($this->makeVerifiedCheckoutSession('cs_test_reservation_reused', $operation, 'open'));
        $sessionAlias->shouldReceive('create')->never();

        $response = $this
            ->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'contact_email' => $context['user']->email,
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('reused_checkout', true)
            ->assertJsonPath('checkout_session_id', 'cs_test_reservation_reused')
            ->assertJsonPath(
                'checkout_url',
                'https://checkout.stripe.com/c/pay/cs_test_reservation_reused',
            );

        $this->assertSame(1, Pago::query()->where('flight_request_id', $context['flightRequest']->id)->count());
    }

    public function test_create_checkout_does_not_reuse_expired_session_and_creates_a_new_one(): void
    {
        $this->seed();
        $this->configureStripe();

        $context = $this->createFlightPaymentContext(
            checkoutSessionId: 'cs_test_reservation_expired',
        );

        $this->createPendingCheckoutOperation($context, 'cs_test_reservation_expired');

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('retrieve')
            ->once()
            ->with([
                'id' => 'cs_test_reservation_expired',
                'expand' => ['payment_intent'],
            ])
            ->andReturnUsing(function () use ($context): StripeCheckoutSession {
                $operation = CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)
                    ->where('stripe_checkout_session_id', 'cs_test_reservation_expired')->firstOrFail();
                return $this->makeVerifiedCheckoutSession('cs_test_reservation_expired', $operation, 'expired');
            });
        $sessionAlias
            ->shouldReceive('create')
            ->once()
            ->andReturnUsing(fn (array $parameters): object => $this->makeCreatedCheckoutResponse(
                'cs_test_reservation_regenerated', $parameters,
            ));

        $response = $this
            ->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'contact_email' => $context['user']->email,
                'success_url' => 'https://example.com/success',
                'cancel_url' => 'https://example.com/cancel',
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('checkout_session_id', 'cs_test_reservation_regenerated')
            ->assertJsonPath(
                'checkout_url',
                'https://checkout.stripe.com/c/pay/cs_test_reservation_regenerated',
            );
        $this->assertNotTrue((bool) $response->json('reused_checkout'));
    }

    public function test_create_checkout_allows_clients_to_pay_when_conflict_is_only_their_own_hold(): void
    {
        $this->seed();
        $this->configureStripe();

        $context = $this->createFlightPaymentContext();

        AircraftAvailabilityBlock::query()->create([
            'aircraft_id' => $context['aircraft']->id,
            'quote_id' => $context['quote']->id,
            'flight_request_id' => $context['flightRequest']->id,
            'reservation_id' => $context['reservation']->id,
            'user_id' => $context['user']->id,
            'start_datetime' => $context['flightRequest']->departure_datetime,
            'end_datetime' => $context['flightRequest']->departure_datetime->copy()->addHours(3),
            'hold_expires_at' => now()->addMinutes(15),
            'payment_status' => 'pending',
            'source' => 'quote_checkout',
            'status' => 'held',
            'reason' => 'Retencion propia activa para checkout.',
        ]);

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('create')
            ->once()
            ->andReturnUsing(fn (array $parameters): object => $this->makeCreatedCheckoutResponse(
                'cs_test_reservation_own_hold', $parameters,
            ));

        $this
            ->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/stripe/checkout/create', [
                'flight_request_id' => $context['flightRequest']->id,
                'contact_email' => $context['user']->email,
                'success_url' => 'https://example.com/success',
                'cancel_url' => 'https://example.com/cancel',
            ])
            ->assertOk()
            ->assertJsonPath('checkout_session_id', 'cs_test_reservation_own_hold');
    }

    public function test_success_returns_checkout_url_for_pending_checkout_recovery(): void
    {
        $this->seed();
        $this->configureStripe();

        $context = $this->createFlightPaymentContext(
            checkoutSessionId: 'cs_test_reservation_pending',
        );

        $operation = $this->createPendingCheckoutOperation($context, 'cs_test_reservation_pending');

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('retrieve')
            ->times(3)
            ->with([
                'id' => 'cs_test_reservation_pending',
                'expand' => ['payment_intent'],
            ])
            ->andReturn($this->makeVerifiedCheckoutSession('cs_test_reservation_pending', $operation, 'open'));

        $response = $this
            ->withHeader('Authorization', 'Bearer '.$context['token'])
            ->getJson('/api/v1/cliente/stripe/checkout/success?session_id=cs_test_reservation_pending&reservation_id='.$context['reservation']->id.'&flight_request_id='.$context['flightRequest']->id);

        $response
            ->assertOk()
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('reservation_id', $context['reservation']->id)
            ->assertJsonPath('flight_request_id', $context['flightRequest']->id)
            ->assertJsonPath(
                'checkout_url',
                'https://checkout.stripe.com/c/pay/cs_test_reservation_pending',
            )
            ->assertJsonPath('stripe_checkout_session_id', 'cs_test_reservation_pending')
            ->assertJsonPath('checkout_reusable', true)
            ->assertJsonPath('requires_new_checkout', false)
            ->assertJsonPath('stripe_checkout_status', 'open')
            ->assertJsonPath('stripe_checkout_payment_status', 'unpaid');
    }

    public function test_success_marks_expired_checkout_as_non_reusable(): void
    {
        $this->seed();
        $this->configureStripe();

        $context = $this->createFlightPaymentContext(
            checkoutSessionId: 'cs_test_reservation_expired_after_return',
        );

        $operation = $this->createPendingCheckoutOperation($context, 'cs_test_reservation_expired_after_return');

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('retrieve')
            ->times(3)
            ->with([
                'id' => 'cs_test_reservation_expired_after_return',
                'expand' => ['payment_intent'],
            ])
            ->andReturn($this->makeVerifiedCheckoutSession(
                'cs_test_reservation_expired_after_return', $operation, 'expired',
            ));

        $response = $this
            ->withHeader('Authorization', 'Bearer '.$context['token'])
            ->getJson('/api/v1/cliente/stripe/checkout/success?session_id=cs_test_reservation_expired_after_return&reservation_id='.$context['reservation']->id.'&flight_request_id='.$context['flightRequest']->id);

        $response
            ->assertOk()
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('checkout_url', null)
            ->assertJsonPath('checkout_reusable', false)
            ->assertJsonPath('requires_new_checkout', true)
            ->assertJsonPath('stripe_checkout_status', 'expired')
            ->assertJsonPath('stripe_checkout_payment_status', 'unpaid');
    }

    public function test_success_reports_test_checkout_simulation_without_settling_reservation(): void
    {
        $this->seed();
        $context = $this->createFlightPaymentContext(
            checkoutSessionId: 'cs_test_reservation_paid',
        );
        $operation = $this->createPendingCheckoutOperation(
            $context, 'cs_test_reservation_paid', 'pi_test_reservation_paid',
        );
        $operation->forceFill([
            'state' => 'succeeded',
            'response_payload' => [
                ...$operation->response_payload,
                'test_result' => ['result' => 'simulated_success', 'commercial_settlement' => false],
            ],
            'completed_at' => now(),
        ])->save();

        $response = $this
            ->withHeader('Authorization', 'Bearer '.$context['token'])
            ->getJson('/api/v1/cliente/stripe/checkout/success?session_id=cs_test_reservation_paid&reservation_id='.$context['reservation']->id.'&flight_request_id='.$context['flightRequest']->id);

        $response
            ->assertOk()
            ->assertJsonPath('payment_mode', 'test')
            ->assertJsonPath('is_test_payment', true)
            ->assertJsonPath('test_payment_status', 'succeeded')
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('booking_status', 'pending_payment')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('reservation_id', $context['reservation']->id)
            ->assertJsonPath('flight_request_id', $context['flightRequest']->id);

        $this->assertDatabaseHas('payments', [
            'reservation_id' => $context['reservation']->id,
            'flight_request_id' => $context['flightRequest']->id,
            'provider' => 'stripe',
            'status' => 'pending',
            'stripe_checkout_session_id' => 'cs_test_reservation_paid',
            'stripe_payment_intent_id' => 'pi_test_reservation_paid',
        ]);
        $this->assertDatabaseHas('reservations', [
            'id' => $context['reservation']->id,
            'status' => 'pending_payment',
        ]);
        $this->assertDatabaseHas('flight_requests', [
            'id' => $context['flightRequest']->id,
            'payment_status' => 'pending',
        ]);
        $this->assertDatabaseMissing('commissions', ['reservation_id' => $context['reservation']->id]);
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->getJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/payment-authorization')
            ->assertOk()
            ->assertJsonPath('authorized', false)
            ->assertJsonPath('can_pay', false)
            ->assertJsonPath('payment_state', 'test_simulation_completed')
            ->assertJsonPath('payment_completed', true)
            ->assertJsonPath('test_simulation_completed', true)
            ->assertJsonPath('balance_due_minor', 0)
            ->assertJsonPath('test_simulation.status', 'succeeded')
            ->assertJsonFragment(['CHARTER_TEST_SIMULATION_ALREADY_COMPLETED']);
    }

    public function test_completed_test_simulation_allows_a_new_live_generation_without_replaying_test(): void
    {
        $this->seed();
        config([
            'financial_environment.environment' => 'test',
            'charter_payments.test_payments_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_backend_checkout',
            'services.stripe.test_publishable' => 'pk_test_backendcheckout',
        ]);
        $context = $this->createFlightPaymentContext();
        $service = app(\App\Servicios\Pagos\CharterPaymentOperationService::class);
        $created = $service->acquire($context['reservation'], $context['flightRequest'], $context['user']->id,
            'checkout', 1599000, 'USD', ['mode' => 'payment', 'line_items' => []]);
        $old = $created['operation'];
        $old->forceFill([
            'state' => 'succeeded',
            'stripe_checkout_session_id' => 'cs_test_completed_simulation',
            'response_payload' => ['test_result' => [
                'result' => 'simulated_success', 'commercial_settlement' => false,
                'amount_received_minor' => 1599000, 'currency' => 'USD',
            ]],
        ])->save();

        // Model the owner later changing the centrally configured server policy.
        $context['provider']->forceFill(['is_test' => false])->save();
        $context['aircraft']->forceFill(['is_test' => false])->save();
        $context['flightRequest']->forceFill(['is_test' => false])->save();
        $context['quote']->forceFill(['is_test' => false])->save();
        $context['reservation']->forceFill(['is_test' => false])->save();
        $context['reservation']->contract()->update(['is_test' => false]);
        config([
            'financial_environment.environment' => 'live',
            'charter_payments.mode' => 'live',
            'charter_payments.live_payments_enabled' => true,
            'services.stripe.secret' => 'sk_live_backend_checkout',
            'services.stripe.publishable' => 'pk_live_backendcheckout',
            'services.stripe.webhook_secret' => 'whsec_backend_checkout_live',
            'services.stripe.webhook_secret_mode' => 'live',
        ]);

        $result = $service->acquire($context['reservation']->fresh(), $context['flightRequest']->fresh(),
            $context['user']->id, 'checkout', 1599000, 'USD', ['mode' => 'payment', 'line_items' => []]);

        self::assertArrayHasKey('should_call_stripe', $result, json_encode($result));
        self::assertTrue($result['should_call_stripe']);
        self::assertSame(2, (int) $result['operation']->generation);
        self::assertSame('live', $result['operation']->stripe_mode);
        self::assertTrue($result['operation']->livemode);
        self::assertSame('succeeded', $old->fresh()->state);
        self::assertSame(2, CharterPaymentOperation::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    private function configureStripe(): void
    {
        config()->set('services.stripe.test_secret', 'sk_test_backend_checkout');
        config()->set('services.stripe.test_publishable', 'pk_test_backendcheckout');
        config()->set('services.stripe.test_webhook_secret', 'whsec_backend_checkout');
        config()->set('services.stripe.test_webhook_secret_mode', 'test');
    }

    private function makeCreatedCheckoutResponse(string $sessionId, array $parameters): object
    {
        return (object) [
            'id' => $sessionId,
            'url' => 'https://checkout.stripe.com/c/pay/'.$sessionId,
            'amount_total' => (int) data_get($parameters, 'line_items.0.price_data.unit_amount', 0),
            'currency' => (string) data_get($parameters, 'line_items.0.price_data.currency', ''),
            'livemode' => (string) data_get($parameters, 'metadata.payment_mode', '') === 'live',
            'metadata' => (object) (array) ($parameters['metadata'] ?? []),
        ];
    }

    private function makeCreatedPaymentIntentResponse(string $intentId, array $parameters): object
    {
        return (object) [
            'id' => $intentId,
            'client_secret' => $intentId.'_secret_test',
            'status' => 'requires_payment_method',
            'amount' => (int) ($parameters['amount'] ?? 0),
            'currency' => (string) ($parameters['currency'] ?? ''),
            'livemode' => (string) data_get($parameters, 'metadata.payment_mode', '') === 'live',
            'metadata' => (object) (array) ($parameters['metadata'] ?? []),
        ];
    }

    private function makeVerifiedPaymentIntent(string $intentId, CharterPaymentOperation $operation, string $status): object
    {
        return (object) [
            'id' => $intentId,
            'client_secret' => $intentId.'_secret_test',
            'status' => $status,
            'amount' => (int) $operation->amount_minor,
            'currency' => strtolower((string) $operation->currency),
            'livemode' => (bool) $operation->livemode,
            'metadata' => (object) [
                'payment_mode' => $operation->stripe_mode,
                'financial_product' => 'charter_reservation',
            ],
        ];
    }

    private function makeVerifiedCheckoutSession(
        string $sessionId,
        CharterPaymentOperation $operation,
        string $status,
    ): StripeCheckoutSession {
        $session = new StripeCheckoutSession($sessionId);
        $session->id = $sessionId;
        $session->payment_status = 'unpaid';
        $session->status = $status;
        $session->url = 'https://checkout.stripe.com/c/pay/'.$sessionId;
        $session->amount_total = (int) $operation->amount_minor;
        $session->currency = strtolower((string) $operation->currency);
        $session->livemode = (bool) $operation->livemode;
        $session->metadata = (object) [
            'payment_mode' => $operation->stripe_mode,
            'financial_product' => 'charter_reservation',
        ];
        return $session;
    }

    private function makePaidCheckoutSession(
        string $sessionId,
        CharterPaymentOperation $operation,
        StripePaymentIntent $paymentIntent,
    ): StripeCheckoutSession {
        $session = new StripeCheckoutSession($sessionId);
        $session->id = $sessionId;
        $session->payment_status = 'paid';
        $session->status = 'complete';
        $session->url = 'https://checkout.stripe.com/c/pay/'.$sessionId;
        $session->amount_total = (int) $operation->amount_minor;
        $session->currency = strtolower((string) $operation->currency);
        $session->livemode = (bool) $operation->livemode;
        $session->payment_intent = $paymentIntent;
        $session->metadata = (object) [
            'payment_mode' => $operation->stripe_mode,
            'financial_product' => 'charter_reservation',
        ];

        return $session;
    }

    private function makeSucceededPaymentIntent(
        string $paymentIntentId,
        string $flightRequestId,
        CharterPaymentOperation $operation,
    ): StripePaymentIntent {
        $paymentIntent = new StripePaymentIntent($paymentIntentId);
        $values = new ReflectionProperty(\Stripe\StripeObject::class, '_values');
        $values->setAccessible(true);
        $values->setValue($paymentIntent, [
            'id' => $paymentIntentId,
            'status' => 'succeeded',
            'currency' => 'usd',
            'amount' => 1599000,
            'client_secret' => $paymentIntentId.'_secret_test',
            'livemode' => (bool) $operation->livemode,
            'metadata' => (object) [
                'flight_request_id' => $flightRequestId,
                'payment_mode' => $operation->stripe_mode,
                'financial_product' => 'charter_reservation',
                'charter_payment_operation_id' => (string) $operation->id,
            ],
            'payment_method_details' => (object) [
                'card' => (object) ['brand' => 'visa'],
            ],
        ]);

        return $paymentIntent;
    }

    private function createPendingCheckoutOperation(
        array $context,
        string $sessionId,
        ?string $paymentIntentId = null,
    ): CharterPaymentOperation {
        $snapshot = (array) $context['reservation']->commercial_snapshot;
        $amountMinor = (int) round(((float) $snapshot['total_amount']) * 100);
        $service = app(\App\Servicios\Pagos\CharterPaymentOperationService::class);
        $acquired = $service->acquire(
            $context['reservation'],
            $context['flightRequest'],
            (int) $context['user']->id,
            'checkout',
            $amountMinor,
            (string) $snapshot['currency'],
            [
                'mode' => 'payment',
                'line_items' => [[
                    'price_data' => [
                        'currency' => strtolower((string) $snapshot['currency']),
                        'unit_amount' => $amountMinor,
                    ],
                    'quantity' => 1,
                ]],
            ],
        );
        self::assertArrayNotHasKey('conflict', $acquired);
        $operation = $acquired['operation'];
        $url = 'https://checkout.stripe.com/c/pay/'.$sessionId;
        $service->complete($operation, $sessionId, [
            'checkout_url' => $url,
            'checkout_session_id' => $sessionId,
            'payment_status' => 'pending',
        ]);
        if ($paymentIntentId !== null) {
            $operation->forceFill(['stripe_payment_intent_id' => $paymentIntentId])->save();
            Pago::query()->whereKey($operation->payment_id)->update(['stripe_payment_intent_id' => $paymentIntentId]);
        }

        return $operation->fresh();
    }

    /**
     * @return array{user: Usuario, token: string, provider: Proveedor, aircraft: Aeronave, flightRequest: SolicitudVuelo, quote: Cotizacion, reservation: Reserva}
     */
    private function createFlightPaymentContext(string $checkoutSessionId = ''): array
    {
        $user = Usuario::factory()->create([
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'email' => 'cliente.stripe@test.dev',
        ]);
        $testAdmin = Usuario::factory()->create([
            'role' => Usuario::ROLE_ADMIN,
            'status' => 'active',
            'email' => 'stripe-fixture-admin@test.dev',
        ]);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $user->id,
            'authorized_by' => $testAdmin->id,
            'active' => true,
            'reason' => 'Local Stripe TEST fixture authorization',
            'authorized_at' => now(),
        ]);

        $providerUser = Usuario::factory()->create([
            'role' => Usuario::ROLE_PROVIDER,
            'status' => 'active',
            'email' => 'provider.stripe@test.dev',
        ]);

        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id,
            'company_name' => 'Provider Stripe Test',
            'commercial_name' => 'Provider Stripe',
            'approval_status' => 'approved',
        ]);
        $provider->forceFill(['is_test' => true])->save();

        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id,
            'model' => 'Citation Stripe',
            'category' => 'Light Jet',
            'registration' => 'XA-STRP1',
            'capacity' => 6,
            'base_airport' => 'MMMX',
            'range_km' => 2500,
            'speed_kmh' => 700,
            'hourly_rate' => 5000,
            'climb_descent_minutes' => 30,
            'status' => 'active',
            'currency' => 'USD',
        ]);
        $aircraft->forceFill(['is_test' => true])->save();

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $user->id,
            'origin' => 'MMMX',
            'destination' => 'MMUN',
            'departure_datetime' => now()->addDays(3)->setTime(10, 0),
            'departure_date' => now()->addDays(3)->format('Y-m-d'),
            'departure_time' => '10:00',
            'passengers' => 4,
            'trip_type' => 'one_way',
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'final_price' => 15000,
            'currency' => 'USD',
            'status' => 'reserved',
            'payment_status' => 'pending',
            'pricing_context' => [
                'flight_cost' => 15000,
                'base_amount' => 15000,
                'total_amount' => 15990,
                'selected_card_price' => 15990,
                'total' => 15990,
                'final_price' => 15990,
            ],
            'stripe_checkout_session_id' => $checkoutSessionId !== '' ? $checkoutSessionId : null,
        ]);
        $flightRequest->forceFill(['is_test' => true])->save();

        $quote = Cotizacion::query()->create([
            'flight_request_id' => $flightRequest->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'subtotal' => 15000,
            'taxes' => 0,
            'fees' => 990,
            'total' => 15990,
            'currency' => 'USD',
            'status' => 'accepted',
            'expires_at' => now()->addDays(2),
        ]);
        $quote->forceFill(['is_test' => true])->save();

        $reservation = Reserva::query()->create([
            'client_id' => $user->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flightRequest->id,
            'quote_id' => $quote->id,
            'reservation_code' => 'PV-TEST-STRIPE',
            'status' => 'pending_payment',
            'total_amount' => 15990,
            'currency' => 'USD',
        ]);
        $reservation->forceFill(['is_test' => true])->save();
        $reservation = app(\App\Servicios\Reservas\CommercialSnapshotService::class)->persistIfMissing($reservation);
        $contractTerms = [
            ...$reservation->commercial_snapshot,
            'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash,
            'conditions' => ['test conditions'],
        ];

        $contract = ContratoReserva::query()->create([
            'reservation_id' => $reservation->id,
            'contract_code' => 'CTR-TEST-STRIPE',
            'status' => 'completed',
            'docusign_status' => 'completed',
            'signed_at' => now(),
            'completed_at' => now(),
            // The fixture models a Laravel-verified DocuSign completion. TEST
            // payment tests must not use a synthetic completed contract.
            'docusign_envelope_id' => 'env_test_verified_contract_'.$reservation->id,
            'is_test' => true,
            'signer_name' => $user->name,
            'signer_email' => $user->email,
            'client_user_id' => 'client_'.$reservation->id,
            'terms_snapshot' => $contractTerms,
        ]);
        $contract->forceFill(['is_test' => true])->save();

        $token = TokenApi::issue($user, 'test-token');

        return [
            'user' => $user,
            'token' => $token,
            'provider' => $provider,
            'aircraft' => $aircraft,
            'flightRequest' => $flightRequest,
            'quote' => $quote,
            'reservation' => $reservation,
        ];
    }
}
