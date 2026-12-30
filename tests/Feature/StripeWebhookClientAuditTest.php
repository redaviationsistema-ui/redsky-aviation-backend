<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Modelos\TokenApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Stripe\PaymentIntent;
use Tests\TestCase;

class StripeWebhookClientAuditTest extends TestCase
{
    use RefreshDatabase;

    private function mockWebhookVerifier(): \Mockery\MockInterface
    {
        $verifier = Mockery::mock(\App\Servicios\Pagos\StripeWebhookSignatureVerifier::class);
        $this->app->instance(\App\Servicios\Pagos\StripeWebhookSignatureVerifier::class, $verifier);

        return $verifier;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'charter_payments.payment_writes_enabled' => true,
            'services.stripe.secret' => 'sk_live_webhookfakeonly',
            'services.stripe.publishable' => 'pk_live_webhookfakeonly',
            'services.stripe.webhook_secret' => 'whsec_live_webhook_fakeonly',
            'services.stripe.webhook_secret_mode' => 'live',
            'services.stripe.test_secret' => '',
            'services.stripe.test_webhook_secret' => '',
            'services.stripe.test_webhook_secret_mode' => '',
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_payment_intent_succeeded_webhook_is_idempotent_without_confirming_flight(): void
    {
        config(['charter_payments.payment_writes_enabled' => false]);
        [$flightRequest, $reservation, $payment] = $this->createPendingReservationContext(
            paymentIntentId: 'pi_webhook_success_001',
            checkoutSessionId: 'cs_webhook_success_001',
        );
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);

        $event = (object) [
            'id' => 'evt_webhook_success_001',
            'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'pi_webhook_success_001',
                    'status' => 'succeeded',
                    'amount' => 1599000,
                    'amount_received' => 1599000,
                    'currency' => 'usd',
                    'metadata' => (object) [
                        'flight_request_id' => (string) $flightRequest->id,
                        'checkout_session_id' => 'cs_webhook_success_001',
                    ],
                    'charges' => (object) [
                        'data' => [(object) [
                            'payment_method_details' => (object) [
                                'card' => (object) ['brand' => 'visa'],
                            ],
                        ]],
                    ],
                ],
            ],
        ];

        $webhookAlias = $this->mockWebhookVerifier();
        $webhookAlias
            ->shouldReceive('constructEvent')
            ->twice()
            ->andReturn($event, $event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();
        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $flightRequest->refresh();
        $reservation->refresh();
        $payment->refresh();

        // A matching historical Stripe ID cannot settle while its persisted Stripe scope is NULL.
        $this->assertSame('pending', $payment->status);
        $this->assertSame('pending', $flightRequest->payment_status);
            $this->assertSame(0, \App\Modelos\Notificacion::where('type', 'flight.confirmed')->where('provider_id', $flightRequest->assigned_provider_id)->count());
        $this->assertSame('pending_payment', $reservation->status);
        $this->assertSame(1, Pago::query()->where('flight_request_id', $flightRequest->id)->count());
        $this->assertDatabaseHas('webhook_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_webhook_success_001',
            'status' => 'processed',
        ]);
        $this->assertSame(0, RegistroAuditoria::query()->where('action', 'stripe_webhook_payment_confirmed')->count());
        $this->assertSame(1, RegistroAuditoria::query()->where('action', 'stripe_webhook_duplicate_ignored')->count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('charter_payment_exceptions')
            ->where('stripe_payment_intent_id', 'pi_webhook_success_001')
            ->where('code', 'charter_payment_scope_unverified_or_mismatched')->count());
    }

    public function test_late_payment_success_preserves_cancelled_reservation_and_records_payment(): void
    {
        [$flightRequest, $reservation] = $this->createPendingReservationContext(
            paymentIntentId: 'pi_cancelled_success_001',
            checkoutSessionId: 'cs_cancelled_success_001',
        );
        $flightRequest->update(['status' => 'cancelled', 'workflow_status' => 'cancelada']);
        $reservation->update(['status' => 'cancelled']);
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);

        $event = (object) [
            'id' => 'evt_cancelled_success_001',
            'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) ['object' => (object) [
                'id' => 'pi_cancelled_success_001',
                'status' => 'succeeded',
                'amount' => 1599000,
                'amount_received' => 1599000,
                'currency' => 'usd',
                'metadata' => (object) ['flight_request_id' => (string) $flightRequest->id],
            ]],
        ];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $this->assertSame('cancelled', $flightRequest->fresh()->status);
        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertDatabaseHas('payments', [
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flightRequest->id,
            'stripe_payment_intent_id' => 'pi_cancelled_success_001',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_cancelled_success_001',
            'code' => 'charter_payment_scope_unverified_or_mismatched', 'status' => 'open',
        ]);
    }

    public function test_completed_checkout_without_settled_payment_does_not_confirm_or_notify(): void
    {
        [$flight] = $this->createPendingReservationContext('pi_unsettled', 'cs_unsettled');
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $event = (object) ['id' => 'evt_unsettled', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => (object) [
                'id' => 'cs_unsettled', 'payment_intent' => 'pi_unsettled', 'payment_status' => 'unpaid',
                'amount_total' => 1599000, 'currency' => 'usd',
                'metadata' => (object) ['flight_request_id' => (string) $flight->id],
            ]]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);
        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();
        $this->assertNotSame('paid', $flight->fresh()->payment_status);
        $this->assertSame(0, \App\Modelos\Notificacion::where('type', 'flight.confirmed')->count());
    }

    public function test_checkout_payment_intent_and_manual_finalization_share_one_payment_confirmation_path(): void
    {
        [$flight, $reservation] = $this->createPendingReservationContext('pi_converged', 'cs_converged');
        $payment = $reservation->payments()->firstOrFail();
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $session = (object) ['id' => 'cs_converged', 'payment_intent' => 'pi_converged',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => $metadata];
        $intent = new \Stripe\PaymentIntent('pi_converged');
        $values = new \ReflectionProperty(\Stripe\StripeObject::class, '_values');
        $values->setValue($intent, ['id' => 'pi_converged', 'status' => 'succeeded', 'livemode' => true,
            'client_secret' => 'pi_converged_secret_synthetic',
            'amount' => 1599000, 'amount_received' => 1599000, 'currency' => 'usd',
            'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment)]);
        $checkoutEvent = (object) ['id' => 'evt_converged_checkout', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => $session]];
        $intentEvent = (object) ['id' => 'evt_converged_intent', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->times(4)
            ->andReturn($checkoutEvent, $checkoutEvent, $intentEvent, $intentEvent);
        for ($index = 0; $index < 4; $index++) {
            $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();
            $this->assertSame(0, \App\Modelos\Notificacion::where('type', 'flight.confirmed')->count());
        }
        $finalize = new \ReflectionMethod(\App\Http\Controladores\StripePagoControlador::class, 'finalizeSuccessfulPayment');
        $finalize->invoke(app(\App\Http\Controladores\StripePagoControlador::class),
            $flight->fresh(), $reservation->fresh(), 'pi_converged', null, 'card', $intent);
        $this->assertSame(0, \App\Modelos\Notificacion::where('type', 'flight.confirmed')->count());
            $this->assertSame('pago confirmado', $flight->fresh()->workflow_status);
    }

    public function test_out_of_order_payment_failed_webhook_does_not_revert_paid_reservation(): void
    {
        [$flightRequest, $reservation, $payment] = $this->createPaidReservationContext();
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);

        $event = (object) [
            'id' => 'evt_webhook_out_of_order_001',
            'type' => 'payment_intent.payment_failed',
            'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'pi_paid_client_001',
                    'metadata' => (object) [
                        'flight_request_id' => (string) $flightRequest->id,
                    ],
                    'last_payment_error' => (object) [
                        'message' => 'Card declined after success.',
                    ],
                ],
            ],
        ];

        $webhookAlias = $this->mockWebhookVerifier();
        $webhookAlias->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $flightRequest->refresh();
        $reservation->refresh();
        $payment->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $flightRequest->payment_status);
        $this->assertSame('confirmed', $reservation->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_paid_client_001',
            'code' => 'charter_payment_scope_unverified_or_mismatched', 'status' => 'open',
        ]);
    }

    public function test_exact_persisted_payment_intent_can_be_reconciled_without_metadata(): void
    {
        [$flightRequest, , $payment] = $this->createPendingReservationContext(
            paymentIntentId: 'pi_invalid_metadata_001',
            checkoutSessionId: 'cs_invalid_metadata_001',
        );
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);

        $event = (object) [
            'id' => 'evt_invalid_metadata_001',
            'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'pi_invalid_metadata_001',
                    'status' => 'succeeded',
                    'amount' => 1599000,
                    'amount_received' => 1599000,
                    'currency' => 'usd',
                    'metadata' => (object) [],
                ],
            ],
        ];

        $webhookAlias = $this->mockWebhookVerifier();
        $webhookAlias->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $flightRequest->refresh();
        $payment->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertSame('pending', $flightRequest->payment_status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_invalid_metadata_001',
            'code' => 'charter_payment_scope_unverified_or_mismatched', 'status' => 'open',
        ]);
    }

    public function test_invalid_signature_webhook_is_rejected_and_audited(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);

        $webhookAlias = $this->mockWebhookVerifier();
        $webhookAlias
            ->shouldReceive('constructEvent')
            ->once()
            ->andThrow(new \UnexpectedValueException('bad signature'));

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=bad'])
            ->assertStatus(400);

        $this->assertSame(0, Pago::query()->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'stripe_webhook_invalid_signature',
            'module' => 'reservation_payments',
        ]);
    }

    public function test_payment_intent_mismatches_never_confirm_reservation(): void
    {
        [$flightRequest, $reservation, $payment] = $this->createPendingReservationContext(
            paymentIntentId: 'pi_mismatch_001',
            checkoutSessionId: 'cs_mismatch_001',
        );
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);

        $objects = [
            (object) [
                'id' => 'pi_mismatch_amount',
                'amount' => 1,
                'currency' => 'usd',
                'metadata' => (object) ['flight_request_id' => (string) $flightRequest->id],
            ],
            (object) [
                'id' => 'pi_mismatch_currency',
                'amount' => 1599000,
                'currency' => 'mxn',
                'metadata' => (object) ['flight_request_id' => (string) $flightRequest->id],
            ],
            (object) [
                'id' => 'pi_mismatch_client',
                'amount' => 1599000,
                'currency' => 'usd',
                'metadata' => (object) [
                    'flight_request_id' => (string) $flightRequest->id,
                    'client_id' => (string) ($flightRequest->client_id + 999),
                ],
            ],
        ];
        $events = collect($objects)->values()->map(fn ($object, $index) => (object) [
            'id' => 'evt_mismatch_'.$index,
            'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) ['object' => $object],
        ])->all();

        $webhookAlias = $this->mockWebhookVerifier();
        $webhookAlias->shouldReceive('constructEvent')->times(3)->andReturn(...$events);

        foreach ($events as $event) {
            $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])
                ->assertOk();
        }

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $flightRequest->fresh()->payment_status);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertSame(3, RegistroAuditoria::query()
            ->where('action', 'stripe_webhook_commercial_mismatch')
            ->count());
    }

    public function test_webhook_settles_the_exact_charter_operation_and_payment(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_exact', 'cs_a3_exact');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $intent = (object) ['id' => 'pi_a3_exact', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd',
            'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment)];
        $event = (object) ['id' => 'evt_a3_exact', 'type' => 'payment_intent.succeeded', 'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame($payment->id, $operation->fresh()->payment_id);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $reservation->fresh()->status);
    }

    public function test_request_payload_marker_cannot_reclassify_a_persisted_live_charter_operation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_charter_test_mode', 'cs_charter_test_mode');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $operation->forceFill(['request_payload' => [
            'stripe_mode' => 'test',
            'metadata' => ['payment_mode' => 'test'],
        ]])->save();
        config([
            'services.stripe.secret' => 'sk_live_webhookfakeonly',
            'services.stripe.publishable' => 'pk_live_webhookfakeonly',
            'services.stripe.webhook_secret' => '',
            'services.stripe.webhook_secret_mode' => '',
            'services.stripe.test_secret' => 'sk_test_charter_webhook_fakeonly',
            'services.stripe.test_publishable' => 'pk_test_charter_webhook_fakeonly',
            'services.stripe.test_webhook_secret' => 'whsec_charter_test_endpoint_fakeonly',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);
        $intent = (object) ['id' => 'pi_charter_test_mode', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'livemode' => false, 'metadata' => (object) [
                'charter_payment_operation_id' => (string) $operation->id,
                'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                'reservation_id' => (string) $reservation->id, 'flight_request_id' => (string) $flight->id,
                'client_id' => (string) $flight->client_id, 'charter_payment_id' => (string) $payment->id,
                'financial_product' => 'charter_reservation', 'payment_mode' => 'test', 'livemode' => 'false',
            ]];
        $event = (object) ['id' => 'evt_charter_test_mode', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => false, 'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/webhooks/stripe', [], ['Stripe-Signature' => 'test-signature'])->assertOk();

        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_charter_test_mode',
            'code' => 'charter_payment_scope_unverified_or_mismatched', 'status' => 'open',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_authorized_synthetic_charter_test_payment_runs_through_persisted_scope_and_skips_commercial_effects(): void
    {
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        config([
            'charter_payments.payment_writes_enabled' => true,
            'charter_payments.test_payments_enabled' => true,
            'charter_payments.test_fixtures_enabled' => true,
            'charter_payments.test_payment_admin_user_ids' => [(int) $admin->id],
            'services.stripe.test_secret' => 'sk_test_charterflow123',
            'services.stripe.test_publishable' => 'pk_test_charterflow123',
            'services.stripe.test_webhook_secret' => 'whsec_charterflow123',
            'services.stripe.test_webhook_secret_mode' => 'test',
            'services.stripe.webhook_secret' => '', 'services.stripe.webhook_secret_mode' => '',
        ]);
        $this->withToken(TokenApi::issue($admin))->putJson('/api/v1/admin/charter-test-payment-authorizations/'.$client->id,
            ['reason' => 'Fixture Charter TEST autorizado'])->assertCreated();
        $fixture = $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/charter-test-fixtures', [
            'client_id' => $client->id, 'origin' => 'MMMX', 'destination' => 'KORD',
            'departure_at' => now()->addDays(7)->startOfMinute()->toIso8601String(),
            'passengers' => 2, 'amount_minor' => 250000, 'currency' => 'USD',
            'reason' => 'Charter TEST PaymentIntent y webhook simulado',
        ], ['Idempotency-Key' => 'stripe-webhook-fixture-'.bin2hex(random_bytes(5))])->assertCreated();
        $flight = SolicitudVuelo::query()->findOrFail($fixture->json('fixture.flight_request_id'));
        $reservation = Reserva::query()->with(['provider', 'contract'])->findOrFail($fixture->json('fixture.reservation_id'));
        $this->assertTrue($flight->is_test && $reservation->is_test);
        $this->assertTrue($reservation->provider->is_test && $reservation->aircraft->is_test && $reservation->quote->is_test);
        $this->assertTrue($reservation->contract->is_test);

        $paymentIntentAlias = Mockery::mock('alias:Stripe\\PaymentIntent');
        $paymentIntentAlias->shouldReceive('create')->once()->andReturnUsing(function (array $parameters): object {
            return (object) ['id' => 'pi_charter_synthetic_test_flow', 'client_secret' => 'pi_charter_synthetic_test_flow_secret_x',
                'amount' => (int) $parameters['amount'], 'currency' => $parameters['currency'], 'livemode' => false,
                'status' => 'requires_payment_method', 'metadata' => (object) $parameters['metadata']];
        });
        $providerNotificationsBefore = \App\Modelos\Notificacion::query()->where('user_id', $reservation->provider?->user_id)->count();
        $this->withToken(TokenApi::issue($reservation->client))->postJson('/api/v1/cliente/stripe/payment-intent', [
            'flight_request_id' => $flight->id,
        ])->assertOk()->assertJsonPath('payment_mode', 'test')->assertJsonPath('publishable_key', 'pk_test_charterflow123');

        $operation = CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->firstOrFail();
        $payment = $operation->payment;
        self::assertSame('test', $operation->stripe_mode);
        self::assertFalse($operation->livemode);
        self::assertSame('test', $payment->stripe_mode);
        self::assertFalse($payment->livemode);
        self::assertSame('charter_reservation', data_get($operation->request_payload, 'metadata.financial_product'));
        self::assertSame(0, \App\Modelos\AircraftAvailabilityBlock::query()->where('reservation_id', $reservation->id)->count());

        $metadata = (object) data_get($operation->request_payload, 'metadata');
        $intent = (object) ['id' => $payment->stripe_payment_intent_id, 'status' => 'succeeded',
            'amount' => $operation->amount_minor, 'amount_received' => $operation->amount_minor, 'currency' => 'usd',
            'livemode' => false, 'metadata' => $metadata];
        $event = (object) ['id' => 'evt_charter_synthetic_test_flow', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => false, 'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);
        $this->postJson('/api/v1/webhooks/stripe', [], ['Stripe-Signature' => 'test-signature'])->assertOk();

        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame('paid', $reservation->fresh()->status);
        self::assertSame($providerNotificationsBefore, \App\Modelos\Notificacion::query()->where('user_id', $reservation->provider?->user_id)->count());
        self::assertSame(0, \App\Modelos\AircraftAvailabilityBlock::query()->where('reservation_id', $reservation->id)->count());
    }

    public function test_charter_test_webhook_without_persisted_test_scope_is_held_for_review(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_charter_test_unscoped', 'cs_charter_test_unscoped');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        config([
            'services.stripe.test_secret' => 'sk_test_charter_unscoped_fakeonly',
            'services.stripe.test_publishable' => 'pk_test_charter_unscoped_fakeonly',
            'services.stripe.test_webhook_secret' => 'whsec_charter_test_unscoped_fakeonly',
            'services.stripe.test_webhook_secret_mode' => 'test',
            'services.stripe.webhook_secret' => '',
            'services.stripe.webhook_secret_mode' => '',
        ]);
        $intent = (object) ['id' => 'pi_charter_test_unscoped', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'livemode' => false, 'metadata' => (object) [
                'charter_payment_operation_id' => (string) $operation->id,
                'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                'reservation_id' => (string) $reservation->id, 'flight_request_id' => (string) $flight->id,
                'client_id' => (string) $flight->client_id, 'payment_mode' => 'test',
            ]];
        $event = (object) ['id' => 'evt_charter_test_unscoped', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => false, 'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/webhooks/stripe', [], ['Stripe-Signature' => 'test-signature'])->assertOk();

        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_charter_test_unscoped',
            'code' => 'charter_payment_scope_unverified_or_mismatched', 'status' => 'open',
        ]);
    }

    public function test_empty_leg_test_webhook_routes_only_to_empty_leg_handler(): void
    {
        config([
            'services.stripe.webhook_secret' => '',
            'services.stripe.webhook_secret_mode' => '',
            'services.stripe.test_webhook_secret' => 'whsec_empty_leg_test_fakeonly',
            'services.stripe.test_webhook_secret_mode' => 'test',
            'services.stripe.test_secret' => 'sk_test_empty_leg_fakeonly',
        ]);
        $intent = (object) ['id' => 'pi_empty_leg_test_event', 'status' => 'succeeded', 'amount' => 10000,
            'amount_received' => 10000, 'currency' => 'mxn', 'livemode' => false,
            'metadata' => (object) ['domain' => 'empty_leg', 'booking_id' => '90001', 'payment_attempt_id' => 'attempt-test-uuid']];
        $event = (object) ['id' => 'evt_empty_leg_test_event', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => false, 'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);
        $emptyLegWebhook = Mockery::mock(\App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService::class);
        $emptyLegWebhook->shouldReceive('applyIntent')->once()->withArgs(fn (...$args) => $args[0] === $intent
            && $args[1] === 'payment_intent.succeeded' && $args[2] === 'evt_empty_leg_test_event'
            && $args[6] === false);
        app()->instance(\App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService::class, $emptyLegWebhook);

        $this->postJson('/api/v1/webhooks/stripe', [], ['Stripe-Signature' => 'test-signature'])->assertOk();
        $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt_empty_leg_test_event', 'status' => 'processed']);
    }

    public function test_unclassified_test_webhook_is_durably_recorded_without_financial_fallback(): void
    {
        config([
            'services.stripe.webhook_secret' => '',
            'services.stripe.webhook_secret_mode' => '',
            'services.stripe.test_webhook_secret' => 'whsec_unclassified_test_fakeonly',
            'services.stripe.test_webhook_secret_mode' => 'test',
            'services.stripe.test_secret' => 'sk_test_unclassified_fakeonly',
        ]);
        $event = (object) ['id' => 'evt_test_unclassified', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => false,
            'data' => (object) ['object' => (object) ['id' => 'pi_test_unclassified', 'livemode' => false,
                'status' => 'succeeded', 'amount' => 1000, 'amount_received' => 1000, 'currency' => 'mxn',
                'metadata' => (object) []]]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/webhooks/stripe', [], ['Stripe-Signature' => 'test-signature'])->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'event_id' => 'evt_test_unclassified', 'status' => 'processed',
            'error_message' => 'stripe_event_unclassified_review_required',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stripe_webhook_unclassified_review']);
    }

    public function test_checkout_completed_unpaid_keeps_exact_charter_operation_pending(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_unpaid', 'cs_a3_unpaid');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $session = (object) ['id' => 'cs_a3_unpaid', 'payment_intent' => 'pi_a3_unpaid', 'payment_status' => 'unpaid',
            'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => (object) [
                'charter_payment_operation_id' => (string) $operation->id,
                'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                'reservation_id' => (string) $reservation->id, 'flight_request_id' => (string) $flight->id,
                'client_id' => (string) $flight->client_id,
            ]];
        $event = (object) ['id' => 'evt_a3_unpaid', 'type' => 'checkout.session.completed', 'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) ['object' => $session]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNotSame('paid', $reservation->fresh()->status);
    }

    public function test_failed_webhook_receipt_can_be_retried_after_processing_exception(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_retry', 'cs_a3_retry');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $event = (object) ['id' => 'evt_a3_retry', 'type' => 'payment_intent.succeeded', 'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) ['object' => (object) ['id' => 'pi_a3_retry', 'status' => 'succeeded',
                'amount' => 1599000, 'amount_received' => 1599000, 'currency' => 'usd',
                'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment)]]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->twice()->andReturn($event, $event);
        $realService = app(\App\Servicios\Pagos\CharterPaymentWebhookService::class);
        $failureInjection = Mockery::mock(\App\Servicios\Pagos\CharterPaymentWebhookService::class);
        $failureInjection->shouldReceive('handle')->once()->andReturnUsing(
            function (string $eventType, object $object, ?string $eventId) use ($realService): bool {
                $realService->handle($eventType, $object, $eventId);
                throw new \RuntimeException('Injected transient failure after financial writes.');
            },
        );
        app()->instance(\App\Servicios\Pagos\CharterPaymentWebhookService::class, $failureInjection);
        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertStatus(500);
        $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt_a3_retry', 'status' => 'failed']);
        $this->assertSame('pending', $payment->fresh()->status);

        app()->instance(\App\Servicios\Pagos\CharterPaymentWebhookService::class, $realService);
        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();
        $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt_a3_retry', 'status' => 'processed']);
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_expired_checkout_updates_only_its_exact_older_generation(): void
    {
        [$flight, $reservation, $oldPayment] = $this->createPendingReservationContext('pi_a3_old', 'cs_a3_old');
        $oldOperation = $this->createCharterOperation($reservation, $flight, $oldPayment, 'checkout', 1, 'pending');
        $newPayment = Pago::query()->create(['user_id' => $flight->client_id, 'reservation_id' => $reservation->id,
            'flight_request_id' => $flight->id, 'payment_type' => 'reservation', 'amount' => '15990.00',
            'currency' => 'USD', 'provider' => 'stripe', 'status' => 'pending',
            'stripe_checkout_session_id' => 'cs_a3_new']);
        $newOperation = $this->createCharterOperation($reservation, $flight, $newPayment, 'checkout', 2, 'pending');
        $newPayment = $newOperation->payment;
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $session = (object) ['id' => 'cs_a3_old', 'payment_status' => 'unpaid', 'metadata' => (object) [
            'charter_payment_operation_id' => (string) $oldOperation->id,
            'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $oldOperation->obligation_fingerprint,
            'charter_payment_id' => (string) $oldPayment->id, 'reservation_id' => (string) $reservation->id,
            'flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id,
        ]];
        $event = (object) ['id' => 'evt_a3_expired_old', 'type' => 'checkout.session.expired', 'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) ['object' => $session]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('confirmed_not_chargeable', $oldOperation->fresh()->state);
        $this->assertSame('cancelled', $oldPayment->fresh()->status);
        $this->assertSame('pending', $newOperation->fresh()->state);
        $this->assertSame('pending', $newPayment->fresh()->status);
    }

    public function test_checkout_and_payment_intent_success_converge_on_one_operation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_converged', 'cs_a3_converged');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $session = (object) ['id' => 'cs_a3_converged', 'payment_intent' => 'pi_a3_converged',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => $metadata];
        $intent = (object) ['id' => 'pi_a3_converged', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => $metadata];
        $events = [(object) ['id' => 'evt_a3_checkout_paid', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => $session]],
            (object) ['id' => 'evt_a3_intent_paid', 'type' => 'payment_intent.succeeded',
                'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => $intent]]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->twice()->andReturn(...$events);

        foreach ($events as $event) $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('cs_a3_converged', $payment->fresh()->stripe_checkout_session_id);
        $this->assertSame('pi_a3_converged', $payment->fresh()->stripe_payment_intent_id);
        $this->assertSame(1, Pago::query()->where('reservation_id', $reservation->id)->where('status', 'paid')->count());
    }

    public function test_payment_intent_then_checkout_success_in_reverse_order_still_settles_once(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_reverse_order', 'cs_a3_reverse_order');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $intent = $this->stripeEvent('evt_a3_reverse_intent', 'payment_intent.succeeded', (object) [
            'id' => 'pi_a3_reverse_order', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);
        $checkout = $this->stripeEvent('evt_a3_reverse_checkout', 'checkout.session.completed', (object) [
            'id' => 'cs_a3_reverse_order', 'payment_intent' => 'pi_a3_reverse_order',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);

        $this->postStripeEvents([$intent, $checkout]);

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Pago::query()->where('reservation_id', $reservation->id)->where('status', 'paid')->count());
    }

    public function test_exact_payment_failed_event_after_success_cannot_regress_operation_or_reservation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_exact_failed_late', 'cs_a3_exact_failed_late');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $success = $this->stripeEvent('evt_a3_exact_success_first', 'payment_intent.succeeded', (object) [
            'id' => 'pi_a3_exact_failed_late', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);
        $failed = $this->stripeEvent('evt_a3_exact_failure_late', 'payment_intent.payment_failed', (object) [
            'id' => 'pi_a3_exact_failed_late', 'status' => 'requires_payment_method',
            'currency' => 'usd', 'metadata' => $metadata,
        ]);

        $this->postStripeEvents([$success, $failed]);

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $reservation->fresh()->status);
        $this->assertSame(1, \App\Modelos\AircraftAvailabilityBlock::query()
            ->where('reservation_id', $reservation->id)->where('status', 'booked')->count());
    }

    public function test_async_checkout_failure_keeps_operation_retryable_without_new_generation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_async_failure', 'cs_a3_async_failure');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        $event = $this->stripeEvent('evt_a3_async_failure', 'checkout.session.async_payment_failed', (object) [
            'id' => 'cs_a3_async_failure', 'payment_intent' => 'pi_a3_async_failure',
            'payment_status' => 'unpaid', 'amount_total' => 1599000, 'currency' => 'usd',
            'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment),
        ]);

        $this->postStripeEvents([$event]);

        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(1, CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->count());
        $this->assertSame(1, Pago::query()->where('reservation_id', $reservation->id)->count());
        $retry = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)
            ->acquire($reservation->fresh(), $flight->fresh(), $payment->user_id, 'checkout', 1599000, 'USD', []);
        $this->assertFalse($retry['should_call_stripe']);
    }

    public function test_payment_failed_attempt_remains_retryable_without_a_new_generation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_failed_attempt', 'cs_a3_failed_attempt');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $intent = (object) ['id' => 'pi_a3_failed_attempt', 'status' => 'requires_payment_method',
            'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment),
            'last_payment_error' => (object) ['message' => 'Declined']];
        $event = (object) ['id' => 'evt_a3_attempt_failed', 'type' => 'payment_intent.payment_failed',
            'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('Declined', $payment->fresh()->failure_reason);
        $this->assertSame(1, CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->count());
    }

    public function test_success_event_after_refund_does_not_restore_paid_state_or_reservation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_refunded_then_success', 'cs_a3_refunded_then_success');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'refunded');
        $payment->update(['status' => 'refunded', 'gateway_response' => [
            'stripe_refund_evidence' => ['status' => 'refunded', 'amount_minor' => 1599000],
        ]]);
        $flight->update(['payment_status' => 'refunded']);
        $reservation->update(['status' => 'pending_payment']);
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $intent = (object) ['id' => 'pi_a3_refunded_then_success', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd',
            'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment)];
        $event = (object) ['id' => 'evt_a3_refunded_then_success', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => $intent]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('refunded', $operation->fresh()->state);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_refunded_then_success',
            'code' => 'charter_success_event_after_refund', 'status' => 'open',
        ]);
    }

    public function test_legacy_checkout_id_resolves_a_historical_payment_without_payment_intent_id(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_legacy_checkout', 'cs_a3_legacy_checkout');
        $payment->update(['stripe_payment_intent_id' => null]);
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $session = (object) ['id' => 'cs_a3_legacy_checkout', 'payment_intent' => 'pi_a3_legacy_checkout',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd',
            'metadata' => (object) ['flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id]];
        $event = (object) ['id' => 'evt_a3_legacy_checkout', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'livemode' => true, 'data' => (object) ['object' => $session]];
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->stripe_payment_intent_id);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_legacy_checkout',
            'code' => 'charter_payment_scope_unverified_or_mismatched', 'status' => 'open',
        ]);
    }

    public function test_processing_after_success_does_not_regress_operation_payment_or_availability(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_processing_order', 'cs_a3_processing_order');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $metadata = $this->operationMetadata($operation, $reservation, $flight, $payment);
        $success = $this->stripeEvent('evt_a3_processing_order_success', 'payment_intent.succeeded', (object) [
            'id' => 'pi_a3_processing_order', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => (object) $metadata,
        ]);
        $processing = $this->stripeEvent('evt_a3_processing_order_late', 'payment_intent.processing', (object) [
            'id' => 'pi_a3_processing_order', 'status' => 'processing', 'amount' => 1599000,
            'amount_received' => 0, 'currency' => 'usd', 'metadata' => (object) $metadata,
        ]);

        $this->postStripeEvents([$success, $processing]);

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $reservation->fresh()->status);
        $this->assertSame('paid', $flight->fresh()->payment_status);
        $this->assertSame(1, \App\Modelos\AircraftAvailabilityBlock::query()
            ->where('reservation_id', $reservation->id)->where('status', 'booked')->count());
    }

    public function test_payment_intent_cancel_for_old_generation_cannot_touch_paid_generation(): void
    {
        [$flight, $reservation, $oldPayment] = $this->createPendingReservationContext('pi_a3_old_cancel', 'cs_a3_old_expire');
        $oldOperation = $this->createCharterOperation($reservation, $flight, $oldPayment, 'payment_intent', 1, 'pending');

        $newPayment = Pago::query()->create(['user_id' => $oldPayment->user_id, 'reservation_id' => $reservation->id,
            'flight_request_id' => $flight->id, 'payment_type' => 'reservation', 'amount' => '15990.00',
            'currency' => 'USD', 'provider' => 'stripe', 'status' => 'paid',
            'stripe_payment_intent_id' => 'pi_a3_new_paid_generation',
            'transaction_reference' => 'pi_a3_new_paid_generation', 'paid_at' => now()]);
        $newOperation = $this->createCharterOperation($reservation, $flight, $newPayment, 'payment_intent', 2, 'succeeded');
        $newPayment = $newOperation->payment;
        $newPayment->update(['status' => 'paid', 'paid_at' => now()]);
        $newOperation->update(['stripe_payment_intent_id' => 'pi_a3_new_paid_generation']);
        $reservation->update(['status' => 'paid']);
        $flight->update(['payment_status' => 'paid']);
        $metadata = $this->operationMetadata($oldOperation, $reservation, $flight, $oldPayment);

        $cancel = $this->stripeEvent('evt_a3_old_generation_cancel', 'payment_intent.canceled', (object) [
            'id' => 'pi_a3_old_cancel', 'status' => 'canceled', 'currency' => 'usd', 'metadata' => (object) $metadata,
        ]);
        $this->postStripeEvents([$cancel]);

        $this->assertSame('confirmed_not_chargeable', $oldOperation->fresh()->state);
        $this->assertSame('cancelled', $oldPayment->fresh()->status);
        $this->assertSame('paid', $newPayment->fresh()->status);
        $this->assertSame('succeeded', $newOperation->fresh()->state);
        $this->assertSame('paid', $reservation->fresh()->status);
        $this->assertSame('paid', $flight->fresh()->payment_status);
    }

    public function test_checkout_expiry_after_payment_success_cannot_revert_paid_state(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_checkout_expired_paid', 'cs_a3_checkout_expired_paid');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        $metadata = $this->operationMetadata($operation, $reservation, $flight, $payment);
        $paid = $this->stripeEvent('evt_a3_checkout_paid_then_expired_paid', 'checkout.session.completed', (object) [
            'id' => 'cs_a3_checkout_expired_paid', 'payment_intent' => 'pi_a3_checkout_expired_paid',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => (object) $metadata,
        ]);
        $expired = $this->stripeEvent('evt_a3_checkout_expired_late', 'checkout.session.expired', (object) [
            'id' => 'cs_a3_checkout_expired_paid', 'payment_intent' => 'pi_a3_checkout_expired_paid',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => (object) $metadata,
        ]);

        $this->postStripeEvents([$paid, $expired]);

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $reservation->fresh()->status);
        $this->assertSame('paid', $flight->fresh()->payment_status);
    }

    public function test_async_checkout_success_settles_exact_charter_obligation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_async_checkout', 'cs_a3_async_checkout');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        $event = $this->stripeEvent('evt_a3_async_checkout_success', 'checkout.session.async_payment_succeeded', (object) [
            'id' => 'cs_a3_async_checkout', 'payment_intent' => 'pi_a3_async_checkout',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd',
            'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment),
        ]);

        $this->postStripeEvents([$event]);

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $reservation->fresh()->status);
        $this->assertSame('paid', $flight->fresh()->payment_status);
    }

    public function test_success_after_expired_request_records_payment_without_reactivating_it(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_expired_request', 'cs_a3_expired_request');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $flight->update(['status' => 'expired', 'workflow_status' => 'expired']);
        $event = $this->stripeEvent('evt_a3_success_after_expired_request', 'payment_intent.succeeded', (object) [
            'id' => 'pi_a3_expired_request', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd',
            'metadata' => (object) $this->operationMetadata($operation, $reservation, $flight, $payment),
        ]);

        $this->postStripeEvents([$event]);

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('expired', $flight->fresh()->status);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_expired_request',
            'code' => 'charter_payment_received_after_cancellation', 'status' => 'open',
        ]);
    }

    public function test_full_refund_is_idempotent_and_does_not_create_another_payment(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_full_refund', 'cs_a3_full_refund');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'succeeded');
        $payment->update(['status' => 'paid', 'paid_at' => now()]);
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $event = $this->stripeEvent('evt_a3_full_refund', 'charge.refunded', (object) [
            'id' => 'ch_a3_full_refund', 'payment_intent' => 'pi_a3_full_refund', 'amount' => 1599000,
            'amount_refunded' => 1599000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);
        $olderPartial = $this->stripeEvent('evt_a3_older_partial_refund', 'charge.refunded', (object) [
            'id' => 'ch_a3_full_refund', 'payment_intent' => 'pi_a3_full_refund', 'amount' => 1599000,
            'amount_refunded' => 500000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);

        $this->postStripeEvents([$event, $event, $olderPartial]);

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('refunded', $operation->fresh()->state);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $evidence = (array) data_get($payment->fresh()->gateway_response, 'stripe_refund_evidence');
        $this->assertSame(['evt_a3_full_refund', 'evt_a3_older_partial_refund'], $evidence['event_ids']);
        $this->assertSame(1599000, $evidence['amount_minor']);
        $this->assertSame('refunded', $evidence['status']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'stripe_webhook_out_of_order_refund_ignored', 'module' => 'reservation_payments',
        ]);
        $this->assertSame(1, Pago::query()->where('reservation_id', $reservation->id)->count());
        $retry = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)
            ->acquire($reservation->fresh(), $flight->fresh(), $payment->user_id, 'checkout', 1599000, 'USD', []);
        $this->assertArrayHasKey('conflict', $retry);
        $this->assertArrayNotHasKey('should_call_stripe', $retry);
        $authorization = app(\App\Servicios\Pagos\ReservationPaymentAuthorizationService::class)
            ->evaluate($reservation->fresh());
        $this->assertContains('FINANCIAL_REVIEW_REQUIRED', $authorization['blocking_reasons']);
    }

    public function test_partial_refund_and_mismatched_refund_keep_payment_identity_and_block_new_charge(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_partial_refund', 'cs_a3_partial_refund');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'succeeded');
        $payment->update(['status' => 'paid', 'paid_at' => now()]);
        $reservation->update(['status' => 'paid']);
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $partial = $this->stripeEvent('evt_a3_partial_refund', 'charge.refunded', (object) [
            'id' => 'ch_a3_partial_refund', 'payment_intent' => 'pi_a3_partial_refund', 'amount' => 1599000,
            'amount_refunded' => 500000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);
        $mismatch = $this->stripeEvent('evt_a3_refund_mismatch', 'charge.refunded', (object) [
            'id' => 'ch_a3_refund_mismatch', 'payment_intent' => 'pi_a3_partial_refund', 'amount' => 1,
            'amount_refunded' => 1, 'currency' => 'mxn', 'metadata' => $metadata,
        ]);

        $this->postStripeEvents([$partial, $mismatch]);

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('paid', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_partial_refund',
            'code' => 'charter_refund_amount_or_currency_mismatch', 'status' => 'open',
        ]);
        $retry = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)
            ->acquire($reservation->fresh(), $flight->fresh(), $payment->user_id, 'checkout', 1599000, 'USD', []);
        $this->assertArrayHasKey('conflict', $retry);
        $this->assertArrayNotHasKey('should_call_stripe', $retry);
    }

    public function test_refund_updated_and_failed_are_review_only_and_open_exception_blocks_charge(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_refund_review', 'cs_a3_refund_review');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $updated = $this->stripeEvent('evt_a3_refund_updated', 'refund.updated', (object) [
            'id' => 're_a3_review', 'payment_intent' => 'pi_a3_refund_review', 'amount' => 100000,
            'currency' => 'usd', 'status' => 'pending', 'metadata' => $metadata,
        ]);
        $failed = $this->stripeEvent('evt_a3_refund_failed', 'refund.failed', (object) [
            'id' => 're_a3_review', 'payment_intent' => 'pi_a3_refund_review', 'amount' => 100000,
            'currency' => 'usd', 'status' => 'failed', 'metadata' => $metadata,
        ]);

        $this->postStripeEvents([$updated, $updated, $failed]);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $retry = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)
            ->acquire($reservation->fresh(), $flight->fresh(), $payment->user_id, 'checkout', 1599000, 'USD', []);
        $this->assertArrayHasKey('conflict', $retry);
        $this->assertArrayNotHasKey('should_call_stripe', $retry);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_refund_review',
            'code' => 'charter_refund_event_requires_charge_reconciliation', 'status' => 'open',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stripe_webhook_duplicate_ignored', 'module' => 'reservation_payments']);
    }

    public function test_historical_generation_refund_updates_only_its_payment_and_operation(): void
    {
        [$flight, $reservation, $historicalPayment] = $this->createPendingReservationContext('pi_a3_refund_historical', 'cs_a3_refund_historical');
        $historicalOperation = $this->createCharterOperation($reservation, $flight, $historicalPayment, 'payment_intent', 1, 'pending');
        $currentPayment = Pago::query()->create(['user_id' => $historicalPayment->user_id, 'reservation_id' => $reservation->id,
            'flight_request_id' => $flight->id, 'payment_type' => 'reservation', 'amount' => '15990.00',
            'currency' => 'USD', 'provider' => 'stripe', 'status' => 'pending',
            'stripe_payment_intent_id' => 'pi_a3_refund_current', 'transaction_reference' => 'pi_a3_refund_current']);
        $currentOperation = $this->createCharterOperation($reservation, $flight, $currentPayment, 'payment_intent', 2, 'pending');
        $currentPayment = $currentOperation->payment;
        $historicalPayment->update(['status' => 'paid', 'paid_at' => now()]);
        $historicalOperation->update(['state' => 'succeeded']);
        $metadata = (object) $this->operationMetadata($historicalOperation, $reservation, $flight, $historicalPayment);
        $event = $this->stripeEvent('evt_a3_refund_historical', 'charge.refunded', (object) [
            'id' => 'ch_a3_refund_historical', 'payment_intent' => 'pi_a3_refund_historical',
            'amount' => 1599000, 'amount_refunded' => 1599000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);

        $this->postStripeEvents([$event]);

        $this->assertSame('refunded', $historicalPayment->fresh()->status);
        $this->assertSame('refunded', $historicalOperation->fresh()->state);
        $this->assertSame('pending', $currentPayment->fresh()->status);
        $this->assertSame('pending', $currentOperation->fresh()->state);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
    }

    public function test_unknown_charter_refund_identity_is_persisted_and_blocks_known_reservation(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_refund_known', 'cs_a3_refund_known');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $event = $this->stripeEvent('evt_a3_refund_unknown', 'charge.refunded', (object) [
            'id' => 'ch_a3_refund_unknown', 'payment_intent' => 'pi_a3_refund_unknown',
            'amount' => 1599000, 'amount_refunded' => 1599000, 'currency' => 'usd',
            'metadata' => (object) ['billing_context' => 'charter_reservation', 'reservation_id' => (string) $reservation->id],
        ]);

        $this->postStripeEvents([$event]);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_refund_unknown', 'reservation_id' => $reservation->id,
            'flight_request_id' => $flight->id, 'code' => 'charter_webhook_identity_unresolved', 'status' => 'open',
        ]);
        $retry = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)
            ->acquire($reservation->fresh(), $flight->fresh(), $payment->user_id, 'payment_intent', 1599000, 'USD', []);
        $this->assertSame('FINANCIAL_REVIEW_REQUIRED', $retry['conflict']);
    }

    public function test_refund_failed_after_full_refund_cannot_restore_paid_or_pending_state(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_refund_failed_late', 'cs_a3_refund_failed_late');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'succeeded');
        $payment->update(['status' => 'paid', 'paid_at' => now()]);
        $metadata = (object) $this->operationMetadata($operation, $reservation, $flight, $payment);
        $completed = $this->stripeEvent('evt_a3_refund_completed_first', 'charge.refunded', (object) [
            'id' => 'ch_a3_refund_failed_late', 'payment_intent' => 'pi_a3_refund_failed_late',
            'amount' => 1599000, 'amount_refunded' => 1599000, 'currency' => 'usd', 'metadata' => $metadata,
        ]);
        $failed = $this->stripeEvent('evt_a3_refund_failed_late', 'refund.failed', (object) [
            'id' => 're_a3_refund_failed_late', 'payment_intent' => 'pi_a3_refund_failed_late',
            'amount' => 1599000, 'currency' => 'usd', 'status' => 'failed', 'metadata' => $metadata,
        ]);

        $this->postStripeEvents([$completed, $failed]);

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('refunded', $operation->fresh()->state);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertSame('refunded', $flight->fresh()->payment_status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_refund_failed_late',
            'code' => 'charter_refund_event_requires_charge_reconciliation', 'status' => 'open',
        ]);
    }

    public function test_unknown_stripe_identity_with_exact_reservation_metadata_opens_financial_block(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_known_payment', 'cs_a3_known_payment');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $event = $this->stripeEvent('evt_a3_unknown_identity', 'payment_intent.succeeded', (object) [
            'id' => 'pi_a3_unknown_identity', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => (object) [
                'billing_context' => 'charter_reservation', 'reservation_id' => (string) $reservation->id,
            ],
        ]);

        $this->postStripeEvents([$event]);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_unknown_identity',
            'reservation_id' => $reservation->id, 'flight_request_id' => $flight->id,
            'code' => 'charter_webhook_identity_unresolved', 'status' => 'open',
        ]);
        $retry = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)
            ->acquire($reservation->fresh(), $flight->fresh(), $payment->user_id, 'payment_intent', 1599000, 'USD', []);
        $this->assertSame('FINANCIAL_REVIEW_REQUIRED', $retry['conflict']);
    }

    public function test_contradictory_operation_metadata_opens_block_without_changing_payment(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_contradictory_identity', 'cs_a3_contradictory_identity');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        $metadata = $this->operationMetadata($operation, $reservation, $flight, $payment);
        $metadata['charter_payment_generation'] = '2';
        $event = $this->stripeEvent('evt_a3_contradictory_identity', 'payment_intent.succeeded', (object) [
            'id' => 'pi_a3_contradictory_identity', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => (object) $metadata,
        ]);

        $this->postStripeEvents([$event]);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending_payment', $reservation->fresh()->status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'stripe_payment_intent_id' => 'pi_a3_contradictory_identity',
            'reservation_id' => $reservation->id,
            'code' => 'charter_webhook_identity_contradiction', 'status' => 'open',
        ]);
        $retry = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)
            ->acquire($reservation->fresh(), $flight->fresh(), $payment->user_id, 'payment_intent', 1599000, 'USD', []);
        $this->assertSame('FINANCIAL_REVIEW_REQUIRED', $retry['conflict']);
    }

    private function operationMetadata(CharterPaymentOperation $operation, Reserva $reservation,
        SolicitudVuelo $flight, Pago $payment): array
    {
        return ['charter_payment_operation_id' => (string) $operation->id,
            'charter_payment_generation' => (string) $operation->generation,
            'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
            'charter_payment_id' => (string) $payment->id, 'reservation_id' => (string) $reservation->id,
            'flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id,
            'financial_product' => 'charter_reservation', 'payment_mode' => (string) $operation->stripe_mode,
            'livemode' => $operation->livemode ? 'true' : 'false'];
    }

    private function stripeEvent(string $id, string $type, object $object): object
    {
        return (object) ['id' => $id, 'type' => $type, 'created' => now()->timestamp, 'livemode' => true,
            'data' => (object) ['object' => $object]];
    }

    private function postStripeEvents(array $events): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_test', 'services.stripe.webhook_secret_mode' => 'live']);
        $this->mockWebhookVerifier()->shouldReceive('constructEvent')->times(count($events))->andReturn(...$events);
        foreach ($events as $_event) {
            $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();
        }
    }

    private function createCharterOperation(Reserva $reservation, SolicitudVuelo $flight, Pago $payment,
        string $channel, int $generation, string $state): CharterPaymentOperation
    {
        $stripeObjectId = $channel === 'checkout'
            ? (string) $payment->stripe_checkout_session_id
            : (string) $payment->stripe_payment_intent_id;
        $previous = CharterPaymentOperation::query()->where('reservation_id', $reservation->id)
            ->orderByDesc('generation')->first();
        if ($previous) {
            app(\App\Servicios\Pagos\CharterPaymentOperationService::class)->markConfirmedNotChargeable(
                $previous, $previous->channel === 'checkout' ? 'checkout_session_expired' : 'payment_intent_canceled',
            );
        } else {
            $payment->forceFill([
                'provider' => 'manual', 'stripe_payment_intent_id' => null,
                'stripe_checkout_session_id' => null, 'transaction_reference' => null,
                'gateway_response' => ['contract_signature_placeholder' => true],
            ])->save();
        }
        $result = app(\App\Servicios\Pagos\CharterPaymentOperationService::class)->acquire(
            $reservation->fresh(), $flight->fresh(), (int) $flight->client_id, $channel,
            1599000, 'USD', ['amount' => 1599000, 'currency' => 'usd', 'metadata' => []],
        );
        if (isset($result['conflict']) || ! ($result['should_call_stripe'] ?? false)) {
            throw new \RuntimeException('Unable to create the scoped LIVE operation through the payment service: '.($result['conflict'] ?? 'unexpected replay'));
        }
        $operation = $result['operation'];
        if ($generation !== (int) $operation->generation) {
            throw new \RuntimeException('Payment service produced an unexpected Charter generation.');
        }
        app(\App\Servicios\Pagos\CharterPaymentOperationService::class)->complete(
            $operation->fresh(), $stripeObjectId,
            ['id' => $stripeObjectId, 'client_secret' => 'synthetic_'.$stripeObjectId.'_secret'],
        );
        if ($previous) $payment->delete();
        $operation->forceFill(['state' => $state])->save();
        return $operation->fresh();
    }

    /**
     * @return array{0: SolicitudVuelo, 1: Reserva, 2: Pago}
     */
    private function createPendingReservationContext(string $paymentIntentId, string $checkoutSessionId): array
    {
        $client = Usuario::factory()->create([
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'email' => 'client.webhook.pending@test.dev',
        ]);

        $providerUser = Usuario::factory()->create([
            'role' => Usuario::ROLE_PROVIDER,
            'status' => 'active',
            'email' => 'provider.webhook.pending@test.dev',
        ]);

        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id,
            'company_name' => 'Provider Webhook Pending',
            'commercial_name' => 'Provider Webhook Pending',
            'approval_status' => 'approved',
        ]);

        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id,
            'model' => 'Citation Webhook',
            'category' => 'Light Jet',
            'registration' => 'XA-WHP1',
            'capacity' => 6,
            'base_airport' => 'MMMX',
            'range_km' => 2400,
            'speed_kmh' => 690,
            'hourly_rate' => 5000,
            'climb_descent_minutes' => 30,
            'status' => 'active',
            'currency' => 'USD',
        ]);

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'origin' => 'MMMX',
            'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(4)->setTime(10, 0),
            'departure_date' => now()->addDays(4)->toDateString(),
            'departure_time' => '10:00',
            'passengers' => 3,
            'trip_type' => 'one_way',
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'final_price' => 15990,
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
            'stripe_checkout_session_id' => $checkoutSessionId,
            'stripe_payment_intent_id' => $paymentIntentId,
        ]);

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

        $reservation = Reserva::query()->create([
            'client_id' => $client->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flightRequest->id,
            'quote_id' => $quote->id,
            'reservation_code' => 'PV-WEBHOOK-PENDING',
            'status' => 'pending_payment',
            'total_amount' => 15990,
            'currency' => 'USD',
        ]);
        $reservation = app(\App\Servicios\Reservas\CommercialSnapshotService::class)
            ->persistIfMissing($reservation);

        $payment = Pago::query()->create([
            'user_id' => $client->id,
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flightRequest->id,
            'payment_type' => 'reservation',
            'amount' => 15990,
            'currency' => 'USD',
            'provider' => 'stripe',
            'transaction_reference' => $paymentIntentId,
            'stripe_checkout_session_id' => $checkoutSessionId,
            'stripe_payment_intent_id' => $paymentIntentId,
            'status' => 'pending',
        ]);

        return [$flightRequest, $reservation, $payment];
    }

    /**
     * @return array{0: SolicitudVuelo, 1: Reserva, 2: Pago}
     */
    private function createPaidReservationContext(): array
    {
        $client = Usuario::factory()->create([
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'email' => 'client.webhook.paid@test.dev',
        ]);

        $providerUser = Usuario::factory()->create([
            'role' => Usuario::ROLE_PROVIDER,
            'status' => 'active',
            'email' => 'provider.webhook.paid@test.dev',
        ]);

        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id,
            'company_name' => 'Provider Webhook Paid',
            'commercial_name' => 'Provider Webhook Paid',
            'approval_status' => 'approved',
        ]);

        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id,
            'model' => 'Citation Paid',
            'category' => 'Light Jet',
            'registration' => 'XA-WHP2',
            'capacity' => 6,
            'base_airport' => 'MMMX',
            'range_km' => 2400,
            'speed_kmh' => 690,
            'hourly_rate' => 5000,
            'climb_descent_minutes' => 30,
            'status' => 'active',
            'currency' => 'USD',
        ]);

        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'origin' => 'MMMX',
            'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(4)->setTime(10, 0),
            'departure_date' => now()->addDays(4)->toDateString(),
            'departure_time' => '10:00',
            'passengers' => 3,
            'trip_type' => 'one_way',
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'final_price' => 15990,
            'currency' => 'USD',
            'status' => 'reserved',
            'workflow_status' => 'vuelo confirmado',
            'payment_status' => 'paid',
            'pricing_context' => [
                'flight_cost' => 15000,
                'base_amount' => 15000,
                'total_amount' => 15990,
                'selected_card_price' => 15990,
                'total' => 15990,
                'final_price' => 15990,
            ],
            'stripe_checkout_session_id' => 'cs_paid_client_001',
            'stripe_payment_intent_id' => 'pi_paid_client_001',
        ]);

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

        $reservation = Reserva::query()->create([
            'client_id' => $client->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flightRequest->id,
            'quote_id' => $quote->id,
            'reservation_code' => 'PV-WEBHOOK-PAID',
            'status' => 'confirmed',
            'total_amount' => 15990,
            'currency' => 'USD',
            'confirmed_at' => now(),
        ]);

        $payment = Pago::query()->create([
            'user_id' => $client->id,
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flightRequest->id,
            'payment_type' => 'reservation',
            'amount' => 15990,
            'currency' => 'USD',
            'provider' => 'stripe',
            'transaction_reference' => 'pi_paid_client_001',
            'stripe_checkout_session_id' => 'cs_paid_client_001',
            'stripe_payment_intent_id' => 'pi_paid_client_001',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        return [$flightRequest, $reservation, $payment];
    }
}
