<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\Cotizacion;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class StripeWebhookClientAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['charter_payments.payment_writes_enabled' => true]);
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
        config()->set('services.stripe.webhook_secret', 'whsec_test');

        $event = (object) [
            'id' => 'evt_webhook_success_001',
            'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp,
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

        $webhookAlias = Mockery::mock('alias:Stripe\Webhook');
        $webhookAlias
            ->shouldReceive('constructEvent')
            ->twice()
            ->andReturn($event, $event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();
        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $flightRequest->refresh();
        $reservation->refresh();
        $payment->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $flightRequest->payment_status);
            $this->assertSame(0, \App\Modelos\Notificacion::where('type', 'flight.confirmed')->where('provider_id', $flightRequest->assigned_provider_id)->count());
        $this->assertSame('paid', $reservation->status);
        $this->assertSame(1, Pago::query()->where('flight_request_id', $flightRequest->id)->count());
        $this->assertDatabaseHas('webhook_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_webhook_success_001',
            'status' => 'processed',
        ]);
        $this->assertSame(1, RegistroAuditoria::query()->where('action', 'stripe_webhook_payment_confirmed')->count());
        $this->assertSame(1, RegistroAuditoria::query()->where('action', 'stripe_webhook_duplicate_ignored')->count());
    }

    public function test_late_payment_success_preserves_cancelled_reservation_and_records_payment(): void
    {
        [$flightRequest, $reservation] = $this->createPendingReservationContext(
            paymentIntentId: 'pi_cancelled_success_001',
            checkoutSessionId: 'cs_cancelled_success_001',
        );
        $flightRequest->update(['status' => 'cancelled', 'workflow_status' => 'cancelada']);
        $reservation->update(['status' => 'cancelled']);
        config()->set('services.stripe.webhook_secret', 'whsec_test');

        $event = (object) [
            'id' => 'evt_cancelled_success_001',
            'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp,
            'data' => (object) ['object' => (object) [
                'id' => 'pi_cancelled_success_001',
                'status' => 'succeeded',
                'amount' => 1599000,
                'amount_received' => 1599000,
                'currency' => 'usd',
                'metadata' => (object) ['flight_request_id' => (string) $flightRequest->id],
            ]],
        ];
        Mockery::mock('alias:Stripe\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $this->assertSame('cancelled', $flightRequest->fresh()->status);
        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertDatabaseHas('payments', [
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flightRequest->id,
            'stripe_payment_intent_id' => 'pi_cancelled_success_001',
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'stripe_webhook_payment_received_after_cancellation',
            'module' => 'reservation_payments',
        ]);
    }

    public function test_completed_checkout_without_settled_payment_does_not_confirm_or_notify(): void
    {
        [$flight] = $this->createPendingReservationContext('pi_unsettled', 'cs_unsettled');
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $event = (object) ['id' => 'evt_unsettled', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'data' => (object) ['object' => (object) [
                'id' => 'cs_unsettled', 'payment_intent' => 'pi_unsettled', 'payment_status' => 'unpaid',
                'amount_total' => 1599000, 'currency' => 'usd',
                'metadata' => (object) ['flight_request_id' => (string) $flight->id],
            ]]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);
        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();
        $this->assertNotSame('paid', $flight->fresh()->payment_status);
        $this->assertSame(0, \App\Modelos\Notificacion::where('type', 'flight.confirmed')->count());
    }

    public function test_checkout_payment_intent_and_manual_finalization_share_one_payment_confirmation_path(): void
    {
        [$flight, $reservation] = $this->createPendingReservationContext('pi_converged', 'cs_converged');
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $metadata = (object) ['flight_request_id' => (string) $flight->id];
        $session = (object) ['id' => 'cs_converged', 'payment_intent' => 'pi_converged',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => $metadata];
        $intent = new \Stripe\PaymentIntent('pi_converged');
        $values = new \ReflectionProperty(\Stripe\StripeObject::class, '_values');
        $values->setValue($intent, ['id' => 'pi_converged', 'status' => 'succeeded',
            'amount' => 1599000, 'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => $metadata]);
        $checkoutEvent = (object) ['id' => 'evt_converged_checkout', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'data' => (object) ['object' => $session]];
        $intentEvent = (object) ['id' => 'evt_converged_intent', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'data' => (object) ['object' => $intent]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->times(4)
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
        config()->set('services.stripe.webhook_secret', 'whsec_test');

        $event = (object) [
            'id' => 'evt_webhook_out_of_order_001',
            'type' => 'payment_intent.payment_failed',
            'created' => now()->timestamp,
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

        $webhookAlias = Mockery::mock('alias:Stripe\Webhook');
        $webhookAlias->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $flightRequest->refresh();
        $reservation->refresh();
        $payment->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $flightRequest->payment_status);
        $this->assertSame('confirmed', $reservation->status);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $payment->user_id,
            'action' => 'stripe_webhook_out_of_order_ignored',
            'module' => 'reservation_payments',
        ]);
    }

    public function test_exact_persisted_payment_intent_can_be_reconciled_without_metadata(): void
    {
        [$flightRequest, , $payment] = $this->createPendingReservationContext(
            paymentIntentId: 'pi_invalid_metadata_001',
            checkoutSessionId: 'cs_invalid_metadata_001',
        );
        config()->set('services.stripe.webhook_secret', 'whsec_test');

        $event = (object) [
            'id' => 'evt_invalid_metadata_001',
            'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp,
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

        $webhookAlias = Mockery::mock('alias:Stripe\Webhook');
        $webhookAlias->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=fake'])->assertOk();

        $flightRequest->refresh();
        $payment->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $flightRequest->payment_status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'stripe_webhook_payment_confirmed',
            'module' => 'reservation_payments',
        ]);
    }

    public function test_invalid_signature_webhook_is_rejected_and_audited(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test');

        $webhookAlias = Mockery::mock('alias:Stripe\Webhook');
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
        config()->set('services.stripe.webhook_secret', 'whsec_test');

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
            'created' => now()->timestamp,
            'data' => (object) ['object' => $object],
        ])->all();

        $webhookAlias = Mockery::mock('alias:Stripe\Webhook');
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
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $intent = (object) ['id' => 'pi_a3_exact', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => (object) [
                'charter_payment_operation_id' => (string) $operation->id,
                'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                'reservation_id' => (string) $reservation->id, 'flight_request_id' => (string) $flight->id,
                'client_id' => (string) $flight->client_id,
            ]];
        $event = (object) ['id' => 'evt_a3_exact', 'type' => 'payment_intent.succeeded', 'created' => now()->timestamp,
            'data' => (object) ['object' => $intent]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame($payment->id, $operation->fresh()->payment_id);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $reservation->fresh()->status);
    }

    public function test_checkout_completed_unpaid_keeps_exact_charter_operation_pending(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_unpaid', 'cs_a3_unpaid');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'checkout', 1, 'pending');
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $session = (object) ['id' => 'cs_a3_unpaid', 'payment_intent' => 'pi_a3_unpaid', 'payment_status' => 'unpaid',
            'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => (object) [
                'charter_payment_operation_id' => (string) $operation->id,
                'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                'reservation_id' => (string) $reservation->id, 'flight_request_id' => (string) $flight->id,
                'client_id' => (string) $flight->client_id,
            ]];
        $event = (object) ['id' => 'evt_a3_unpaid', 'type' => 'checkout.session.completed', 'created' => now()->timestamp,
            'data' => (object) ['object' => $session]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('pending', $operation->fresh()->state);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNotSame('paid', $reservation->fresh()->status);
    }

    public function test_failed_webhook_receipt_can_be_retried_after_processing_exception(): void
    {
        [$flight, $reservation, $payment] = $this->createPendingReservationContext('pi_a3_retry', 'cs_a3_retry');
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 1, 'pending');
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $event = (object) ['id' => 'evt_a3_retry', 'type' => 'payment_intent.succeeded', 'created' => now()->timestamp,
            'data' => (object) ['object' => (object) ['id' => 'pi_a3_retry', 'status' => 'succeeded',
                'amount' => 1599000, 'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => (object) [
                    'charter_payment_operation_id' => (string) $operation->id,
                    'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                    'reservation_id' => (string) $reservation->id, 'flight_request_id' => (string) $flight->id,
                    'client_id' => (string) $flight->client_id,
                ]]]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->twice()->andReturn($event, $event);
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
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $session = (object) ['id' => 'cs_a3_old', 'payment_status' => 'unpaid', 'metadata' => (object) [
            'charter_payment_operation_id' => (string) $oldOperation->id,
            'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $oldOperation->obligation_fingerprint,
            'charter_payment_id' => (string) $oldPayment->id, 'reservation_id' => (string) $reservation->id,
            'flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id,
        ]];
        $event = (object) ['id' => 'evt_a3_expired_old', 'type' => 'checkout.session.expired', 'created' => now()->timestamp,
            'data' => (object) ['object' => $session]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);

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
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $metadata = (object) ['charter_payment_operation_id' => (string) $operation->id,
            'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
            'charter_payment_id' => (string) $payment->id, 'reservation_id' => (string) $reservation->id,
            'flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id];
        $session = (object) ['id' => 'cs_a3_converged', 'payment_intent' => 'pi_a3_converged',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd', 'metadata' => $metadata];
        $intent = (object) ['id' => 'pi_a3_converged', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => $metadata];
        $events = [(object) ['id' => 'evt_a3_checkout_paid', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'data' => (object) ['object' => $session]],
            (object) ['id' => 'evt_a3_intent_paid', 'type' => 'payment_intent.succeeded',
                'created' => now()->timestamp, 'data' => (object) ['object' => $intent]]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->twice()->andReturn(...$events);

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
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $intent = (object) ['id' => 'pi_a3_failed_attempt', 'status' => 'requires_payment_method',
            'metadata' => (object) ['charter_payment_operation_id' => (string) $operation->id,
                'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                'charter_payment_id' => (string) $payment->id, 'reservation_id' => (string) $reservation->id,
                'flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id],
            'last_payment_error' => (object) ['message' => 'Declined']];
        $event = (object) ['id' => 'evt_a3_attempt_failed', 'type' => 'payment_intent.payment_failed',
            'created' => now()->timestamp, 'data' => (object) ['object' => $intent]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);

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
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $intent = (object) ['id' => 'pi_a3_refunded_then_success', 'status' => 'succeeded', 'amount' => 1599000,
            'amount_received' => 1599000, 'currency' => 'usd', 'metadata' => (object) [
                'charter_payment_operation_id' => (string) $operation->id,
                'charter_payment_generation' => '1', 'charter_obligation_fingerprint' => $operation->obligation_fingerprint,
                'charter_payment_id' => (string) $payment->id, 'reservation_id' => (string) $reservation->id,
                'flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id,
            ]];
        $event = (object) ['id' => 'evt_a3_refunded_then_success', 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'data' => (object) ['object' => $intent]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);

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
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        $session = (object) ['id' => 'cs_a3_legacy_checkout', 'payment_intent' => 'pi_a3_legacy_checkout',
            'payment_status' => 'paid', 'amount_total' => 1599000, 'currency' => 'usd',
            'metadata' => (object) ['flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id]];
        $event = (object) ['id' => 'evt_a3_legacy_checkout', 'type' => 'checkout.session.completed',
            'created' => now()->timestamp, 'data' => (object) ['object' => $session]];
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->once()->andReturn($event);

        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('pi_a3_legacy_checkout', $payment->fresh()->stripe_payment_intent_id);
        $this->assertSame('paid', $reservation->fresh()->status);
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
        $event = $this->stripeEvent('evt_a3_full_refund', 'charge.refunded', (object) [
            'id' => 'ch_a3_full_refund', 'payment_intent' => 'pi_a3_full_refund', 'amount' => 1599000,
            'amount_refunded' => 1599000, 'currency' => 'usd',
        ]);
        $olderPartial = $this->stripeEvent('evt_a3_older_partial_refund', 'charge.refunded', (object) [
            'id' => 'ch_a3_full_refund', 'payment_intent' => 'pi_a3_full_refund', 'amount' => 1599000,
            'amount_refunded' => 500000, 'currency' => 'usd',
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
        $partial = $this->stripeEvent('evt_a3_partial_refund', 'charge.refunded', (object) [
            'id' => 'ch_a3_partial_refund', 'payment_intent' => 'pi_a3_partial_refund', 'amount' => 1599000,
            'amount_refunded' => 500000, 'currency' => 'usd',
        ]);
        $mismatch = $this->stripeEvent('evt_a3_refund_mismatch', 'charge.refunded', (object) [
            'id' => 'ch_a3_refund_mismatch', 'payment_intent' => 'pi_a3_partial_refund', 'amount' => 1,
            'amount_refunded' => 1, 'currency' => 'mxn',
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
        $updated = $this->stripeEvent('evt_a3_refund_updated', 'refund.updated', (object) [
            'id' => 're_a3_review', 'payment_intent' => 'pi_a3_refund_review', 'amount' => 100000,
            'currency' => 'usd', 'status' => 'pending',
        ]);
        $failed = $this->stripeEvent('evt_a3_refund_failed', 'refund.failed', (object) [
            'id' => 're_a3_review', 'payment_intent' => 'pi_a3_refund_review', 'amount' => 100000,
            'currency' => 'usd', 'status' => 'failed',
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
        $historicalPayment->update(['status' => 'paid', 'paid_at' => now()]);
        $historicalOperation = $this->createCharterOperation($reservation, $flight, $historicalPayment, 'payment_intent', 1, 'succeeded');
        $currentPayment = Pago::query()->create(['user_id' => $historicalPayment->user_id, 'reservation_id' => $reservation->id,
            'flight_request_id' => $flight->id, 'payment_type' => 'reservation', 'amount' => '15990.00',
            'currency' => 'USD', 'provider' => 'stripe', 'status' => 'pending',
            'stripe_payment_intent_id' => 'pi_a3_refund_current', 'transaction_reference' => 'pi_a3_refund_current']);
        $currentOperation = $this->createCharterOperation($reservation, $flight, $currentPayment, 'payment_intent', 2, 'pending');
        $currentOperation->update(['stripe_payment_intent_id' => 'pi_a3_refund_current']);
        $event = $this->stripeEvent('evt_a3_refund_historical', 'charge.refunded', (object) [
            'id' => 'ch_a3_refund_historical', 'payment_intent' => 'pi_a3_refund_historical',
            'amount' => 1599000, 'amount_refunded' => 1599000, 'currency' => 'usd',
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
        $completed = $this->stripeEvent('evt_a3_refund_completed_first', 'charge.refunded', (object) [
            'id' => 'ch_a3_refund_failed_late', 'payment_intent' => 'pi_a3_refund_failed_late',
            'amount' => 1599000, 'amount_refunded' => 1599000, 'currency' => 'usd',
        ]);
        $failed = $this->stripeEvent('evt_a3_refund_failed_late', 'refund.failed', (object) [
            'id' => 're_a3_refund_failed_late', 'payment_intent' => 'pi_a3_refund_failed_late',
            'amount' => 1599000, 'currency' => 'usd', 'status' => 'failed',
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
        $operation = $this->createCharterOperation($reservation, $flight, $payment, 'payment_intent', 3, 'pending');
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
            'flight_request_id' => (string) $flight->id, 'client_id' => (string) $flight->client_id];
    }

    private function stripeEvent(string $id, string $type, object $object): object
    {
        return (object) ['id' => $id, 'type' => $type, 'created' => now()->timestamp,
            'data' => (object) ['object' => $object]];
    }

    private function postStripeEvents(array $events): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        Mockery::mock('alias:Stripe\\Webhook')->shouldReceive('constructEvent')->times(count($events))->andReturn(...$events);
        foreach ($events as $_event) {
            $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 'test'])->assertOk();
        }
    }

    private function createCharterOperation(Reserva $reservation, SolicitudVuelo $flight, Pago $payment,
        string $channel, int $generation, string $state): CharterPaymentOperation
    {
        $obligationFingerprint = hash('sha256', implode('|', [
            $reservation->id,
            trim((string) $reservation->commercial_snapshot_hash),
            1599000,
            'USD',
        ]));
        return CharterPaymentOperation::query()->create([
            'reservation_id' => $reservation->id, 'flight_request_id' => $flight->id,
            'user_id' => $flight->client_id, 'payment_id' => $payment->id,
            'obligation_fingerprint' => $obligationFingerprint, 'channel' => $channel,
            'state' => $state, 'generation' => $generation,
            'stripe_idempotency_key' => 'a3-test-'.$reservation->id.'-'.$generation,
            'amount_minor' => 1599000, 'currency' => 'USD', 'request_payload' => [],
            'stripe_payment_intent_id' => $channel === 'payment_intent' ? $payment->stripe_payment_intent_id : null,
            'stripe_checkout_session_id' => $channel === 'checkout' ? $payment->stripe_checkout_session_id : null,
        ]);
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
