<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\Proveedor;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Creates/reuses provider-owned TEST-only inventory based on an owned commercial aircraft. */
class EmptyLegSyntheticInventoryService
{
    public function __construct(
        private readonly EmptyLegTestAuthorization $authorization,
        private readonly EmptyLegService $emptyLegs,
    ) {}

    /** @return array{empty_leg:EmptyLeg,aircraft:Aeronave,aircraft_created:bool,source_aircraft_id:int} */
    public function createDraft(
        Usuario $actor,
        int $providerId,
        int $sourceAircraftId,
        array $publicationData,
        ?string $ipAddress,
        ?string $userAgent,
        ?string $requestId,
    ): array {
        if (! (bool) config('empty_legs.test_auto_inventory_enabled')) {
            throw new ServiceUnavailableHttpException(null, 'EMPTY_LEG_TEST_AUTO_INVENTORY_DISABLED');
        }
        if (! Schema::hasColumn('aircraft', 'test_source_aircraft_id')
            || ! $this->authorization->schemaReady()
            || ! Schema::hasTable('idempotency_keys')
            || ! Schema::hasTable('audit_logs')) {
            throw new ServiceUnavailableHttpException(null, 'EMPTY_LEG_TEST_SCHEMA_UNAVAILABLE');
        }

        return DB::transaction(function () use (
            $actor, $providerId, $sourceAircraftId, $publicationData, $ipAddress, $userAgent, $requestId,
        ): array {
            $authorization = EmptyLegTestProvider::query()->where('provider_id', $providerId)->lockForUpdate()->first();
            abort_unless($authorization && $authorization->active, 403, 'EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED');
            abort_unless($this->authorization->providerAuthorized($providerId), 403, 'EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED');

            // Lock the owner row before the source and reuse lookup. This serializes TEST
            // generation for this provider without locking or changing the commercial aircraft.
            $provider = Proveedor::query()->whereKey($providerId)->lockForUpdate()->firstOrFail();
            $source = Aeronave::query()->whereKey($sourceAircraftId)
                ->where('provider_id', $providerId)->where('is_empty_leg_test', false)
                ->with(['images' => fn ($query) => $query->where('visible_to_client', true)
                    ->whereNotNull('image_url')->orderByDesc('is_main')->orderBy('sort_order')->orderBy('id')])
                ->lockForUpdate()->firstOrFail();
            $origin = Aeropuerto::query()->whereKey((int) $publicationData['origin_airport_id'])->firstOrFail();
            abort_unless(strtolower((string) $origin->status) === 'active', 422, 'EMPTY_LEG_TEST_ORIGIN_AIRPORT_INACTIVE');

            $aircraft = Aeronave::query()->where('provider_id', $providerId)
                ->where('is_empty_leg_test', true)
                ->where('test_source_aircraft_id', $source->id)
                ->where('status', 'inactive')->whereNull('approved_at')
                ->whereDoesntHave('documents')->whereDoesntHave('suscripcionesAeronave')
                ->lockForUpdate()->first();
            $aircraftCreated = false;

            if (! $aircraft) {
                $aircraft = $provider->aircraft()->create([
                    'manufacturer' => $source->manufacturer,
                    'model' => $source->model,
                    'model_year' => $source->model_year,
                    'category' => $source->category,
                    'registration' => 'TST-'.Str::upper(Str::random(12)),
                    'capacity' => (int) $source->capacity,
                    'base_airport' => $source->base_airport,
                    'base_airport_id' => $source->base_airport_id,
                    'range_km' => $source->range_km,
                    'speed_kmh' => $source->speed_kmh,
                    'hourly_rate' => 0,
                    'currency' => (string) $publicationData['currency'],
                    'status' => 'inactive',
                    'approved_at' => null,
                ]);
                $aircraft->forceFill([
                    'is_empty_leg_test' => true,
                    'test_source_aircraft_id' => (int) $source->id,
                ])->save();
                foreach ($source->images as $index => $image) {
                    $aircraft->images()->create([
                        'kind' => $image->kind,
                        'title' => $image->title,
                        'image_url' => $image->image_url,
                        'is_main' => (bool) $image->is_main && $index === 0,
                        'visible_to_client' => true,
                        'sort_order' => (int) $image->sort_order,
                    ]);
                }
                $aircraftCreated = true;
            }

            $publicationData['aircraft_id'] = (int) $aircraft->id;
            unset($publicationData['aircraft_reference_id']);
            $leg = $this->emptyLegs->save($providerId, null, $publicationData);

            abort_unless(Schema::hasTable('audit_logs'), 503, 'EMPTY_LEG_TEST_AUTO_INVENTORY_AUDIT_UNAVAILABLE');
            RegistroAuditoria::query()->create([
                'user_id' => $actor->id,
                'action' => 'empty_leg.test_inventory_generated',
                'module' => 'empty_legs_test',
                'entity' => 'empty_leg',
                'entity_id' => (string) $leg->id,
                'result' => 'success',
                'description' => 'Representación TEST creada o reutilizada desde aeronave propia.',
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'request_id' => $requestId,
                'new_values' => [
                    'provider_id' => $providerId,
                    'source_aircraft_id' => (int) $source->id,
                    'test_aircraft_id' => (int) $aircraft->id,
                    'empty_leg_id' => (int) $leg->id,
                    'aircraft_created' => $aircraftCreated,
                    'synthetic_test_scope' => true,
                    'aircraft_status' => (string) $aircraft->status,
                    'approved_at' => $aircraft->approved_at,
                    'documents_copied' => false,
                    'subscriptions_created' => false,
                ],
            ]);

            return [
                'empty_leg' => $leg,
                'aircraft' => $aircraft->fresh(),
                'aircraft_created' => $aircraftCreated,
                'source_aircraft_id' => (int) $source->id,
            ];
        }, 3);
    }
}
