<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as BookingStatus;
use App\Enumeraciones\EmptyLegFinancialStatus as FinancialStatus;
use App\Enumeraciones\EmptyLegPaymentAttemptStatus as AttemptStatus;
use App\Enumeraciones\EmptyLegPaymentPurpose as Purpose;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegFinancialException;
use App\Modelos\EmptyLegPaymentAttempt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Throwable;

class EmptyLegPaymentService
{
    public function __construct(
        private readonly EmptyLegPaymentGateway $gateway,
        private readonly EmptyLegPaymentWebhookService $webhooks,
        private readonly EmptyLegAircraftProtection $protection,
        private readonly EmptyLegService $legs,
        private readonly EmptyLegContractSignatureVerifier $contractSignatureVerifier,
        private readonly EmptyLegTermsService $terms,
    ) {}

    public function availability(int $clientId, int $bookingId): array
    {
        $booking = $this->ownedBooking($clientId, $bookingId);
        $now = now('UTC')->toImmutable();
        $mode = $this->modeForBooking($booking);
        $reasons = $this->readinessReasons($mode);
        $passengers = $booking->passengers;
        $completePassengers = $passengers->filter(fn ($passenger) => trim((string) $passenger->full_name) !== '')->count();
        $passengersComplete = $completePassengers === (int) $booking->quantity;
        // Synthetic TEST bookings have no legal or commercial standing and may
        // never record customer acceptance as real evidence.
        $termsRequired = ! (bool) $booking->is_test;
        $activeTerms = $termsRequired ? $this->terms->active() : null;
        $termsAccepted = ! $termsRequired || ($activeTerms !== null && $this->terms->acceptanceFor($booking) !== null);
        $actions = [];
        $active = null;

        if ($reasons === []) {
            if ($booking->status === BookingStatus::Held && $booking->expires_at->isAfter($now)) {
                if ($termsRequired && ! $activeTerms) {
                    $reasons[] = 'approved_terms_unavailable';
                } elseif (! $passengersComplete) {
                    $reasons[] = 'passengers_incomplete';
                } elseif ($booking->publication->status->value !== 'published' || ! $this->legs->isVisible($booking->publication->emptyLeg)) {
                    $reasons[] = 'publication_unavailable';
                } else {
                    $deposit = (int) $booking->deposit_minor;
                    if ($deposit > 0 && $this->amountAllowed($deposit, $booking->currency)) {
                        $actions['deposit'] = $deposit;
                    } elseif ($deposit > 0) {
                        $reasons[] = 'amount_below_or_above_stripe_limit';
                    }
                    if (! $termsAccepted && $actions !== []) {
                        $reasons[] = 'terms_acceptance_required';
                    }
                    if ($booking->financial_status !== FinancialStatus::ReviewRequired && (int) $booking->paid_minor === 0
                        && $this->amountAllowed((int) $booking->total_minor, $booking->currency)) {
                        $actions['full'] = (int) $booking->total_minor;
                    } elseif ((int) $booking->paid_minor === 0) {
                        $reasons[] = 'amount_below_or_above_stripe_limit';
                    }
                    if ($deposit === 0) {
                        $actions = array_intersect_key($actions, ['full' => true]);
                        if (isset($actions['full'])) {
                            $reasons[] = 'zero_deposit_requires_full_payment';
                        }
                    }
                }
            } elseif ($booking->status === BookingStatus::Confirmed && in_array($booking->financial_status, [FinancialStatus::PartiallyPaid, FinancialStatus::Processing], true)) {
                $deadline = $booking->balance_due_at;
                if ($deadline && $deadline->isAfter($now) && $booking->publication->emptyLeg->departure_at->isAfter($now)) {
                    if (! $this->contractSignatureVerifier->isVerified($booking)) {
                        $reasons[] = 'contract_signature_required';
                    } else {
                        $outstanding = max(0, (int) $booking->total_minor - (int) $booking->paid_minor);
                        if ($outstanding > 0 && $this->amountAllowed($outstanding, $booking->currency)) {
                            $actions['balance'] = $outstanding;
                        }
                    }
                } else {
                    $reasons[] = 'balance_deadline_passed';
                }
            } else {
                $reasons[] = $booking->status === BookingStatus::Held ? 'hold_expired' : 'booking_state_not_payable';
            }

            if ($booking->financial_status === FinancialStatus::ReviewRequired || $booking->financial_status === FinancialStatus::RefundPending
                || $booking->financial_status === FinancialStatus::PartiallyRefunded || $booking->financial_status === FinancialStatus::Refunded) {
                $actions = [];
                $reasons[] = 'financial_review_required';
            }

            $active = $booking->paymentAttempts()->whereIn('status', array_map(
                static fn (AttemptStatus $status) => $status->value,
                [AttemptStatus::Creating, AttemptStatus::Pending, AttemptStatus::RequiresAction, AttemptStatus::Processing],
            ))->latest('id')->first();
            if ($active) {
                $actions = [];
                $reasons[] = 'payment_attempt_in_progress';
            }
        }

        return [
            'booking_id' => (int) $booking->id,
            // Keep the financial summary available even when the operational switch is off.
            'payments_enabled' => (bool) config('empty_legs.payments_enabled'),
            'bookings_enabled' => (bool) config('empty_legs.bookings_enabled'),
            'payment_mode' => $mode,
            'payments_available' => $actions !== [],
            // Keep Stripe's public configuration available for an existing attempt
            // even when a booking-level reason (such as payment_attempt_in_progress)
            // blocks creation of another PaymentIntent.
            'stripe_publishable_key' => $this->clientPublishableKey($mode, $reasons, $active !== null),
            'booking_status' => $booking->status->value,
            'financial_status' => $booking->financial_status->value,
            'currency' => $booking->currency,
            'total_minor' => (int) $booking->total_minor,
            'deposit_minor' => (int) $booking->deposit_minor,
            'paid_minor' => (int) $booking->paid_minor,
            'refunded_minor' => (int) $booking->refunded_minor,
            'outstanding_minor' => max(0, (int) $booking->total_minor - (int) $booking->paid_minor),
            'next_payment_minor' => $actions === [] ? null : reset($actions),
            'passengers_required' => (int) $booking->quantity,
            'passengers_complete' => $passengersComplete,
            'expires_at' => $booking->expires_at->toISOString(),
            'balance_due_at' => $booking->balance_due_at?->toISOString(),
            'server_time' => $now->toISOString(),
            'actions' => array_map(static fn (int $amount) => ['allowed' => true, 'amount_minor' => $amount], $actions),
            'unavailable_reasons' => array_values(array_unique($reasons)),
            'active_attempt' => $active ? $this->publicAttempt($active) : null,
            'terms' => [
                'required_before_deposit' => $termsRequired,
                'available' => $activeTerms !== null,
                'accepted' => $termsAccepted,
                'version' => $activeTerms?->version,
            ],
        ];
    }

    private function clientPublishableKey(string $mode, array $reasons, bool $hasActiveAttempt): ?string
    {
        if ($reasons !== [] && ! $hasActiveAttempt) {
            return null;
        }
        $secret = (string) config($mode === 'test' ? 'services.stripe.test_secret' : 'services.stripe.secret');
        $publishable = (string) config($mode === 'test' ? 'services.stripe.test_publishable' : 'services.stripe.publishable');
        $webhook = (string) config($mode === 'test' ? 'services.stripe.test_webhook_secret' : 'services.stripe.webhook_secret');
        if (! $this->secretKeyMatchesMode($secret, $mode)
            || ! preg_match('/^pk_'.$mode.'_[A-Za-z0-9]+$/', $publishable)
            || ! filled($webhook)) {
            return null;
        }

        return $publishable;
    }

    public function createIntent(int $clientId, int $bookingId, Purpose $purpose, string $idempotencyKey): array
    {
        $idempotencyKey = trim($idempotencyKey);
        if (strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 255) {
            $this->fail(422, 'INVALID_IDEMPOTENCY_KEY', 'Idempotency-Key debe tener entre 8 y 255 caracteres.');
        }

        $owned = $this->ownedBooking($clientId, $bookingId);
        $mode = $this->modeForBooking($owned);
        $keyHash = hash('sha256', $idempotencyKey);
        $fingerprint = hash('sha256', json_encode([$bookingId, $purpose->value], JSON_THROW_ON_ERROR));

        try {
            $attempt = DB::transaction(function () use ($clientId, $bookingId, $purpose, $keyHash, $fingerprint, $owned, $mode) {
                [$leg, $booking] = $this->lockBookingContext($owned);
                app(EmptyLegTestAuthorization::class)->assertBookingScope($booking, $clientId, $mode === 'test');

                $existing = EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)
                    ->where('idempotency_key_hash', $keyHash)->lockForUpdate()->first();
                if ($existing) {
                    if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                        $this->fail(409, 'IDEMPOTENCY_KEY_REUSED', 'La clave de idempotencia ya fue usada para otro propósito.');
                    }

                    $this->assertAttemptScope($booking, $existing, $clientId);
                    if ($existing->status === AttemptStatus::Succeeded) {
                        return $existing;
                    }
                    $this->assertAttemptMayContinue($booking, $existing, $clientId, $leg);

                    return $existing;
                }

                $this->assertReady($mode);
                $activeAttempt = $booking->paymentAttempts()->whereIn('status', [
                    AttemptStatus::Creating->value, AttemptStatus::Pending->value,
                    AttemptStatus::RequiresAction->value, AttemptStatus::Processing->value,
                ])->lockForUpdate()->first();
                if ($activeAttempt) {
                    $this->fail(409, 'PAYMENT_ATTEMPT_IN_PROGRESS', 'Existe otro intento de pago que debe completarse o conciliarse.');
                }

                if (! (bool) $booking->is_test && in_array($purpose->value, ['deposit', 'full'], true)) {
                    $activeTerms = $this->terms->active();
                    if (! $activeTerms) {
                        $this->fail(409, 'PAYMENT_NOT_AVAILABLE', 'approved_terms_unavailable');
                    }
                    if (! $this->terms->acceptanceFor($booking)) {
                        $this->fail(409, 'PAYMENT_NOT_AVAILABLE', 'terms_acceptance_required');
                    }
                }

                $availability = $this->availabilityForLockedBooking($booking, $leg);
                $amount = $availability['actions'][$purpose->value]['amount_minor'] ?? null;
                if (! is_int($amount) || $amount < 1) {
                    $this->fail(409, 'PAYMENT_NOT_AVAILABLE', implode(',', $availability['unavailable_reasons'] ?: ['purpose_not_available']));
                }

            $attempt = $booking->paymentAttempts()->create([
                    'uuid' => (string) Str::uuid(),
                    'purpose' => $purpose,
                    'status' => AttemptStatus::Creating,
                    'currency' => $booking->currency,
                    'amount_requested_minor' => $amount,
                    'amount_received_minor' => 0,
                    'idempotency_key_hash' => $keyHash,
                    'request_fingerprint' => $fingerprint,
                    'stripe_idempotency_key' => 'empty-leg-payment-intent:'.$bookingId.':'.Str::uuid(),
                    'livemode' => $mode === 'live',
                    'stripe_mode' => $mode,
                    'financial_scope' => $mode,
                ]);

                $booking->financial_status = FinancialStatus::Processing;
                $booking->save();

                return $attempt;
            }, 3);
        } catch (QueryException $exception) {
            $same = EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->where('idempotency_key_hash', $keyHash)->first();
            if ($same && hash_equals((string) $same->request_fingerprint, $fingerprint)) {
                $attempt = $same;
            } elseif (EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->whereIn('status', [
                AttemptStatus::Creating->value, AttemptStatus::Pending->value, AttemptStatus::RequiresAction->value, AttemptStatus::Processing->value,
            ])->exists()) {
                $this->fail(409, 'PAYMENT_ATTEMPT_IN_PROGRESS', 'Existe otro intento de pago que debe completarse o conciliarse.');
            } else {
                throw $exception;
            }
        }

        if ($attempt->status === AttemptStatus::Succeeded) {
            return $this->attemptResponse($attempt);
        }

        return $this->ensureStripeIntent($attempt, $clientId);
    }

    public function listForClient(int $clientId, int $bookingId): Collection
    {
        $booking = $this->ownedBooking($clientId, $bookingId);

        return $booking->paymentAttempts()->with('refunds')->latest('id')->get();
    }

    public function getForClient(int $clientId, int $bookingId, string $attemptUuid): EmptyLegPaymentAttempt
    {
        return $this->ownedBooking($clientId, $bookingId)->paymentAttempts()->with('refunds')
            ->where('uuid', $attemptUuid)->firstOrFail();
    }

    public function reconcile(int $clientId, int $bookingId, string $attemptUuid): array
    {
        $attempt = $this->getForClient($clientId, $bookingId, $attemptUuid);
        $mode = $this->validatedAttemptMode($attempt);
        try {
            $intent = $attempt->stripe_payment_intent_id
                ? $this->gateway->retrievePaymentIntent($attempt->stripe_payment_intent_id, $mode)
                : $this->gateway->findPaymentIntent((string) $attempt->uuid, $mode);
        } catch (Throwable) {
            $this->fail(503, 'PAYMENT_RECONCILIATION_UNAVAILABLE', 'Stripe no está disponible para conciliar este intento.');
        }
        if (! $intent) {
            $expiredStripeKey = $attempt->created_at && $attempt->created_at->lte(now('UTC')->subHours(23));
            if ($expiredStripeKey) {
                $this->markCreationOutcomeUncertain($attempt);
                $this->fail(409, 'PAYMENT_CREATION_REQUIRES_REVIEW', 'No fue posible localizar el intento en Stripe; no se creará otro cobro automáticamente.');
            }
            $this->fail(409, 'PAYMENT_REFERENCE_NOT_READY', 'Todavía no se localiza la referencia en Stripe; reintenta la misma solicitud con la misma Idempotency-Key.');
        }

        $this->webhooks->applyIntent($intent, 'reconciliation', null, now('UTC')->timestamp, 'client_reconcile');

        return $this->attemptResponse($this->getForClient($clientId, $bookingId, $attemptUuid));
    }

    public function recoverExistingIntent(int $clientId, int $bookingId, string $attemptUuid): array
    {
        $booking = $this->ownedBooking($clientId, $bookingId);
        $attempt = $booking->paymentAttempts()->where('uuid', $attemptUuid)->firstOrFail();
        $mode = $this->assertAttemptMayContinue($booking, $attempt, $clientId, $booking->publication->emptyLeg);
        abort_unless($attempt->stripe_payment_intent_id, 404, 'payment_attempt_not_recoverable');
        abort_unless($attempt->status === AttemptStatus::RequiresAction, 409, 'payment_attempt_not_actionable');

        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, $mode);
        abort_unless(($intent->livemode ?? true) === ($mode === 'live')
            && ($intent->metadata->domain ?? null) === 'empty_leg'
            && ($intent->metadata->booking_id ?? null) === (string) $booking->id
            && ($intent->metadata->payment_attempt_id ?? null) === (string) $attempt->uuid
            && ($intent->metadata->purpose ?? null) === $attempt->purpose->value
            && ($intent->metadata->payment_mode ?? null) === $mode
            && ($intent->metadata->financial_scope ?? null) === $mode
            && (int) ($intent->amount ?? 0) === (int) $attempt->amount_requested_minor
            && strtoupper((string) ($intent->currency ?? '')) === strtoupper((string) $attempt->currency),
            409, 'stripe_payment_intent_mismatch');
        abort_unless(in_array((string) ($intent->status ?? ''), ['requires_action', 'requires_payment_method'], true)
            && filled($intent->client_secret ?? null), 409, 'payment_intent_not_recoverable');

        // Stripe I/O occurs outside the database lock. Re-check the gate just
        // before returning a client secret that can resume a payment.
        $booking->refresh()->load(['passengers', 'publication.emptyLeg.aircraft', 'publication.emptyLeg.protection']);
        $attempt->refresh();
        $this->assertAttemptMayContinue($booking, $attempt, $clientId, $booking->publication->emptyLeg);

        return $this->attemptResponse($attempt, (string) $intent->client_secret);
    }

    public function ensureStripeIntent(EmptyLegPaymentAttempt $attempt, int $clientId): array
    {
        $attempt->refresh();
        $booking = $attempt->booking()->with(['passengers', 'publication.emptyLeg.aircraft', 'publication.emptyLeg.protection'])->firstOrFail();
        $mode = $this->assertAttemptScope($booking, $attempt, $clientId);
        if ($attempt->status === AttemptStatus::Succeeded) {
            return $this->attemptResponse($attempt);
        }
        $mode = $this->assertAttemptMayContinue($booking, $attempt, $clientId, $booking->publication->emptyLeg);

        $expiredStripeKeyWithoutMatch = false;
        try {
            if ($attempt->stripe_payment_intent_id) {
                $intent = $this->gateway->retrievePaymentIntent($attempt->stripe_payment_intent_id, $mode);
            } elseif ($attempt->created_at && $attempt->created_at->lte(now('UTC')->subHours(23))) {
                $intent = $this->gateway->findPaymentIntent((string) $attempt->uuid, $mode);
                if (! $intent) {
                    $expiredStripeKeyWithoutMatch = true;
                }
            } else {
                $intent = $this->gateway->createPaymentIntent([
                    'amount' => (int) $attempt->amount_requested_minor,
                    'currency' => strtolower((string) $attempt->currency),
                    'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
                    'metadata' => [
                        'domain' => 'empty_leg',
                        'booking_id' => (string) $attempt->booking_id,
                        'payment_attempt_id' => (string) $attempt->uuid,
                        'purpose' => $attempt->purpose->value,
                        'payment_mode' => $mode,
                        'financial_scope' => $mode,
                    ],
                ], (string) $attempt->stripe_idempotency_key, $mode);
            }
        } catch (Throwable $exception) {
            $uncertain = $exception instanceof ApiConnectionException
                || ($exception instanceof ApiErrorException && ($exception->getHttpStatus() ?? 0) >= 500);
            if (! $uncertain && ! $attempt->stripe_payment_intent_id) {
                DB::transaction(function () use ($attempt, $exception) {
                    $locked = EmptyLegPaymentAttempt::query()->lockForUpdate()->find($attempt->id);
                    if ($locked && $locked->status === AttemptStatus::Creating) {
                        $locked->status = AttemptStatus::Failed;
                        $locked->failure_code = method_exists($exception, 'getStripeCode')
                            ? (string) ($exception->getStripeCode() ?: 'stripe_request_rejected')
                            : 'stripe_request_rejected';
                        $locked->save();
                        $booking = $locked->booking;
                        $booking->financial_status = (int) $booking->paid_minor > 0
                            ? FinancialStatus::PartiallyPaid : FinancialStatus::Unpaid;
                        $booking->save();
                    }
                });
            } elseif ($uncertain) {
                EmptyLegPaymentAttempt::query()->whereKey($attempt->id)->whereNull('stripe_payment_intent_id')
                    ->update(['failure_code' => 'creation_outcome_uncertain', 'updated_at' => now('UTC')]);
            }
            $this->fail(503, $uncertain ? 'PAYMENT_CREATION_UNCERTAIN' : 'STRIPE_PAYMENT_CREATION_FAILED',
                $uncertain ? 'No se pudo confirmar el resultado del intento. Reintenta con la misma Idempotency-Key o consulta la reconciliación.'
                    : 'Stripe no aceptó la solicitud. No se creó un cobro confirmado.');
        }

        if ($expiredStripeKeyWithoutMatch) {
            $this->markCreationOutcomeUncertain($attempt);
            $this->fail(409, 'PAYMENT_CREATION_REQUIRES_REVIEW', 'No fue posible localizar el intento en Stripe; no se creará otro cobro automáticamente.');
        }

        $this->webhooks->applyIntent($intent, 'payment_intent.'.(string) ($intent->status ?? 'pending'), null,
            (int) ($intent->created ?? now('UTC')->timestamp), 'create_response', null, $mode === 'live');

        $fresh = EmptyLegPaymentAttempt::query()->with('refunds')->findOrFail($attempt->id);
        if (in_array($fresh->status, [AttemptStatus::Creating, AttemptStatus::Pending, AttemptStatus::RequiresAction], true)) {
            $freshBooking = $fresh->booking()->with(['passengers', 'publication.emptyLeg.aircraft', 'publication.emptyLeg.protection'])->firstOrFail();
            // Do not disclose a secret if the mode was disabled while Stripe I/O
            // was in flight. A previously created remote intent remains for audit.
            $this->assertAttemptMayContinue($freshBooking, $fresh, $clientId, $freshBooking->publication->emptyLeg);
        }
        if (in_array($fresh->status, [AttemptStatus::Creating, AttemptStatus::Pending, AttemptStatus::RequiresAction], true)
            && empty($intent->client_secret)) {
            $this->fail(503, 'STRIPE_CLIENT_SECRET_UNAVAILABLE', 'Stripe no devolvió los datos necesarios para continuar el pago.');
        }

        $clientSecret = in_array($fresh->status, [AttemptStatus::Creating, AttemptStatus::Pending, AttemptStatus::RequiresAction], true)
            ? (string) ($intent->client_secret ?? '') : '';

        return $this->attemptResponse($fresh, $clientSecret);
    }

    private function markCreationOutcomeUncertain(EmptyLegPaymentAttempt $attempt): void
    {
        DB::transaction(function () use ($attempt) {
            $locked = EmptyLegPaymentAttempt::query()->lockForUpdate()->find($attempt->id);
            if (! $locked || $locked->stripe_payment_intent_id) {
                return;
            }
            $booking = EmptyLegBooking::query()->lockForUpdate()->findOrFail($locked->booking_id);
            $locked->failure_code = 'creation_outcome_uncertain';
            $locked->save();
            $booking->financial_status = FinancialStatus::ReviewRequired;
            $booking->save();
            EmptyLegFinancialException::query()->updateOrCreate(
                ['payment_attempt_id' => $locked->id, 'exception_type' => 'payment_creation_uncertain'],
                [
                    'booking_id' => $booking->id,
                    'status' => 'open',
                    'code' => 'stripe_intent_not_located_after_idempotency_window',
                    'details' => ['automatic_retry_blocked' => true],
                ],
            );
        }, 3);
    }

    public function ownedBooking(int $clientId, int $bookingId): EmptyLegBooking
    {
        $booking = EmptyLegBooking::query()->where('client_id', $clientId)->with([
            'passengers', 'publication.emptyLeg.aircraft', 'publication.emptyLeg.protection', 'paymentAttempts',
        ])->findOrFail($bookingId);
        app(EmptyLegTestAuthorization::class)->assertBookingScope($booking, $clientId, (bool) $booking->is_test);

        return $booking;
    }

    public function readinessReasons(string $mode = 'live'): array
    {
        if (! in_array($mode, ['test', 'live'], true)) return ['invalid_payment_mode'];
        $reasons = [];
        if (config('financial_environment.environment') === 'demo' && $mode !== 'test') {
            $reasons[] = 'demo_live_payment_forbidden';
        }
        if (config('financial_environment.environment') === 'demo' && $mode === 'test'
            && ! app(\App\Servicios\Pagos\FinancialEnvironmentIdentityResolver::class)->demoIdentity()['verified']) {
            $reasons[] = 'demo_database_identity_unverified';
        }
        if (! config('empty_legs.payments_enabled')) {
            $reasons[] = 'payments_disabled';
        }
        if ($mode === 'live' && ! config('empty_legs.live_payments_enabled')) $reasons[] = 'live_payments_not_enabled';
        if ($mode === 'test' && ! config('empty_legs.test_payments_enabled')) $reasons[] = 'test_payments_disabled';
        if (! config('empty_legs.bookings_enabled')) {
            $reasons[] = 'bookings_disabled';
        }
        if (DB::getDriverName() !== 'pgsql') {
            $reasons[] = 'postgresql_required';
        }
        if (! Schema::hasTable('empty_leg_payment_attempts') || ! Schema::hasTable('empty_leg_refunds')
            || ! Schema::hasColumns('empty_leg_bookings', ['paid_minor', 'refunded_minor', 'financial_status', 'balance_due_at'])) {
            $reasons[] = 'payment_migrations_missing';
        }
        $localSimulator = app()->environment('testing')
            && LocalFileEmptyLegPaymentGateway::enabledForCurrentTarget()
            && $this->gateway instanceof LocalFileEmptyLegPaymentGateway;
        if (! $localSimulator) {
            $secret = (string) config($mode === 'test' ? 'services.stripe.test_secret' : 'services.stripe.secret');
            $publishable = (string) config($mode === 'test' ? 'services.stripe.test_publishable' : 'services.stripe.publishable');
            $webhook = (string) config($mode === 'test' ? 'services.stripe.test_webhook_secret' : 'services.stripe.webhook_secret');
            $webhookMode = strtolower(trim((string) config($mode === 'test'
                ? 'services.stripe.test_webhook_secret_mode' : 'services.stripe.webhook_secret_mode')));
            if (! $this->secretKeyMatchesMode($secret, $mode)) {
                $reasons[] = 'stripe_'.$mode.'_secret_required';
            }
            if (! preg_match('/^pk_'.$mode.'_[A-Za-z0-9]+$/', $publishable)) {
                $reasons[] = 'stripe_'.$mode.'_publishable_key_required';
            }
            if (! filled($webhook)) {
                $reasons[] = 'stripe_webhook_secret_required';
            }
            if ($webhookMode !== $mode) {
                $reasons[] = 'stripe_webhook_mode_mismatch';
            }
        }

        $days = config('empty_legs.balance_due_days');
        if (! is_numeric($days) || (int) $days < 1 || (int) $days > 3650) {
            $reasons[] = 'balance_policy_not_configured';
        }

        if (DB::getDriverName() === 'pgsql' && DB::selectOne("select current_setting('transaction_isolation') as isolation")->isolation !== 'read committed') {
            $reasons[] = 'read_committed_required';
        }
        if (config('empty_legs.bookings_enabled') && DB::getDriverName() === 'pgsql' && ! $this->protection->ready()) {
            $reasons[] = 'aircraft_protection_unavailable';
        }

        return array_values(array_unique($reasons));
    }

    private function modeForBooking(EmptyLegBooking $booking): string
    {
        return (bool) $booking->is_test ? 'test' : 'live';
    }

    private function secretKeyMatchesMode(string $key, string $mode): bool
    {
        return preg_match('/^(?:sk|rk)_'.preg_quote($mode, '/').'_[A-Za-z0-9]+$/', $key) === 1;
    }

    private function assertAttemptScope(EmptyLegBooking $booking, EmptyLegPaymentAttempt $attempt, int $clientId): string
    {
        $mode = $this->modeForBooking($booking);
        app(EmptyLegTestAuthorization::class)->assertBookingScope($booking, $clientId, $mode === 'test');
        abort_unless((int) $attempt->booking_id === (int) $booking->id, 409, 'payment_attempt_booking_mismatch');
        abort_unless((string) $attempt->stripe_mode === $mode
            && (string) $attempt->financial_scope === $mode
            && (bool) $attempt->livemode === ($mode === 'live'), 409, 'payment_attempt_scope_mismatch');

        return $mode;
    }

    /** Gate server paths that can create, resume, or disclose a payable intent. */
    private function assertAttemptMayContinue(
        EmptyLegBooking $booking,
        EmptyLegPaymentAttempt $attempt,
        int $clientId,
        EmptyLeg $leg,
    ): string {
        $mode = $this->assertAttemptScope($booking, $attempt, $clientId);
        $this->assertReady($mode);

        abort_unless(in_array($attempt->status, [AttemptStatus::Creating, AttemptStatus::Pending, AttemptStatus::RequiresAction], true),
            409, 'payment_attempt_not_actionable');

        $availability = $this->availabilityForLockedBooking($booking, $leg);
        $action = $availability['actions'][$attempt->purpose->value] ?? null;
        abort_unless(is_array($action)
            && (int) ($action['amount_minor'] ?? 0) === (int) $attempt->amount_requested_minor
            && strtoupper((string) $attempt->currency) === strtoupper((string) $booking->currency),
            409, 'payment_obligation_changed');

        return $mode;
    }

    /** Historical attempts are intentionally not assigned a mode by inference. */
    private function validatedAttemptMode(EmptyLegPaymentAttempt $attempt): string
    {
        $mode = (string) $attempt->stripe_mode;
        abort_unless(in_array($mode, ['test', 'live'], true) && (string) $attempt->financial_scope === $mode,
            409, 'payment_attempt_scope_unverified');
        $bookingIsTest = (bool) $attempt->booking()->value('is_test');
        abort_unless(($bookingIsTest ? 'test' : 'live') === $mode
            && (bool) $attempt->livemode === ($mode === 'live'), 409, 'payment_attempt_scope_mismatch');

        return $mode;
    }

    private function assertReady(string $mode): void
    {
        $reasons = $this->readinessReasons($mode);
        if ($reasons !== []) {
            $this->fail(503, 'EMPTY_LEG_PAYMENTS_UNAVAILABLE', 'Los pagos de Empty Legs no están disponibles.', ['reasons' => $reasons]);
        }
    }

    private function lockBookingContext(EmptyLegBooking $owned): array
    {
        $legId = (int) $owned->publication->empty_leg_id;
        $leg = EmptyLeg::query()->lockForUpdate()->findOrFail($legId);
        $this->protection->lockAircraft($leg);
        $booking = EmptyLegBooking::query()->where('client_id', $owned->client_id)->lockForUpdate()->findOrFail($owned->id);
        $booking->load(['passengers', 'publication.emptyLeg.aircraft', 'publication.emptyLeg.protection']);

        return [$leg, $booking];
    }

    private function availabilityForLockedBooking(EmptyLegBooking $booking, EmptyLeg $leg): array
    {
        $mode = $this->modeForBooking($booking);
        $reasons = $this->readinessReasons($mode);
        $now = now('UTC')->toImmutable();
        if ($reasons !== []) {
            return ['actions' => [], 'unavailable_reasons' => $reasons];
        }

        if (in_array($booking->financial_status, [FinancialStatus::ReviewRequired, FinancialStatus::RefundPending,
            FinancialStatus::PartiallyRefunded, FinancialStatus::Refunded], true)) {
            return ['actions' => [], 'unavailable_reasons' => ['financial_review_required']];
        }

        $completePassengers = $booking->passengers->filter(fn ($passenger) => trim((string) $passenger->full_name) !== '')->count();
        $actions = [];
        if ($booking->status === BookingStatus::Held && $booking->expires_at->isAfter($now)) {
            if ($completePassengers !== (int) $booking->quantity) {
                $reasons[] = 'passengers_incomplete';
            } elseif ($booking->publication->status->value !== 'published' || ! $this->legs->isVisible($leg)) {
                $reasons[] = 'publication_unavailable';
            } else {
                if ((int) $booking->deposit_minor > 0 && $this->amountAllowed((int) $booking->deposit_minor, $booking->currency)) {
                    $actions['deposit'] = ['amount_minor' => (int) $booking->deposit_minor];
                } elseif ((int) $booking->deposit_minor > 0) {
                    $reasons[] = 'amount_below_or_above_stripe_limit';
                }
                if ((int) $booking->paid_minor === 0 && $this->amountAllowed((int) $booking->total_minor, $booking->currency)) {
                    $actions['full'] = ['amount_minor' => (int) $booking->total_minor];
                } elseif ((int) $booking->paid_minor === 0) {
                    $reasons[] = 'amount_below_or_above_stripe_limit';
                }
                if ((int) $booking->deposit_minor === 0) {
                    $actions = array_intersect_key($actions, ['full' => true]);
                    $reasons[] = 'zero_deposit_requires_full_payment';
                }
            }
        } elseif ($booking->status === BookingStatus::Confirmed
            && in_array($booking->financial_status, [FinancialStatus::PartiallyPaid, FinancialStatus::Processing], true)
            && $booking->balance_due_at?->isAfter($now) && $leg->departure_at->isAfter($now)) {
            if (! $this->contractSignatureVerifier->isVerified($booking)) {
                $reasons[] = 'contract_signature_required';
            } else {
                $amount = max(0, (int) $booking->total_minor - (int) $booking->paid_minor);
                if ($amount > 0 && $this->amountAllowed($amount, $booking->currency)) {
                    $actions['balance'] = ['amount_minor' => $amount];
                } elseif ($amount > 0) {
                    $reasons[] = 'amount_below_or_above_stripe_limit';
                }
            }
        } else {
            $reasons[] = $booking->status === BookingStatus::Held ? 'hold_expired' : 'booking_state_not_payable';
        }

        return ['actions' => $actions, 'unavailable_reasons' => array_values(array_unique($reasons))];
    }

    private function amountAllowed(int $amount, string $currency): bool
    {
        $minimum = (int) config('empty_legs.stripe_minimum_minor.'.$currency, PHP_INT_MAX);

        return $amount >= $minimum && $amount <= (int) config('empty_legs.stripe_maximum_minor', 99_999_999);
    }

    private function publicAttempt(EmptyLegPaymentAttempt $attempt): array
    {
        return [
            'id' => $attempt->uuid,
            'purpose' => $attempt->purpose->value,
            'payment_mode' => $attempt->stripe_mode,
            'status' => $attempt->status->value,
            'stripe_status' => $attempt->stripe_status,
            'currency' => $attempt->currency,
            'amount_requested_minor' => (int) $attempt->amount_requested_minor,
            'amount_received_minor' => (int) $attempt->amount_received_minor,
            'amount_received_currency' => $attempt->amount_received_currency,
            'failure_code' => $attempt->failure_code,
            'paid_at' => $attempt->paid_at?->toISOString(),
            'created_at' => $attempt->created_at?->toISOString(),
            'refunds' => $attempt->relationLoaded('refunds') ? $attempt->refunds->map(fn ($refund) => [
                'id' => $refund->uuid, 'status' => $refund->status->value, 'amount_minor' => (int) $refund->amount_minor,
                'currency' => $refund->currency, 'reason' => $refund->reason, 'refunded_at' => $refund->refunded_at?->toISOString(),
            ])->values()->all() : [],
        ];
    }

    public function attemptResponse(EmptyLegPaymentAttempt $attempt, string $clientSecret = ''): array
    {
        return [
            'payment' => $this->publicAttempt($attempt),
            'client_secret' => $clientSecret !== '' ? $clientSecret : null,
            'server_time' => now('UTC')->toISOString(),
        ];
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'code' => $code, 'message' => $message, ...$extra,
        ], $status));
    }
}
