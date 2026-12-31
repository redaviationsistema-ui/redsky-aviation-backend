<?php

namespace App\Servicios\Pagos;

use App\Modelos\Reserva;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReservationPaymentAuthorizationService
{
    public function __construct(
        private readonly AircraftAvailabilityService $availabilityService,
        private readonly CommercialSnapshotService $commercialSnapshotService,
    ) {}

    public function evaluate(Reserva $reservation, bool $recoverHold = false, bool $skipInventoryForStripeTest = false): array
    {
        $reservation->loadMissing(['flightRequest', 'aircraft', 'contract', 'payments']);
        $blockingReasons = [];

        if (! in_array((string) $reservation->status, ['pending_payment', 'paid', 'confirmed'], true)) {
            $blockingReasons[] = 'RESERVATION_STATUS_NOT_PAYABLE';
        }

        if (! $reservation->flightRequest) {
            $blockingReasons[] = 'REQUEST_NOT_FOUND';
        } elseif (in_array((string) $reservation->flightRequest->status, ['cancelled', 'canceled', 'expired'], true)) {
            $blockingReasons[] = 'REQUEST_NOT_ACTIVE';
        }
        if ($this->flightDepartureHasPassed($reservation)) {
            $blockingReasons[] = 'FLIGHT_DEPARTURE_PASSED';
        }

        $contractCompleted = $reservation->contract
            && strtolower((string) $reservation->contract->docusign_status) === 'completed'
            && $reservation->contract->completed_at !== null
            && (filled($reservation->contract->docusign_envelope_id)
                || (! $reservation->is_test && filled($reservation->contract->signed_pdf_path)
                    && $reservation->contract->signed_at !== null
                    && $reservation->contract->signed_by_user_id !== null));
        if (! $contractCompleted) {
            $blockingReasons[] = 'CONTRACT_NOT_COMPLETED';
        } elseif ($reservation->is_test && ! $reservation->contract->is_test) {
            $blockingReasons[] = 'CHARTER_TEST_CONTRACT_NOT_SYNTHETIC';
        } else {
            try {
                $this->commercialSnapshotService->assertContractMatchesReservation($reservation, $reservation->contract);
            } catch (\Throwable) {
                $blockingReasons[] = 'CONTRACT_COMMERCIAL_SNAPSHOT_MISMATCH';
                $blockingReasons[] = 'FINANCIAL_REVIEW_REQUIRED';
            }
        }

        if ($reservation->exists && $reservation->getKey()
            && DB::table('charter_payment_exceptions')->where('reservation_id', $reservation->id)->where('status', 'open')->exists()) {
            $blockingReasons[] = 'FINANCIAL_REVIEW_REQUIRED';
        }

        if (! $reservation->is_test && (! $reservation->aircraft || ! in_array(strtolower((string) $reservation->aircraft->status), ['active', 'available', 'approved'], true))) {
            $blockingReasons[] = 'AIRCRAFT_NOT_ACTIVE';
        }

        $availability = $skipInventoryForStripeTest
            ? ['can_pay' => true, 'hold_valid' => true, 'reservation_booked' => false,
                'availability' => ['available' => true, 'scope' => 'stripe_test'], 'invalid_reason' => null]
            : ($reservation->is_test
            ? ['can_pay' => true, 'hold_valid' => true, 'reservation_booked' => false,
                'availability' => ['available' => true, 'scope' => 'test'], 'invalid_reason' => null]
            : $this->availabilityService->evaluateReservationPaymentAvailability($reservation, $recoverHold));
        if (! ($availability['can_pay'] ?? false)) {
            $blockingReasons[] = ($availability['invalid_reason'] ?? '') === 'aircraft_booked_by_other_reservation'
                ? 'AIRCRAFT_NOT_AVAILABLE'
                : 'AIRCRAFT_HOLD_INVALID';
        }

        $payments = $reservation->payments;
        $currency = strtoupper((string) ($reservation->currency ?: 'USD'));
        $confirmedPayments = $payments->filter(fn ($payment) => strtolower((string) $payment->status) === 'paid');
        $uniquePayments = [];
        $seenIntents = [];
        $seenCheckouts = [];
        $financialMismatch = false;
        $snapshotCurrency = strtoupper((string) data_get($reservation->commercial_snapshot, 'currency', $currency));
        if ($snapshotCurrency !== $currency) {
            $financialMismatch = true;
        }

        foreach ($confirmedPayments as $payment) {
            $provider = strtolower(trim((string) $payment->provider));
            $intentId = trim((string) $payment->stripe_payment_intent_id);
            $checkoutId = trim((string) $payment->stripe_checkout_session_id);
            $reference = trim((string) $payment->transaction_reference);
            $intentKey = $intentId !== '' ? ($seenIntents[$intentId] ?? 'stripe-intent:'.$intentId) : '';
            $checkoutKey = $checkoutId !== '' ? ($seenCheckouts[$checkoutId] ?? 'stripe-checkout:'.$checkoutId) : '';
            if ($intentKey !== '' && $checkoutKey !== '' && isset($seenIntents[$intentId], $seenCheckouts[$checkoutId])
                && $intentKey !== $checkoutKey) {
                $financialMismatch = true;
                continue;
            }
            $transactionKey = $intentKey !== ''
                ? (isset($seenCheckouts[$checkoutId]) ? $checkoutKey : $intentKey)
                : ($checkoutKey !== ''
                    ? $checkoutKey
                    : ($provider === 'manual' && $reference !== '' ? 'manual:'.$reference : ''));

            if ($transactionKey === '') {
                $financialMismatch = true;
                continue;
            }

            if (isset($uniquePayments[$transactionKey])) {
                $existing = $uniquePayments[$transactionKey];
                if ($this->amountToMinorUnits($this->rawAmount($existing)) !== $this->amountToMinorUnits($this->rawAmount($payment))
                    || strtoupper((string) ($existing->currency ?: 'USD')) !== strtoupper((string) ($payment->currency ?: 'USD'))) {
                    $financialMismatch = true;
                }
                continue;
            }

            if ($provider !== 'stripe' && $provider !== 'manual') {
                $financialMismatch = true;
                continue;
            }
            if ($provider === 'stripe' && $intentId === '' && $checkoutId === '') {
                $financialMismatch = true;
                continue;
            }
            if (strtoupper((string) ($payment->currency ?: 'USD')) !== $currency) {
                $financialMismatch = true;
                continue;
            }

            $uniquePayments[$transactionKey] = $payment;
            if ($provider === 'stripe' && $intentId !== '') {
                $seenIntents[$intentId] = $transactionKey;
            }
            if ($provider === 'stripe' && $checkoutId !== '') {
                $seenCheckouts[$checkoutId] = $transactionKey;
            }
        }

        foreach ($payments as $payment) {
            if (in_array(strtolower((string) $payment->status), ['partially_refunded', 'refunded', 'refund_pending', 'refund_failed'], true)) {
                $financialMismatch = true;
            }
        }

        if (count($uniquePayments) > 1) {
            // Charter currently supports one full payment per reservation.
            // Multiple distinct paid identities require reconciliation, not summation.
            $financialMismatch = true;
        }

        $paidAmountMinor = 0;
        foreach ($uniquePayments as $payment) {
            $amountMinor = $this->amountToMinorUnits($this->rawAmount($payment));
            if ($amountMinor === null || $amountMinor <= 0) {
                $financialMismatch = true;
                continue;
            }
            $paidAmountMinor += $amountMinor;
        }
        $obligationAmountMinor = $this->amountToMinorUnits($reservation->commercial_snapshot['total_amount'] ?? $reservation->total_amount ?? 0);
        if ($obligationAmountMinor === null || $obligationAmountMinor <= 0) {
            $financialMismatch = true;
            $obligationAmountMinor = 0;
        }
        if ($financialMismatch || ($paidAmountMinor > 0 && $paidAmountMinor !== $obligationAmountMinor)) {
            $blockingReasons[] = 'FINANCIAL_REVIEW_REQUIRED';
        } elseif ($obligationAmountMinor > 0 && $paidAmountMinor === $obligationAmountMinor) {
            $blockingReasons[] = 'PAYMENT_ALREADY_CONFIRMED';
        }

        $paymentStatus = $uniquePayments !== [] ? 'paid' : strtolower((string) ($payments->sortByDesc('id')->first()?->status ?? 'pending'));

        $blockingReasons = array_values(array_unique($blockingReasons));
        $authorized = $blockingReasons === [];
        $canPay = $authorized;
        $aircraftAvailable = (bool) data_get($availability, 'availability.available', false);
        $holdValid = (bool) ($availability['hold_valid'] ?? false);
        $reservationBooked = (bool) ($availability['reservation_booked'] ?? false);
        $invalidReason = $availability['invalid_reason'] ?? null;

        return [
            'authorized' => $authorized,
            'can_pay' => $canPay,
            'request_status' => $reservation->flightRequest?->status,
            'reservation_status' => $reservation->status,
            'contract_status' => $reservation->contract?->docusign_status ?? $reservation->contract?->status,
            'aircraft_available' => $aircraftAvailable,
            'hold_valid' => $holdValid,
            'reservation_booked' => $reservationBooked,
            'payment_status' => $paymentStatus,
            'blocking_reasons' => $blockingReasons,
            'invalid_reason' => $invalidReason,
            'availability' => [
                ...($availability['availability'] ?? []),
                'available' => $aircraftAvailable,
            ],
            'payment_availability' => $availability,
        ];
    }

    /** Authorization for opening a fresh obligation operation; recoveries still use evaluate(). */
    public function evaluateForNewOperation(Reserva $reservation): array
    {
        $result = $this->evaluate($reservation, false);
        if (! CharterPaymentWriteSwitch::enabled()) {
            $result['blocking_reasons'][] = 'PAYMENT_WRITES_DISABLED';
        }
        if ($reservation->exists && $reservation->getKey()) {
            $activeOperation = DB::table('charter_payment_operations')->where('reservation_id', $reservation->id)
                ->whereIn('state', ['creating', 'uncertain', 'pending'])->exists();
            $manualReview = DB::table('charter_manual_payment_receipts')->where('reservation_id', $reservation->id)
                ->where('status', 'review_required')->exists();
            $unownedStripeAttempt = DB::table('payments as p')->where('p.reservation_id', $reservation->id)
                ->where('p.provider', 'stripe')->where('p.status', 'pending')
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')->from('charter_payment_operations as op')->whereColumn('op.payment_id', 'p.id');
                })->exists();
            if ($activeOperation) $result['blocking_reasons'][] = 'PAYMENT_OPERATION_ACTIVE_OR_UNCERTAIN';
            if ($manualReview) $result['blocking_reasons'][] = 'MANUAL_PAYMENT_REQUIRES_REVIEW';
            if ($unownedStripeAttempt) $result['blocking_reasons'][] = 'STRIPE_PAYMENT_REQUIRES_RECONCILIATION';
            $result['blocking_reasons'] = array_values(array_unique($result['blocking_reasons']));
            $result['authorized'] = $result['blocking_reasons'] === [];
            $result['can_pay'] = $result['authorized'];
        }
        return $result;
    }

    private function amountToMinorUnits(mixed $amount): ?int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            return null;
        }

        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        if (strlen($whole) > 12) return null;
        $fraction = str_pad($matches[2] ?? '', 2, '0');
        return ((int) $whole * 100) + (int) $fraction;
    }

    private function rawAmount($payment): mixed
    {
        return $payment->getRawOriginal('amount') ?? $payment->getAttributes()['amount'] ?? null;
    }

    private function flightDepartureHasPassed(Reserva $reservation): bool
    {
        $flightRequest = $reservation->flightRequest;
        if ($reservation->exists && ! $reservation->relationLoaded('legs')) {
            $reservation->load('legs');
        }
        if ($flightRequest?->exists && ! $flightRequest->relationLoaded('legs')) {
            $flightRequest->load('legs');
        }
        $departures = collect([$flightRequest?->departure_datetime])
            ->merge($flightRequest?->relationLoaded('legs') ? $flightRequest->legs->pluck('departure_datetime') : [])
            ->merge($reservation->relationLoaded('legs') ? $reservation->legs->pluck('departure_datetime') : [])
            ->filter(fn ($value): bool => filled($value))
            ->map(fn ($value): Carbon => Carbon::parse($value));

        if ($departures->isEmpty() && $flightRequest?->departure_date && $flightRequest?->departure_time) {
            $departures->push(Carbon::parse($flightRequest->departure_date.' '.$flightRequest->departure_time));
        }

        $firstDeparture = $departures->sort()->first();

        return $firstDeparture instanceof Carbon && $firstDeparture->lte(now());
    }
}
