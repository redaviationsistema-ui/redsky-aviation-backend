<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegPublication;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Resolves test scope from persisted Laravel-owned records; request flags are ignored. */
class EmptyLegTestAuthorization
{
    private ?bool $verifiedDemo = null;

    private function inVerifiedDemo(): bool
    {
        if (config('financial_environment.environment') !== 'demo') return false;
        if ($this->verifiedDemo === null) {
            $this->verifiedDemo = app(FinancialEnvironmentIdentityResolver::class)->demoIdentity()['verified'];
        }

        return $this->verifiedDemo;
    }

    public function schemaReady(): bool
    {
        return Schema::hasTable('empty_leg_test_accounts') && Schema::hasTable('empty_leg_test_providers')
            && Schema::hasColumns('aircraft', ['is_empty_leg_test'])
            && Schema::hasColumns('empty_legs', ['is_test'])
            && Schema::hasColumns('empty_leg_publications', ['is_test'])
            && Schema::hasColumns('empty_leg_bookings', ['is_test']);
    }

    public function assertSchemaReady(): void
    {
        if (! $this->schemaReady()) throw new HttpResponseException(response()->json([
            'success' => false, 'code' => 'EMPTY_LEG_TEST_SCHEMA_UNAVAILABLE',
            'message' => 'La autorización de pruebas no está disponible.',
        ], 503));
    }

    public function authorizedAdmin(int|Usuario $actor): bool
    {
        return $actor instanceof Usuario && $actor->status === 'active' && $actor->hasRole(Usuario::ROLE_ADMIN);
    }

    public function enabled(): bool
    {
        return (bool) config('empty_legs.test_payments_enabled');
    }

    public function userAuthorized(int|Usuario $user): bool
    {
        $id = $user instanceof Usuario ? (int) $user->id : $user;
        if ($this->inVerifiedDemo()) {
            return Usuario::query()->whereKey($id)->where('role', Usuario::ROLE_CLIENT)->where('status', 'active')->exists();
        }
        return Schema::hasTable('empty_leg_test_accounts')
            && (bool) \App\Modelos\EmptyLegTestAccount::query()->where('user_id', $id)->where('active', true)->exists();
    }

    /** A persisted TEST classification survives revocation and never falls through to LIVE. */
    public function userHasTestClassification(int|Usuario $user): bool
    {
        $id = $user instanceof Usuario ? (int) $user->id : $user;
        if ($this->inVerifiedDemo()) return Usuario::query()->whereKey($id)->exists();
        return Schema::hasTable('empty_leg_test_accounts')
            && (bool) \App\Modelos\EmptyLegTestAccount::query()->where('user_id', $id)->exists();
    }

    public function revoked(int|Usuario $user): bool
    {
        $id = $user instanceof Usuario ? (int) $user->id : $user;
        return Schema::hasTable('empty_leg_test_accounts')
            && (bool) \App\Modelos\EmptyLegTestAccount::query()->where('user_id', $id)->where('active', false)->exists();
    }

    public function scopeForClient(Builder $query, int|Usuario $user): Builder
    {
        if (! $this->userHasTestClassification($user)) return $query->where('is_test', false);
        if (! $this->userAuthorized($user)) return $query->whereRaw('1 = 0');

        $query->where('is_test', true)
            ->whereHas('publication', fn (Builder $publication) => $publication
                ->where('is_test', true)->whereColumn('is_test', 'empty_legs.is_test'))
            ->whereHas('aircraft', fn (Builder $aircraft) => $aircraft->where('is_empty_leg_test', true));
        if ($this->inVerifiedDemo()) return $query;

        return $query->whereHas('aircraft.provider.testAuthorization', fn (Builder $provider) => $provider->where('active', true));
    }

    public function providerAuthorized(int|Proveedor $provider): bool
    {
        $id = $provider instanceof Proveedor ? (int) $provider->id : $provider;
        if ($this->inVerifiedDemo()) {
            return Proveedor::query()->whereKey($id)->whereHas('user', fn (Builder $user) => $user
                ->where('role', Usuario::ROLE_PROVIDER)->where('status', 'active'))->exists();
        }
        return Schema::hasTable('empty_leg_test_providers')
            && (bool) \App\Modelos\EmptyLegTestProvider::query()->where('provider_id', $id)->where('active', true)->exists();
    }

    /** Preserve provider TEST classification after revocation. */
    public function providerHasTestClassification(int|Proveedor $provider): bool
    {
        $id = $provider instanceof Proveedor ? (int) $provider->id : $provider;
        if ($this->inVerifiedDemo()) return Proveedor::query()->whereKey($id)->exists();
        return Schema::hasTable('empty_leg_test_providers')
            && (bool) \App\Modelos\EmptyLegTestProvider::query()->where('provider_id', $id)->exists();
    }

    public function aircraftIsSynthetic(Aeronave $aircraft): bool
    {
        return (bool) ($aircraft->is_empty_leg_test ?? false)
            && $aircraft->provider_id !== null && $this->providerAuthorized((int) $aircraft->provider_id);
    }

    public function legIsSynthetic(EmptyLeg $leg): bool
    {
        $leg->loadMissing('aircraft.provider');
        return (bool) ($leg->is_test ?? false)
            && $this->aircraftIsSynthetic($leg->aircraft)
            && (int) $leg->provider_id === (int) $leg->aircraft->provider_id;
    }

    public function publicationIsSynthetic(EmptyLegPublication $publication): bool
    {
        $publication->loadMissing('emptyLeg.aircraft');
        return (bool) ($publication->is_test ?? false)
            && $this->legIsSynthetic($publication->emptyLeg);
    }

    public function bookingIsSynthetic(EmptyLegBooking $booking): bool
    {
        $booking->loadMissing('publication.emptyLeg.aircraft');
        return (bool) ($booking->is_test ?? false)
            && $this->publicationIsSynthetic($booking->publication)
            && $this->userAuthorized((int) $booking->client_id);
    }

    public function assertBookingScope(EmptyLegBooking $booking, int|Usuario $user, bool $test): void
    {
        $userId = $user instanceof Usuario ? (int) $user->id : $user;
        abort_unless((int) $booking->client_id === $userId, 404);
        $authorized = $this->userAuthorized($user);
        $classified = $this->userHasTestClassification($user);
        abort_unless($test ? ($authorized && $this->bookingIsSynthetic($booking)) : (! $booking->is_test && ! $classified), 404);
    }

    public function assertPublicationCompatible(EmptyLegPublication $publication): void
    {
        abort_unless((bool) $publication->is_test === $this->legIsSynthetic($publication->emptyLeg), 409, 'empty_leg_test_scope_mismatch');
    }
}
