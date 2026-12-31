<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterPaymentOperation;
use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\Reserva;

/** Server-only resolver: clients never supply the Stripe mode. */
class CharterStripeModeResolver
{
    public function __construct(private readonly StripePaymentGateway $stripe) {}

    /** Resolve a reservation against its persisted operation scope, or the server policy for a new one. */
    public function forReservation(Reserva $reservation, int $userId): array
    {
        $operation = CharterPaymentOperation::query()->where('reservation_id', $reservation->id)
            ->orderByDesc('generation')->first();

        return $operation
            ? $this->forStoredOperation($operation)
            : $this->forNewOperation($reservation, $userId);
    }

    /** @return array{mode:string, livemode:bool, authorization_id:?int} */
    public function forNewOperation(Reserva $reservation, int $userId): array
    {
        abort_unless(config('financial_environment.environment') !== 'demo' || $reservation->is_test,
            503, 'FINANCIAL_DEMO_LIVE_RESERVATION_PAYMENT_FORBIDDEN');
        if ($reservation->is_test) {
            if (config('financial_environment.environment') === 'demo') {
                $authorization = app(CharterDemoPaymentPrincipal::class)->authorization();
                $this->assertSyntheticReservation($reservation);
                $this->assertCredentials('test');

                return ['mode' => 'test', 'livemode' => false, 'authorization_id' => (int) $authorization->id];
            }
            abort_unless((bool) config('charter_payments.test_payments_enabled'), 503, 'CHARTER_TEST_PAYMENTS_DISABLED');
            $authorization = CharterTestPaymentAuthorization::query()->where('user_id', $userId)
                ->where('active', true)->first();
            abort_unless($authorization, 403, 'CHARTER_TEST_ACCOUNT_NOT_AUTHORIZED');
            $contract = $reservation->contract;
            abort_unless($contract && $contract->is_test && strtolower((string) $contract->docusign_status) === 'completed'
                && $contract->completed_at !== null && blank($contract->docusign_envelope_id),
                409, 'CHARTER_TEST_CONTRACT_NOT_AUTHORIZED');
            abort_unless($reservation->flightRequest?->is_test === true, 409, 'CHARTER_TEST_FLIGHT_REQUEST_NOT_SYNTHETIC');
            $reservation->loadMissing(['provider', 'aircraft', 'quote']);
            abort_unless($reservation->provider?->is_test === true
                && $reservation->aircraft?->is_test === true
                && $reservation->quote?->is_test === true, 409, 'CHARTER_TEST_INVENTORY_SCOPE_MISMATCH');
            $this->assertCredentials('test');

            return ['mode' => 'test', 'livemode' => false, 'authorization_id' => (int) $authorization->id];
        }

        abort_unless((bool) config('charter_payments.live_payments_enabled'), 503, 'CHARTER_LIVE_PAYMENTS_DISABLED');
        $this->assertCredentials('live');

        return ['mode' => 'live', 'livemode' => true, 'authorization_id' => null];
    }

    /** Validate stored scope without deriving it from current settings. */
    public function forStoredOperation(CharterPaymentOperation $operation, bool $requireActiveTestAuthorization = false): array
    {
        $mode = (string) $operation->stripe_mode;
        abort_unless(config('financial_environment.environment') !== 'demo' || $mode === 'test',
            409, 'FINANCIAL_DEMO_LIVE_OPERATION_FORBIDDEN');
        abort_unless(in_array($mode, ['test', 'live'], true) && $operation->livemode === ($mode === 'live'),
            409, 'CHARTER_PAYMENT_MODE_UNVERIFIED');
        if ($mode === 'test') {
            if (config('financial_environment.environment') === 'demo') {
                $principal = app(CharterDemoPaymentPrincipal::class)->authorization();
                abort_unless((int) $operation->test_authorization_id === (int) $principal->id,
                    409, 'CHARTER_DEMO_PAYMENT_PRINCIPAL_MISMATCH');
                $this->assertSyntheticReservation($operation->reservation);
                $this->assertCredentials('test');

                return ['mode' => 'test', 'livemode' => false, 'authorization_id' => (int) $principal->id];
            }
            $authorization = CharterTestPaymentAuthorization::query()->whereKey($operation->test_authorization_id)
                ->where('user_id', $operation->user_id)->first();
            abort_unless($authorization, 409, 'CHARTER_TEST_AUTHORIZATION_REFERENCE_MISSING');
            if ($requireActiveTestAuthorization) {
                abort_unless((bool) config('charter_payments.test_payments_enabled'), 503, 'CHARTER_TEST_PAYMENTS_DISABLED');
                abort_unless($authorization->active, 403, 'CHARTER_TEST_AUTHORIZATION_REVOKED');
            }
            $operation->loadMissing('reservation.provider', 'reservation.aircraft', 'reservation.quote', 'reservation.flightRequest');
            abort_unless($operation->reservation?->is_test && $operation->reservation?->contract?->is_test
                && $operation->reservation?->provider?->is_test && $operation->reservation?->aircraft?->is_test
                && $operation->reservation?->quote?->is_test && $operation->reservation?->flightRequest?->is_test,
                409, 'CHARTER_TEST_SCOPE_MISMATCH');
        }
        $this->assertCredentials($mode);

        return ['mode' => $mode, 'livemode' => $mode === 'live',
            'authorization_id' => $operation->test_authorization_id ? (int) $operation->test_authorization_id : null];
    }

    public function secretKey(string $mode): string
    {
        return $this->stripe->secretKey($mode);
    }

    public function publishableKey(string $mode): string
    {
        return $this->stripe->publishableKey($mode);
    }

    private function assertCredentials(string $mode): void
    {
        $this->stripe->assertReady($mode);
    }

    private function assertSyntheticReservation(Reserva $reservation): void
    {
        $reservation->loadMissing(['contract', 'flightRequest', 'provider', 'aircraft', 'quote']);
        abort_unless($reservation->is_test && $reservation->contract?->is_test
            && strtolower((string) $reservation->contract?->docusign_status) === 'completed'
            && $reservation->contract?->completed_at !== null && blank($reservation->contract?->docusign_envelope_id)
            && $reservation->flightRequest?->is_test === true && $reservation->provider?->is_test === true
            && $reservation->aircraft?->is_test === true && $reservation->quote?->is_test === true,
            409, 'CHARTER_DEMO_SYNTHETIC_SCOPE_MISMATCH');
    }
}
