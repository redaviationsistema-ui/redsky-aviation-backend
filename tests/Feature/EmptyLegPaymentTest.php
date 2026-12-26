<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegBookingStatus;
use App\Enumeraciones\EmptyLegFinancialStatus;
use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Modelos\TokenApi;
use App\Servicios\EmptyLegs\EmptyLegBookingService;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegRefundService;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\Support\FakeEmptyLegPaymentGateway;
use Tests\TestCase;

class EmptyLegPaymentTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    private FakeEmptyLegPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL with Empty Leg protection migrations.');
        }
        config([
            'app.env' => 'testing',
            'empty_legs.bookings_enabled' => true,
            'empty_legs.payments_enabled' => true,
            'empty_legs.live_payments_enabled' => true,
            'empty_legs.balance_due_days' => 30,
            'services.stripe.secret' => 'sk_live_phase6afakeonly',
            'services.stripe.publishable' => 'pk_live_phase6afakeonly',
            'services.stripe.webhook_secret' => 'whsec_live_phase6a_fakeonly',
            'services.stripe.webhook_secret_mode' => 'live',
            'services.stripe.test_secret' => 'sk_test_phase6afakeonly',
            'services.stripe.test_publishable' => 'pk_test_phase6afakeonly',
            'services.stripe.test_webhook_secret' => 'whsec_test_phase6a_fakeonly',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);
        $this->gateway = new FakeEmptyLegPaymentGateway;
        $this->app->instance(EmptyLegPaymentGateway::class, $this->gateway);
    }

    public function test_real_booking_deposit_requires_immutable_current_terms_acceptance(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        DB::table('empty_leg_terms_acceptances')->where('booking_id', $booking->id)->delete();
        $path = $this->bookingUrl($booking);
        $terms = $this->getJson($path.'/terms')->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('accepted', false)
            ->json('terms');

        $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'terms-required-'.Str::uuid()])
            ->assertConflict()->assertJsonPath('message', 'terms_acceptance_required');
        $accepted = $this->postJson($path.'/terms/accept', [
            'accepted' => true, 'version' => $terms['version'], 'content_sha256' => $terms['content_sha256'],
        ], ['Idempotency-Key' => 'terms-accept-'.Str::uuid()])->assertCreated()
            ->assertJsonPath('accepted', true)->assertJsonPath('version', $terms['version']);

        $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'terms-payment-'.Str::uuid()])
            ->assertCreated();
        $this->assertDatabaseHas('empty_leg_terms_acceptances', [
            'booking_id' => $booking->id, 'user_id' => $client->id,
            'terms_version_id' => \App\Modelos\EmptyLegTermsVersion::query()->where('version', $terms['version'])->value('id'),
        ]);
        self::assertNotEmpty($accepted->json('accepted_at'));
    }

    public function test_deposit_confirms_once_preserves_inventory_and_blocks_balance_until_contract_signature(): void
    {
        [$booking, $client] = $this->heldBooking(2, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);

        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.actions.deposit.amount_minor', 245000)
            ->assertJsonPath('availability.actions.full.amount_minor', 490000)
            ->assertJsonPath('availability.passengers_complete', true)
            ->assertJsonPath('availability.payments_enabled', true)
            ->assertJsonPath('availability.payments_available', true)
            ->assertJsonPath('availability.payment_mode', 'live')
            ->assertJsonPath('availability.stripe_publishable_key', 'pk_live_phase6afakeonly')
            ->assertJsonPath('availability.deposit_minor', 245000);
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-deposit-001'])
            ->assertCreated()->assertJsonPath('payment.purpose', 'deposit')
            ->assertJsonPath('payment.amount_requested_minor', 245000)->assertJsonPath('payment.status', 'requires_action');
        $intent = $this->succeed($created->json('payment.id'), 245000);
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_phase6a_deposit', now('UTC')->timestamp, 'webhook');
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_phase6a_deposit', now('UTC')->timestamp, 'webhook');

        $booking->refresh();
        $booking->load('publication.emptyLeg.protection');
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $booking->status);
        $this->assertSame(EmptyLegFinancialStatus::PartiallyPaid, $booking->financial_status);
        $this->assertSame(245000, (int) $booking->paid_minor);
        $this->assertSame(245000, (int) $booking->total_minor - (int) $booking->paid_minor);
        $this->assertSame('booked', data_get($booking->publication->emptyLeg->protection, 'status.value', $booking->publication->emptyLeg->protection->status));
        $this->assertSame(2, (int) $booking->publication->bookings()->where('status', 'confirmed')->sum('quantity'));

        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.actions.balance', null)
            ->assertJsonFragment(['contract_signature_required']);
        $this->postJson($url.'/payment-intents', ['purpose' => 'balance'], ['Idempotency-Key' => 'phase6a-balance-001'])
            ->assertConflict()->assertJsonFragment(['contract_signature_required']);

        $booking->refresh();
        $this->assertSame(EmptyLegFinancialStatus::PartiallyPaid, $booking->financial_status);
        $this->assertSame(245000, (int) $booking->paid_minor);
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $booking->status);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_balance_is_available_only_after_current_client_contract_signature_is_persisted(): void
    {
        [$booking, $client] = $this->heldBooking(2, 50);
        $booking->forceFill([
            'status' => EmptyLegBookingStatus::Confirmed,
            'financial_status' => EmptyLegFinancialStatus::PartiallyPaid,
            'paid_minor' => 245000,
            'balance_due_at' => now('UTC')->addDays(5),
        ])->save();
        $this->persistVerifiedContractSignature($booking, $client->id);
        $this->withToken(TokenApi::issue($client));

        $this->getJson($this->bookingUrl($booking).'/payment-availability')->assertOk()
            ->assertJsonPath('availability.actions.balance.amount_minor', 245000);
        $created = $this->postJson($this->bookingUrl($booking).'/payment-intents', ['purpose' => 'balance'],
            ['Idempotency-Key' => 'phase6a-signed-balance-001'])
            ->assertCreated()->assertJsonPath('payment.amount_requested_minor', 245000);
        $intent = $this->succeed($created->json('payment.id'), 245000);
        app(EmptyLegPaymentWebhookService::class)->applyIntent(
            $intent, 'payment_intent.succeeded', 'evt_phase6a_signed_balance', now('UTC')->timestamp, 'webhook',
        );

        $this->assertSame(EmptyLegFinancialStatus::Paid, $booking->fresh()->financial_status);
        $this->assertSame(490000, (int) $booking->fresh()->paid_minor);
    }

    public function test_existing_balance_intent_is_quarantined_if_signature_is_no_longer_verified_on_confirmation(): void
    {
        [$booking, $client] = $this->heldBooking(2, 50);
        $booking->forceFill([
            'status' => EmptyLegBookingStatus::Confirmed,
            'financial_status' => EmptyLegFinancialStatus::PartiallyPaid,
            'paid_minor' => 245000,
            'balance_due_at' => now('UTC')->addDays(5),
        ])->save();
        $contract = $this->persistVerifiedContractSignature($booking, $client->id);
        $this->withToken(TokenApi::issue($client));
        $created = $this->postJson($this->bookingUrl($booking).'/payment-intents', ['purpose' => 'balance'],
            ['Idempotency-Key' => 'phase6a-stale-signature-balance'])
            ->assertCreated();

        $contract->forceFill(['status' => 'signing', 'signed_at' => null])->save();
        $contract->documents()->firstOrFail()->forceFill(['signature_status' => 'signing', 'signed_at' => null])->save();
        $intent = $this->succeed($created->json('payment.id'), 245000);
        app(EmptyLegPaymentWebhookService::class)->applyIntent(
            $intent, 'payment_intent.succeeded', 'evt_phase6a_stale_signature_balance', now('UTC')->timestamp, 'webhook',
        );

        $booking->refresh();
        $this->assertSame(EmptyLegFinancialStatus::ReviewRequired, $booking->financial_status);
        $this->assertSame(490000, (int) $booking->paid_minor, 'A captured Stripe amount remains recorded for financial reconciliation.');
        $this->assertDatabaseHas('empty_leg_financial_exceptions', [
            'payment_attempt_id' => EmptyLegPaymentAttempt::query()->where('uuid', $created->json('payment.id'))->value('id'),
            'exception_type' => 'invalid_payment',
            'code' => 'contract_signature_required',
            'status' => 'open',
        ]);
        $this->assertSame(0, EmptyLegRefund::query()->where('booking_id', $booking->id)->count(),
            'No refund is automated while the refund policy is awaiting approval.');
    }

    public function test_full_payment_and_zero_deposit_policy_never_create_zero_intents(): void
    {
        [$booking, $client] = $this->heldBooking(1, 0);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.actions.full.amount_minor', 245000)
            ->assertJsonPath('availability.actions.deposit', null)
            ->assertJsonFragment(['zero_deposit_requires_full_payment']);
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-zero-deposit'])->assertConflict();
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'full'], ['Idempotency-Key' => 'phase6a-full-001'])
            ->assertCreated()->assertJsonPath('payment.amount_requested_minor', 245000);
        app(EmptyLegPaymentWebhookService::class)->applyIntent($this->succeed($created->json('payment.id'), 245000),
            'payment_intent.succeeded', 'evt_phase6a_full', now('UTC')->timestamp, 'webhook');
        $booking->refresh();
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $booking->status);
        $this->assertSame(EmptyLegFinancialStatus::Paid, $booking->financial_status);
        $this->assertSame(245000, (int) $booking->paid_minor);
    }

    public function test_duplicate_keys_active_attempts_ownership_and_client_amount_tampering_are_rejected(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit', 'amount' => 1], ['Idempotency-Key' => 'phase6a-tamper'])->assertUnprocessable();
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-key-001'])->assertCreated();
        $same = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-key-001'])->assertCreated();
        $this->assertSame($created->json('payment.id'), $same->json('payment.id'));
        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.payments_available', false)
            ->assertJsonPath('availability.actions', [])
            ->assertJsonPath('availability.stripe_publishable_key', 'pk_live_phase6afakeonly')
            ->assertJsonFragment(['payment_attempt_in_progress']);
        $this->postJson($url.'/payment-intents', ['purpose' => 'full'], ['Idempotency-Key' => 'phase6a-key-001'])->assertConflict()
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-key-002'])->assertConflict()
            ->assertJsonPath('code', 'PAYMENT_ATTEMPT_IN_PROGRESS');

        $other = $this->client();
        $this->withToken(TokenApi::issue($other));
        $this->getJson($url.'/payment-availability')->assertNotFound();
        $this->getJson($url.'/payments')->assertNotFound();
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-foreign'])->assertTooManyRequests();
    }

    public function test_lost_stripe_create_response_is_recovered_without_creating_a_second_intent(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $key = 'phase6a-lost-response';
        $this->gateway->timeoutAfterCreate = true;

        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key])
            ->assertStatus(503)->assertJsonPath('code', 'PAYMENT_CREATION_UNCERTAIN');
        $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame('creating', $attempt->status->value);
        $this->assertSame('creation_outcome_uncertain', $attempt->failure_code);
        $firstIntentId = $this->gateway->findPaymentIntent((string) $attempt->uuid)->id;

        $recovered = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key])
            ->assertCreated()->assertJsonPath('payment.id', $attempt->uuid);
        $this->assertSame($firstIntentId, $this->gateway->findPaymentIntent((string) $attempt->uuid)->id);
        $this->assertSame(1, count($this->gateway->intents));
        $this->assertSame(['enabled' => true, 'allow_redirects' => 'never'], $this->gateway->createdParameters[0]['automatic_payment_methods']);
        $this->assertNotNull($recovered->json('client_secret'));
    }

    public function test_expired_stripe_idempotency_window_never_creates_a_new_intent_automatically(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $this->gateway->timeoutAfterCreate = true;
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-old-key'])
            ->assertStatus(503);
        $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt->forceFill(['created_at' => now('UTC')->subHours(24), 'updated_at' => now('UTC')->subHours(24)])->save();
        $this->gateway->intents = [];
        $this->gateway->intentKeys = [];

        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-old-key'])
            ->assertConflict()->assertJsonPath('code', 'PAYMENT_CREATION_REQUIRES_REVIEW');
        $this->assertSame(0, count($this->gateway->intents));
        $this->assertDatabaseHas('empty_leg_financial_exceptions', [
            'payment_attempt_id' => $attempt->id,
            'exception_type' => 'payment_creation_uncertain',
            'status' => 'open',
        ]);
        $this->assertSame(EmptyLegFinancialStatus::ReviewRequired, $booking->fresh()->financial_status);
    }

    public function test_feature_gate_incomplete_passengers_and_stripe_minimum_fail_closed(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50, false);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.passengers_complete', false)
            ->assertJsonFragment(['passengers_incomplete']);
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-no-passengers'])->assertConflict();

        config(['empty_legs.payments_enabled' => false]);
        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.payments_enabled', false)
            ->assertJsonPath('availability.payments_available', false)
            ->assertJsonPath('availability.actions', [])
            ->assertJsonPath('availability.total_minor', 245000)
            ->assertJsonPath('availability.stripe_publishable_key', null);
        $this->postJson($url.'/payment-intents', ['purpose' => 'full'], ['Idempotency-Key' => 'phase6a-disabled'])->assertServiceUnavailable()
            ->assertJsonPath('code', 'EMPTY_LEG_PAYMENTS_UNAVAILABLE');
        $this->assertSame(0, EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->count());

        config(['empty_legs.payments_enabled' => true]);
        config(['services.stripe.secret' => 'sk_test_incompatible']);
        $this->postJson($url.'/payment-intents', ['purpose' => 'full'], ['Idempotency-Key' => 'phase6a-live-key-rejected'])->assertServiceUnavailable()
            ->assertJsonPath('code', 'EMPTY_LEG_PAYMENTS_UNAVAILABLE');
        $this->assertSame(0, EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->count());
        config(['services.stripe.secret' => 'sk_live_phase6afakeonly']);
        $this->putJson($url.'/passengers', ['passengers' => [['full_name' => 'Pasajero Uno']]])->assertOk();

        config(['services.stripe.publishable' => 'pk_test_wrong_environment']);
        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.actions', [])
            ->assertJsonPath('availability.stripe_publishable_key', null)
            ->assertJsonFragment(['stripe_live_publishable_key_required']);
        config(['services.stripe.publishable' => 'pk_live_phase6afakeonly']);
        $this->getJson($url.'/payment-availability')->assertOk()
            ->assertJsonPath('availability.payments_enabled', true)
            ->assertJsonPath('availability.actions.full.amount_minor', 245000);

        $smallLeg = $this->published(2, 50, 20);
        $smallBooking = $this->hold($smallLeg, 1, 'hold-small')->assertCreated()->json('booking.id');
        $small = EmptyLegBooking::query()->findOrFail($smallBooking);
        $this->putJson($this->bookingUrl($small).'/passengers', ['passengers' => [['full_name' => 'Pasajero Uno']]])->assertOk();
        $this->getJson($this->bookingUrl($small).'/payment-availability')->assertOk()
            ->assertJsonPath('availability.actions', [])
            ->assertJsonFragment(['amount_below_or_above_stripe_limit']);
    }

    public function test_live_disabled_rejects_new_attempt_without_calling_gateway(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        config(['empty_legs.live_payments_enabled' => false]);

        $this->postJson($this->bookingUrl($booking).'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'd1-live-new-disabled'])->assertServiceUnavailable()
            ->assertJsonPath('code', 'EMPTY_LEG_PAYMENTS_UNAVAILABLE');

        $this->assertSame([], $this->gateway->createdParameters);
        $this->assertSame(0, EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->count());
    }

    public function test_live_disabled_blocks_idempotent_replay_of_creating_attempt_before_stripe_io(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $key = 'd1-live-replay-disabled';
        $attempt = EmptyLegPaymentAttempt::query()->create([
            'uuid' => (string) Str::uuid(), 'booking_id' => $booking->id, 'purpose' => 'deposit', 'status' => 'creating',
            'currency' => $booking->currency, 'amount_requested_minor' => (int) $booking->deposit_minor,
            'amount_received_minor' => 0, 'idempotency_key_hash' => hash('sha256', $key),
            'request_fingerprint' => hash('sha256', json_encode([$booking->id, 'deposit'], JSON_THROW_ON_ERROR)),
            'stripe_idempotency_key' => 'empty-leg-payment-intent:'.$booking->id.':'.Str::uuid(),
            'livemode' => true, 'stripe_mode' => 'live', 'financial_scope' => 'live',
        ]);
        $booking->forceFill(['financial_status' => EmptyLegFinancialStatus::Processing])->save();
        config(['empty_legs.live_payments_enabled' => false]);

        $this->postJson($this->bookingUrl($booking).'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => $key])->assertServiceUnavailable()
            ->assertJsonPath('code', 'EMPTY_LEG_PAYMENTS_UNAVAILABLE')
            ->assertJsonMissingPath('client_secret');

        $this->assertSame(0, count($this->gateway->intents));
        $this->assertSame('creating', $attempt->fresh()->status->value);
    }

    public function test_live_disabled_blocks_existing_intent_replay_and_recovery_secret_delivery(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $key = 'd1-live-existing-intent';
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key])
            ->assertCreated();
        $attemptId = $created->json('payment.id');
        $this->assertNotNull($created->json('client_secret'));
        $this->assertCount(1, $this->gateway->createdParameters);
        config(['empty_legs.live_payments_enabled' => false]);

        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key])
            ->assertServiceUnavailable()->assertJsonMissingPath('client_secret');
        $this->postJson($url.'/payments/'.$attemptId.'/recover')
            ->assertServiceUnavailable()->assertJsonMissingPath('client_secret');

        $this->assertCount(1, $this->gateway->createdParameters);
        $this->assertSame(\App\Enumeraciones\EmptyLegPaymentAttemptStatus::RequiresAction,
            EmptyLegPaymentAttempt::query()->where('uuid', $attemptId)->firstOrFail()->status);
    }

    public function test_live_disabled_does_not_block_reconciliation_of_a_previously_confirmed_payment(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'd1-reconcile-disabled'])->assertCreated();
        $attemptId = $created->json('payment.id');
        $intent = $this->gateway->retrievePaymentIntent((string) EmptyLegPaymentAttempt::query()->where('uuid', $attemptId)->value('stripe_payment_intent_id'));
        $intent->status = 'succeeded';
        $intent->amount_received = (int) $booking->deposit_minor;
        config(['empty_legs.live_payments_enabled' => false]);

        $this->postJson($url.'/payments/'.$attemptId.'/reconcile')->assertOk()
            ->assertJsonPath('payment.status', 'succeeded');
        $this->assertSame((int) $booking->deposit_minor, (int) $booking->fresh()->paid_minor);
    }

    public function test_late_success_is_recorded_and_refunded_without_reacquiring_seats(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-late-001'])->assertCreated();
        $intent = $this->succeed($created->json('payment.id'), 122500);
        $booking->update(['expires_at' => now('UTC')->subMinute()]);
        app(EmptyLegBookingService::class)->expire();
        $replacement = $this->postJson('/api/v1/client/empty-legs/'.$booking->publication->empty_leg_id.'/bookings',
            ['quantity' => 1], ['Idempotency-Key' => 'phase6a-reassigned-'.Str::uuid()])->assertCreated();
        $replacementBooking = EmptyLegBooking::query()->with('publication.emptyLeg.protection')->findOrFail($replacement->json('booking.id'));
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_phase6a_late', now('UTC')->timestamp, 'webhook');

        $booking->refresh();
        $this->assertSame(EmptyLegBookingStatus::Expired, $booking->status);
        $this->assertSame(EmptyLegFinancialStatus::Refunded, $booking->financial_status);
        $this->assertSame(122500, (int) $booking->paid_minor);
        $refund = EmptyLegRefund::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame('late_payment', $refund->reason);
        $this->assertSame('succeeded', $refund->status->value);
        $this->assertSame('held', $replacementBooking->fresh()->status->value);
        $this->assertSame('held', $replacementBooking->publication->emptyLeg->protection->status);

        app(EmptyLegRefundService::class)->process((int) $refund->id);
        $booking->refresh();
        $refund->refresh();
        $this->assertSame('succeeded', $refund->status->value, json_encode($refund->getAttributes()));
        $this->assertSame('succeeded', $refund->status->value);
        $this->assertSame(122500, (int) $booking->refunded_minor);
        $this->assertSame(EmptyLegFinancialStatus::Refunded, $booking->financial_status);
        $this->assertSame(0, (int) $booking->publication->bookings()->where('status', 'confirmed')->sum('quantity'));
    }

    public function test_wrong_amount_requires_review_and_out_of_order_failure_cannot_reverse_success(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $url = $this->bookingUrl($booking);
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-mismatch'])->assertCreated();
        $intent = $this->succeed($created->json('payment.id'), 120000);
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_phase6a_wrong_amount', now('UTC')->timestamp, 'webhook');
        $booking->refresh();
        $this->assertSame(EmptyLegBookingStatus::Held, $booking->status);
        $this->assertSame(EmptyLegFinancialStatus::Refunded, $booking->financial_status);
        $this->assertDatabaseHas('empty_leg_financial_exceptions', ['booking_id' => $booking->id, 'code' => 'amount_mismatch']);

        [$second, $secondClient] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($secondClient));
        $secondUrl = $this->bookingUrl($second);
        $deposit = $this->postJson($secondUrl.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-order'])->assertCreated();
        $paid = $this->succeed($deposit->json('payment.id'), 122500);
        $service = app(EmptyLegPaymentWebhookService::class);
        $service->applyIntent($paid, 'payment_intent.succeeded', 'evt_phase6a_order_ok', now('UTC')->timestamp, 'webhook');
        $this->assertDatabaseHas('empty_leg_payment_reconciliations', ['stripe_event_id' => 'evt_phase6a_order_ok', 'outcome_code' => 'payment_verified']);
        $second->refresh();
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $second->status, 'Verified deposit should confirm before stale failure arrives.');
        $paid->status = 'requires_payment_method';
        $service->applyIntent($paid, 'payment_intent.payment_failed', 'evt_phase6a_order_old', now('UTC')->subMinute()->timestamp, 'webhook');
        $second->refresh();
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $second->status);
        $this->assertSame(EmptyLegFinancialStatus::PartiallyPaid, $second->financial_status);
        $this->assertSame(122500, (int) $second->paid_minor);
    }

    public function test_failed_refund_keeps_a_persistent_retryable_obligation(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $created = $this->postJson($this->bookingUrl($booking).'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-refund-retry'])->assertCreated();
        $intent = $this->succeed($created->json('payment.id'), 122500);
        $booking->update(['status' => 'expired']);
        $this->gateway->failRefund = true;

        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_phase6a_refund_retry', now('UTC')->timestamp, 'webhook');
        $refund = EmptyLegRefund::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame('failed', $refund->status->value);
        $this->assertSame(1, (int) $refund->retry_count);
        $this->assertNotNull($refund->next_retry_at);
        $this->assertDatabaseHas('empty_leg_financial_exceptions', ['booking_id' => $booking->id, 'code' => 'booking_no_longer_payable']);

        $this->gateway->failRefund = false;
        $this->travel(3)->minutes();
        $this->artisan('skygroup:retry-empty-leg-refunds')->assertSuccessful();
        $refund->refresh();
        $booking->refresh();
        $this->assertSame('succeeded', $refund->status->value);
        $this->assertSame(122500, (int) $booking->refunded_minor);
        $this->assertSame(EmptyLegFinancialStatus::Refunded, $booking->financial_status);
    }

    public function test_no_passenger_names_or_client_secret_are_persisted(): void
    {
        [$booking, $client] = $this->heldBooking(1, 50);
        $this->withToken(TokenApi::issue($client));
        $created = $this->postJson($this->bookingUrl($booking).'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'phase6a-private'])->assertCreated();
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created->json('payment.id'))->firstOrFail();
        $this->assertStringContainsString('_secret_test_only', $created->json('client_secret'));
        $this->assertStringNotContainsString('secret', json_encode($attempt->getAttributes()));
        $this->assertStringNotContainsString('Pasajero', json_encode($attempt->getAttributes()));
        $this->getJson($this->bookingUrl($booking).'/payments/'.$attempt->uuid)->assertOk()
            ->assertJsonMissingPath('payment.client_secret')->assertJsonMissingPath('payment.stripe_payment_intent_id');
    }

    private function heldBooking(int $quantity, int $depositPercent, bool $addPassengers = true): array
    {
        $leg = $this->published(3, $depositPercent, 245000);
        $client = $this->client();
        $this->withToken(TokenApi::issue($client));
        $response = $this->hold($leg, $quantity, 'hold-payment-'.random_int(100000, 999999))->assertCreated();
        $booking = EmptyLegBooking::query()->with('publication.emptyLeg.protection')->findOrFail($response->json('booking.id'));
        if ($addPassengers) {
            $passengers = collect(range(1, $quantity))->map(fn ($position) => ['full_name' => 'Pasajero '.$position])->all();
            $this->putJson($this->bookingUrl($booking).'/passengers', ['passengers' => $passengers])->assertOk();
            $booking->load('passengers');
        }
        $this->acceptSyntheticTerms($booking);

        return [$booking, $client];
    }

    private function published(int $seats = 3, int $depositPercent = 50, int $price = 245000): EmptyLeg
    {
        $leg = $this->leg($seats, $depositPercent, $price);

        return app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, 'Preparado para pago de prueba');
    }

    private function hold(EmptyLeg $leg, int $quantity, string $key)
    {
        return $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => $quantity], ['Idempotency-Key' => $key]);
    }

    private function succeed(string $attemptUuid, int $amountReceived): object
    {
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $attemptUuid)->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        $intent->status = 'succeeded';
        $intent->amount_received = $amountReceived;

        return $intent;
    }

    private function bookingUrl(EmptyLegBooking $booking): string
    {
        return '/api/v1/client/empty-leg-bookings/'.$booking->id;
    }

    private function persistVerifiedContractSignature(EmptyLegBooking $booking, int $clientId): EmptyLegContract
    {
        Storage::fake('charter_private');
        $contract = EmptyLegContract::query()->create([
            'empty_leg_booking_id' => $booking->id,
            'contract_uuid' => (string) Str::uuid(),
            'status' => 'signed',
            'template_version' => 'fixture-v1',
            'current_document_version' => 1,
            'signed_at' => now('UTC'),
        ]);
        $snapshot = ['fixture' => true];
        $signedPdf = "%PDF-1.7\nSynthetic signed contract\n%%EOF";
        $signedPath = 'contracts/empty-legs/'.$contract->contract_uuid.'/v1/signed.pdf';
        Storage::disk('charter_private')->put($signedPath, $signedPdf);
        EmptyLegContractDocument::query()->create([
            'contract_id' => $contract->id,
            'version' => 1,
            'template_version' => 'fixture-v1',
            'snapshot' => $snapshot,
            'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'signature_status' => 'signed',
            'docusign_envelope_id' => 'test-envelope-'.$contract->id,
            'signer_user_id' => $clientId,
            'signed_at' => now('UTC'),
            'signed_pdf_private_path' => $signedPath,
            'signed_pdf_sha256' => hash('sha256', $signedPdf),
        ]);

        return $contract;
    }
}
