<?php

namespace Tests\Unit;

use App\Modelos\ContratoReserva;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Aeronave;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Pagos\ReservationPaymentAuthorizationService;
use Illuminate\Database\Eloquent\Collection;
use Mockery;
use Tests\TestCase;

class ReservationPaymentAuthorizationServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_pending_manual_payment_does_not_count_as_money_received(): void
    {
        $result = $this->evaluate([$this->payment('manual', 'pending', '500.00', 'MXN', 'manual-ref')]);

        self::assertTrue($result['authorized']);
        self::assertSame('pending', $result['payment_status']);
    }

    public function test_paid_payment_blocks_even_when_a_newer_pending_payment_exists(): void
    {
        $result = $this->evaluate([
            $this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_1', 'cs_1'),
            $this->payment('manual', 'pending', '500.00', 'MXN', 'manual-ref'),
        ]);

        self::assertFalse($result['authorized']);
        self::assertContains('PAYMENT_ALREADY_CONFIRMED', $result['blocking_reasons']);
    }

    public function test_duplicate_payment_intent_rows_are_counted_once(): void
    {
        $result = $this->evaluate([
            $this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_1', 'cs_1'),
            $this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_1', 'cs_1'),
        ]);

        self::assertFalse($result['authorized']);
        self::assertContains('PAYMENT_ALREADY_CONFIRMED', $result['blocking_reasons']);
        self::assertNotContains('FINANCIAL_REVIEW_REQUIRED', $result['blocking_reasons']);
    }

    public function test_partial_or_multiple_distinct_paid_transactions_require_review(): void
    {
        $partial = $this->evaluate([$this->payment('stripe', 'paid', '250.00', 'MXN', 'pi_1')]);
        $multiple = $this->evaluate([
            $this->payment('stripe', 'paid', '250.00', 'MXN', 'pi_1'),
            $this->payment('stripe', 'paid', '250.00', 'MXN', 'pi_2'),
        ]);

        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $partial['blocking_reasons']);
        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $multiple['blocking_reasons']);
    }

    public function test_missing_identity_and_wrong_currency_require_review(): void
    {
        $unknown = $this->evaluate([$this->payment('stripe', 'paid', '500.00', 'MXN')]);
        $currency = $this->evaluate([$this->payment('stripe', 'paid', '500.00', 'USD', 'pi_2')]);

        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $unknown['blocking_reasons']);
        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $currency['blocking_reasons']);
    }

    public function test_duplicate_checkout_session_rows_are_counted_once(): void
    {
        $result = $this->evaluate([
            $this->payment('stripe', 'paid', '500.00', 'MXN', '', 'cs_1'),
            $this->payment('stripe', 'paid', '500.00', 'MXN', '', 'cs_1'),
        ]);

        self::assertContains('PAYMENT_ALREADY_CONFIRMED', $result['blocking_reasons']);
        self::assertNotContains('FINANCIAL_REVIEW_REQUIRED', $result['blocking_reasons']);
    }

    public function test_checkout_and_intent_rows_linked_by_checkout_identity_are_counted_once(): void
    {
        $result = $this->evaluate([
            $this->payment('stripe', 'paid', '500.00', 'MXN', '', 'cs_1'),
            $this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_1', 'cs_1'),
        ]);

        self::assertContains('PAYMENT_ALREADY_CONFIRMED', $result['blocking_reasons']);
        self::assertNotContains('FINANCIAL_REVIEW_REQUIRED', $result['blocking_reasons']);
    }

    public function test_unlinked_checkout_and_intent_rows_require_review(): void
    {
        $result = $this->evaluate([
            $this->payment('stripe', 'paid', '500.00', 'MXN', '', 'cs_1'),
            $this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_1'),
        ]);

        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $result['blocking_reasons']);
    }

    public function test_duplicate_identity_with_amount_or_currency_conflict_requires_review(): void
    {
        $amount = $this->evaluate([
            $this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_1'),
            $this->payment('stripe', 'paid', '499.99', 'MXN', 'pi_1'),
        ]);
        $currency = $this->evaluate([
            $this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_1'),
            $this->payment('stripe', 'paid', '500.00', 'USD', 'pi_1'),
        ]);

        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $amount['blocking_reasons']);
        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $currency['blocking_reasons']);
    }

    public function test_manual_paid_requires_a_verifiable_reference(): void
    {
        $valid = $this->evaluate([$this->payment('manual', 'paid', '500.00', 'MXN', 'bank-ref-1')]);
        $unknown = $this->evaluate([$this->payment('manual', 'paid', '500.00', 'MXN')]);

        self::assertContains('PAYMENT_ALREADY_CONFIRMED', $valid['blocking_reasons']);
        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $unknown['blocking_reasons']);
    }

    public function test_refunded_and_invalid_paid_amounts_require_review(): void
    {
        $refunded = $this->evaluate([$this->payment('stripe', 'refunded', '500.00', 'MXN', 'pi_1')]);
        $zero = $this->evaluate([$this->payment('stripe', 'paid', '0.00', 'MXN', 'pi_1')]);
        $negative = $this->evaluate([$this->payment('stripe', 'paid', '-1.00', 'MXN', 'pi_2')]);

        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $refunded['blocking_reasons']);
        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $zero['blocking_reasons']);
        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $negative['blocking_reasons']);
    }

    public function test_normalized_usd_total_and_exact_minor_unit_comparison(): void
    {
        $full = $this->evaluate([$this->payment('stripe', 'paid', '1250.25', 'USD', 'pi_1')], 'USD', '1250.25');
        $short = $this->evaluate([$this->payment('stripe', 'paid', '1250.24', 'USD', 'pi_2')], 'USD', '1250.25');

        self::assertContains('PAYMENT_ALREADY_CONFIRMED', $full['blocking_reasons']);
        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $short['blocking_reasons']);
    }

    public function test_reservation_and_commercial_snapshot_currency_mismatch_requires_review(): void
    {
        $result = $this->evaluate(
            [$this->payment('stripe', 'paid', '500.00', 'MXN', 'pi_currency_snapshot')],
            'MXN',
            '500.00',
            true,
            'completed',
            'reserved',
            'pending_payment',
            'active',
            true,
            'USD',
        );

        self::assertContains('FINANCIAL_REVIEW_REQUIRED', $result['blocking_reasons']);
    }

    public function test_incomplete_contract_and_cancelled_request_block_payment(): void
    {
        $noContract = $this->evaluate([], 'MXN', '500.00', false);
        $pendingContract = $this->evaluate([], 'MXN', '500.00', true, 'sent');
        $cancelledRequest = $this->evaluate([], 'MXN', '500.00', true, 'completed', 'cancelled');

        self::assertContains('CONTRACT_NOT_COMPLETED', $noContract['blocking_reasons']);
        self::assertContains('CONTRACT_NOT_COMPLETED', $pendingContract['blocking_reasons']);
        self::assertContains('REQUEST_NOT_ACTIVE', $cancelledRequest['blocking_reasons']);
    }

    public function test_reservation_state_expiration_aircraft_and_hold_block_payment(): void
    {
        $cancelledReservation = $this->evaluate([], 'MXN', '500.00', true, 'completed', 'reserved', 'cancelled');
        $expiredRequest = $this->evaluate([], 'MXN', '500.00', true, 'completed', 'expired');
        $inactiveAircraft = $this->evaluate([], 'MXN', '500.00', true, 'completed', 'reserved', 'pending_payment', 'inactive');
        $invalidHold = $this->evaluate([], 'MXN', '500.00', true, 'completed', 'reserved', 'pending_payment', 'active', false);

        self::assertContains('RESERVATION_STATUS_NOT_PAYABLE', $cancelledReservation['blocking_reasons']);
        self::assertContains('REQUEST_NOT_ACTIVE', $expiredRequest['blocking_reasons']);
        self::assertContains('AIRCRAFT_NOT_ACTIVE', $inactiveAircraft['blocking_reasons']);
        self::assertContains('AIRCRAFT_HOLD_INVALID', $invalidHold['blocking_reasons']);
    }

    public function test_new_payment_is_blocked_after_flight_departure(): void
    {
        $result = $this->evaluate([], departureAt: now()->subMinute()->toDateTimeString());

        self::assertFalse($result['authorized']);
        self::assertContains('FLIGHT_DEPARTURE_PASSED', $result['blocking_reasons']);
    }

    private function evaluate(
        array $payments,
        string $currency = 'MXN',
        string $amount = '500.00',
        bool $contractExists = true,
        string $contractStatus = 'completed',
        string $requestStatus = 'reserved',
        string $reservationStatus = 'pending_payment',
        string $aircraftStatus = 'active',
        bool $holdValid = true,
        ?string $snapshotCurrency = null,
        ?string $departureAt = null,
    ): array
    {
        $reservation = new Reserva;
        $reservation->forceFill([
            'status' => $reservationStatus,
            'currency' => $currency,
            'total_amount' => $amount,
            'commercial_snapshot' => ['total_amount' => $amount, 'currency' => $snapshotCurrency ?? $currency],
        ]);
        $snapshot = $reservation->commercial_snapshot;
        $snapshot['reservation_id'] = (int) $reservation->id;
        $reservation->forceFill(['commercial_snapshot' => $snapshot]);
        $snapshotHash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $reservation->forceFill(['commercial_snapshot_hash' => $snapshotHash]);
        $reservation->setRelation('flightRequest', (new SolicitudVuelo)->forceFill([
            'status' => $requestStatus,
            'departure_datetime' => $departureAt,
        ]));
        $reservation->setRelation('aircraft', (new Aeronave)->forceFill(['status' => $aircraftStatus]));
        $reservation->setRelation('contract', $contractExists
            ? (new ContratoReserva)->forceFill([
                'docusign_status' => $contractStatus,
                'completed_at' => $contractStatus === 'completed' ? now() : null,
                'docusign_envelope_id' => $contractStatus === 'completed' ? 'env-unit-verified-signature' : null,
                'terms_snapshot' => [
                    ...$snapshot,
                    'commercial_snapshot_hash' => $snapshotHash,
                ],
            ])
            : null);
        $reservation->setRelation('payments', new Collection($payments));

        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('evaluateReservationPaymentAvailability')->once()->andReturn([
            'can_pay' => $holdValid,
            'invalid_reason' => $holdValid ? null : 'hold_not_found',
            'hold_valid' => $holdValid,
            'reservation_booked' => false,
            'availability' => ['available' => true],
        ]);

        return (new ReservationPaymentAuthorizationService($availability, app(\App\Servicios\Reservas\CommercialSnapshotService::class)))
            ->evaluate($reservation);
    }

    private function payment(
        string $provider,
        string $status,
        string $amount,
        string $currency,
        string $intentId = '',
        string $checkoutId = '',
    ): Pago {
        return (new Pago)->forceFill([
            'provider' => $provider,
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'transaction_reference' => $intentId,
            'stripe_payment_intent_id' => $intentId,
            'stripe_checkout_session_id' => $checkoutId,
        ]);
    }
}
