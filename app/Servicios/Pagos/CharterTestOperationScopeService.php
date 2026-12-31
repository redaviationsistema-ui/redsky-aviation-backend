<?php

namespace App\Servicios\Pagos;

use App\Modelos\Aeronave;
use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Server-owned Charter TEST scope and isolated, non-operational inventory. */
class CharterTestOperationScopeService
{
    public function mode(): string
    {
        $mode = strtolower(trim((string) config('charter_payments.mode', 'live')));
        abort_unless(in_array($mode, ['test', 'live'], true), 503, 'CHARTER_PAYMENT_MODE_INVALID');

        return $mode;
    }

    public function isTestMode(): bool
    {
        return $this->mode() === 'test';
    }

    public function assertAuthorized(Usuario $client): CharterTestPaymentAuthorization
    {
        abort_unless((bool) config('charter_payments.test_payments_enabled'), 503, 'CHARTER_TEST_PAYMENTS_DISABLED');
        $authorization = CharterTestPaymentAuthorization::query()->where('user_id', $client->id)
            ->where('active', true)->whereNull('revoked_at')->first();
        abort_unless($authorization, 403, 'CHARTER_TEST_ACCOUNT_NOT_AUTHORIZED');

        return $authorization;
    }

    /**
     * Copy the selected catalog aircraft into inactive TEST inventory. No
     * operational rows or availability blocks are copied or changed.
     *
     * @return array{provider:Proveedor,aircraft:Aeronave,source:Aeronave}
     */
    public function syntheticInventoryFor(Usuario $client, int $sourceAircraftId): array
    {
        abort_unless($sourceAircraftId > 0, 422, 'CHARTER_TEST_AIRCRAFT_SELECTION_REQUIRED');
        abort_unless(Schema::hasColumn('flight_requests', 'is_test')
            && Schema::hasColumn('quotes', 'is_test')
            && Schema::hasColumn('reservations', 'is_test')
            && Schema::hasColumn('providers', 'is_test')
            && Schema::hasColumn('aircraft', 'is_test')
            && Schema::hasColumn('reservation_contracts', 'is_test'), 503, 'CHARTER_TEST_SCOPE_SCHEMA_UNAVAILABLE');

        return DB::transaction(function () use ($client, $sourceAircraftId): array {
            $client = Usuario::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();
            $this->assertAuthorized($client);
            $source = Aeronave::query()->with('provider')->whereKey($sourceAircraftId)->firstOrFail();
            abort_unless(! $source->is_test && $source->provider, 422, 'CHARTER_TEST_SOURCE_AIRCRAFT_INVALID');
            abort_unless((int) $source->capacity > 0 && (float) $source->hourly_rate > 0,
                422, 'CHARTER_TEST_SOURCE_AIRCRAFT_NOT_PRICED');

            $suffix = substr(hash('sha256', 'charter-test-client:'.$client->id), 0, 18);
            $email = 'charter-test-provider-'.$suffix.'@example.invalid';
            $providerUser = Usuario::query()->where('email', $email)->first();
            if (! $providerUser) {
                $providerUser = Usuario::query()->create([
                    'name' => 'Synthetic Charter TEST Provider '.$suffix,
                    'email' => $email,
                    'password' => Hash::make(Str::random(64)),
                    'role' => 'provider',
                    'status' => 'inactive',
                ]);
            }

            $provider = Proveedor::query()->where('user_id', $providerUser->id)->first();
            if (! $provider) {
                $provider = Proveedor::query()->create([
                    'user_id' => $providerUser->id,
                    'company_name' => 'Synthetic Charter TEST Provider '.$suffix,
                    'commercial_name' => 'Synthetic Charter TEST Provider '.$suffix,
                    'approval_status' => 'suspended',
                    'notes' => 'Charter TEST-only inventory. Not available for commercial operations.',
                ]);
                $provider->forceFill(['is_test' => true])->save();
            }
            abort_unless($provider->is_test, 409, 'CHARTER_TEST_PROVIDER_SCOPE_MISMATCH');
            $provider = Proveedor::query()->whereKey($provider->id)->lockForUpdate()->firstOrFail();

            $aircraftQuery = Aeronave::query()->where('provider_id', $provider->id)->where('is_test', true);
            if (Schema::hasColumn('aircraft', 'test_source_aircraft_id')) {
                $aircraftQuery->where('test_source_aircraft_id', $source->id);
            } else {
                $aircraftQuery->where('registration', 'TST-CHARTER-'.$source->id);
            }
            $aircraft = $aircraftQuery->lockForUpdate()->first();
            if (! $aircraft) {
                $attributes = [
                    'manufacturer' => $source->manufacturer,
                    'model' => $source->model,
                    'category' => $source->category,
                    'model_year' => $source->model_year,
                    'registration' => 'TST-CHARTER-'.$source->id,
                    'capacity' => (int) $source->capacity,
                    'base_airport' => $source->base_airport,
                    'base_airport_id' => $source->base_airport_id,
                    'range_km' => $source->range_km,
                    'speed_kmh' => $source->speed_kmh,
                    'hourly_rate' => $source->hourly_rate,
                    'airport_expenses_usd' => $source->airport_expenses_usd,
                    'minimum_hours' => $source->minimum_hours,
                    'minimum_route_price' => $source->minimum_route_price,
                    'climb_descent_minutes' => $source->climb_descent_minutes,
                    'climb_descent_source' => $source->climb_descent_source,
                    'operational_cost' => $source->operational_cost,
                    'fuel_burn_gph' => $source->fuel_burn_gph,
                    'engine_reserve_rate' => $source->engine_reserve_rate,
                    'insurance_rate' => $source->insurance_rate,
                    'maintenance_rate' => $source->maintenance_rate,
                    'crew_rate' => $source->crew_rate,
                    'repositioning_fee' => $source->repositioning_fee,
                    'overnight_fee' => $source->overnight_fee,
                    'currency' => $source->currency ?: 'USD',
                    'status' => 'inactive',
                    'approved_at' => null,
                ];
                if (Schema::hasColumn('aircraft', 'is_active')) {
                    $attributes['is_active'] = false;
                }
                if (Schema::hasColumn('aircraft', 'test_source_aircraft_id')) {
                    $attributes['test_source_aircraft_id'] = (int) $source->id;
                }
                $aircraft = $provider->aircraft()->create($attributes);
                $aircraft->forceFill(['is_test' => true])->save();
            }

            abort_unless($aircraft->is_test && (int) $aircraft->provider_id === (int) $provider->id,
                409, 'CHARTER_TEST_AIRCRAFT_SCOPE_MISMATCH');

            return ['provider' => $provider, 'aircraft' => $aircraft, 'source' => $source];
        }, 3);
    }
}
