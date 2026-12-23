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
        if (! $this->isDemo()) return;
        $reservation->loadMissing(['flightRequest', 'provider', 'aircraft', 'quote']);
        $this->markDemoRecord($reservation->flightRequest);
        $this->markDemoRecord($reservation->provider);
        $this->markDemoRecord($reservation->aircraft);
        $this->markDemoRecord($reservation->quote);
        $this->markDemoRecord($reservation);
    }
}
