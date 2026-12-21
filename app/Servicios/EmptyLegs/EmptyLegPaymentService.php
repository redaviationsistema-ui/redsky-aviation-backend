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
    ) {}

    public function availability(int $clientId, int $bookingId): array
    {
        $booking = $this->ownedBooking($clientId, $bookingId);
        $now = now('UTC')->toImmutable();
        $reasons = $this->readinessReasons();
        $passengers = $booking->passengers;
        $completePassengers = $passengers->filter(fn ($passenger) => trim((string) $passenger->full_name) !== '')->count();
        $passengersComplete = $completePassengers === (int) $booking->quantity;
        $actions = [];
        $active = null;

        if ($reasons === []) {
            if ($booking->status === BookingStatus::Held && $booking->expires_at->isAfter($now)) {
                if (! $passengersComplete) {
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
                    $outstanding = max(0, (int) $booking->total_minor - (int) $booking->paid_minor);
                    if ($outstanding > 0 && $this->amountAllowed($outstanding, $booking->currency)) {
                        $actions['balance'] = $outstanding;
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
            'payments_available' => $actions !== [],
            // Keep Stripe's public configuration available for an existing attempt
            // even when a booking-level reason (such as payment_attempt_in_progress)
            // blocks creation of another PaymentIntent.
            'stripe_publishable_key' => $this->clientPublishableKey($reasons, $active !== null),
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
        ];
    }

    private function clientPublishableKey(array $reasons, bool $hasActiveAttempt): ?string
    {
        if ($reasons !== [] && ! $hasActiveAttempt) {
            return null;
        }
        $secret = (string) config('services.stripe.secret');
        $publishable = (string) config('services.stripe.publishable');
        $mode = app()->environment('production') ? 'live' : 'test';
        if (! preg_match('/^(sk|rk)_'.$mode.'_[A-Za-z0-9]+$/', $secret)
            || ! preg_match('/^pk_'.$mode.'_[A-Za-z0-9]+$/', $publishable)
            || ! filled(config('services.stripe.webhook_secret'))) {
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
        $keyHash = hash('sha256', $idempotencyKey);
        $fingerprint = hash('sha256', json_encode([$bookingId, $purpose->value], JSON_THROW_ON_ERROR));

        try {
            $attempt = DB::transaction(function () use ($bookingId, $purpose, $keyHash, $fingerprint, $owned) {
                [$leg, $booking] = $this->lockBookingContext($owned);

                $existing = EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)
                    ->where('idempotency_key_hash', $keyHash)->lockForUpdate()->first();
                if ($existing) {
                    if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                        $this->fail(409, 'IDEMPOTENCY_KEY_REUSED', 'La clave de idempotencia ya fue usada para otro propósito.');
                    }

                    return $existing;
                }

                $this->assertReady();
                $activeAttempt = $booking->paymentAttempts()->whereIn('status', [
                    AttemptStatus::Creating->value, AttemptStatus::Pending->value,
                    AttemptStatus::RequiresAction->value, AttemptStatus::Processing->value,
                ])->lockForUpdate()->first();
                if ($activeAttempt) {
                    $this->fail(409, 'PAYMENT_ATTEMPT_IN_PROGRESS', 'Existe otro intento de pago que debe completarse o conciliarse.');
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
                    'livemode' => false,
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

        return $this->ensureStripeIntent($attempt);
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
        try {
            $intent = $attempt->stripe_payment_intent_id
                ? $this->gateway->retrievePaymentIntent($attempt->stripe_payment_intent_id)
                : $this->gateway->findPaymentIntent((string) $attempt->uuid);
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
        abort_unless($attempt->stripe_payment_intent_id && ! $attempt->livemode, 404, 'payment_attempt_not_recoverable');
        abort_unless(config('empty_legs.bookings_enabled') && config('empty_legs.payments_enabled')
            && ! app()->environment('production'), 409, 'payment_recovery_disabled');
        abort_unless($attempt->status->value === 'requires_action', 409, 'payment_attempt_not_actionable');
        abort_unless(($booking->status->value === 'held' && $booking->expires_at?->isFuture())
            || ($attempt->purpose->value === 'balance' && $booking->status->value === 'confirmed'
                && $booking->balance_due_at?->isFuture()), 409, 'booking_payment_window_expired');

        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        abort_unless(($intent->livemode ?? true) === false
            && ($intent->metadata->domain ?? null) === 'empty_leg'
            && ($intent->metadata->booking_id ?? null) === (string) $booking->id
            && ($intent->metadata->payment_attempt_id ?? null) === (string) $attempt->uuid
            && (int) ($intent->amount ?? 0) === (int) $attempt->amount_requested_minor
            && strtoupper((string) ($intent->currency ?? '')) === strtoupper((string) $attempt->currency),
            409, 'stripe_payment_intent_mismatch');
        abort_unless(in_array((string) ($intent->status ?? ''), ['requires_action', 'requires_payment_method'], true)
            && filled($intent->client_secret ?? null), 409, 'payment_intent_not_recoverable');

        return $this->attemptResponse($attempt, (string) $intent->client_secret);
    }

    public function ensureStripeIntent(EmptyLegPaymentAttempt $attempt): array
    {
        $attempt->refresh();
        if ($attempt->status === AttemptStatus::Succeeded) {
            return $this->attemptResponse($attempt);
        }

        $expiredStripeKeyWithoutMatch = false;
        try {
            if ($attempt->stripe_payment_intent_id) {
                $intent = $this->gateway->retrievePaymentIntent($attempt->stripe_payment_intent_id);
            } elseif ($attempt->created_at && $attempt->created_at->lte(now('UTC')->subHours(23))) {
                $intent = $this->gateway->findPaymentIntent((string) $attempt->uuid);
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
                    ],
                ], (string) $attempt->stripe_idempotency_key);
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
            (int) ($intent->created ?? now('UTC')->timestamp), 'create_response');

        $fresh = EmptyLegPaymentAttempt::query()->with('refunds')->findOrFail($attempt->id);
        if (in_array($fresh->status, [AttemptStatus::Creating, AttemptStatus::Pending, AttemptStatus::RequiresAction, AttemptStatus::Processing], true)
            && empty($intent->client_secret)) {
            $this->fail(503, 'STRIPE_CLIENT_SECRET_UNAVAILABLE', 'Stripe no devolvió los datos necesarios para continuar el pago.');
        }

        return $this->attemptResponse($fresh, (string) ($intent->client_secret ?? ''));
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
        return EmptyLegBooking::query()->where('client_id', $clientId)->with([
            'passengers', 'publication.emptyLeg.aircraft', 'publication.emptyLeg.protection', 'paymentAttempts',
        ])->findOrFail($bookingId);
    }

    public function readinessReasons(): array
    {
        $reasons = [];
        if (! config('empty_legs.payments_enabled')) {
            $reasons[] = 'payments_disabled';
        }
        if (app()->environment('production') && ! config('empty_legs.live_payments_enabled')) {
            $reasons[] = 'live_payments_not_enabled';
        }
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
            $mode = app()->environment('production') ? 'live' : 'test';
            if (! preg_match('/^(sk|rk)_'.$mode.'_[A-Za-z0-9]+$/', (string) config('services.stripe.secret'))) {
                $reasons[] = 'stripe_'.$mode.'_secret_required';
            }
            if (! preg_match('/^pk_'.$mode.'_[A-Za-z0-9]+$/', (string) config('services.stripe.publishable'))) {
                $reasons[] = 'stripe_'.$mode.'_publishable_key_required';
            }
            if (! filled(config('services.stripe.webhook_secret'))) {
                $reasons[] = 'stripe_webhook_secret_required';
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

    private function assertReady(): void
    {
        $reasons = $this->readinessReasons();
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
        $reasons = $this->readinessReasons();
        $now = now('UTC')->toImmutable();
        if ($reasons !== []) {
            return ['actions' => [], 'unavailable_reasons' => $reasons];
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
                if ((int) $booking->deposit_percent === 0) {
                    $actions = array_intersect_key($actions, ['full' => true]);
                    $reasons[] = 'zero_deposit_requires_full_payment';
                }
            }
        } elseif ($booking->status === BookingStatus::Confirmed && $booking->financial_status === FinancialStatus::PartiallyPaid
            && $booking->balance_due_at?->isAfter($now) && $leg->departure_at->isAfter($now)) {
            $amount = max(0, (int) $booking->total_minor - (int) $booking->paid_minor);
            if ($amount > 0 && $this->amountAllowed($amount, $booking->currency)) {
                $actions['balance'] = ['amount_minor' => $amount];
            } elseif ($amount > 0) {
                $reasons[] = 'amount_below_or_above_stripe_limit';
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
