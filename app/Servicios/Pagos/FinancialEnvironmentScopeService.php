<?php

namespace App\Servicios\Pagos;

use App\Modelos\Reserva;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** Server-owned TEST classification for newly created records in the isolated DEMO service. */
class FinancialEnvironmentScopeService
{
    public function isDemo(): bool
    {
        return config('financial_environment.environment') === 'demo';
    }

    public function markDemoRecord(?Model $record): void
    {
        if (! $this->isDemo() || ! $record) return;
        app(FinancialEnvironmentIdentityResolver::class)->assertDemoIdentity();
        if (! Schema::connection($record->getConnectionName())->hasColumn($record->getTable(), 'is_test')) return;
        if ((bool) $record->getAttribute('is_test')) return;

        $record->forceFill(['is_test' => true])->save();
    }

    public function markReservationScope(Reserva $reservation): void
    {
        $reservation->loadMissing(['flightRequest', 'provider', 'aircraft', 'quote']);
        if ($this->isDemo()) {
            $this->markDemoRecord($reservation->flightRequest);
            $this->markDemoRecord($reservation->provider);
            $this->markDemoRecord($reservation->aircraft);
            $this->markDemoRecord($reservation->quote);
            $this->markDemoRecord($reservation);

            return;
        }

        // Preserve an explicitly synthetic TEST scope when a reservation is
        // assembled from already TEST-scoped source records. Do not infer TEST
        // from deployment configuration or promote ordinary commercial rows.
        $sourceScopes = [
            $reservation->flightRequest?->is_test === true,
            $reservation->provider?->is_test === true,
            $reservation->aircraft?->is_test === true,
            $reservation->quote?->is_test === true,
        ];
        $testSourceCount = count(array_filter($sourceScopes));
        if ($testSourceCount === 0) {
            abort_unless(! $reservation->is_test, 409, 'CHARTER_TEST_RESERVATION_SOURCE_SCOPE_MISMATCH');

            return;
        }

        abort_unless($testSourceCount === count($sourceScopes), 409, 'CHARTER_TEST_RESERVATION_SOURCE_SCOPE_MISMATCH');
        if (! $reservation->is_test) {
            $reservation->forceFill(['is_test' => true])->save();
        }
    }
}
