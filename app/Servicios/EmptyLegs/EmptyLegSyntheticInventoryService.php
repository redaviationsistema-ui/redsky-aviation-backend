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

/** Creates/reuses only owned, TEST-only inventory from a server-side safe template. */
class EmptyLegSyntheticInventoryService
{
    public function __construct(
        private readonly EmptyLegTestAuthorization $authorization,
        private readonly EmptyLegService $emptyLegs,
    ) {}

    /** @return array{empty_leg:EmptyLeg,aircraft:Aeronave,aircraft_created:bool,template_code:string} */
    public function createDraft(
        Usuario $actor,
        int $providerId,
        string $templateCode,
        array $publicationData,
        ?string $ipAddress,
        ?string $userAgent,
        ?string $requestId,
    ): array {
        if (! (bool) config('empty_legs.test_auto_inventory_enabled')) {
            throw new ServiceUnavailableHttpException(null, 'EMPTY_LEG_TEST_AUTO_INVENTORY_DISABLED');
        }

        $templates = (array) config('empty_legs.test_aircraft_templates', []);
        $template = $templates[$templateCode] ?? null;
        abort_unless(is_array($template), 422, 'EMPTY_LEG_TEST_AIRCRAFT_REFERENCE_NOT_AUTHORIZED');

        return DB::transaction(function () use (
            $actor, $providerId, $templateCode, $template, $publicationData, $ipAddress, $userAgent, $requestId,
        ): array {
            $authorization = EmptyLegTestProvider::query()->where('provider_id', $providerId)->lockForUpdate()->first();
            abort_unless($authorization && $authorization->active, 403, 'EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED');
            abort_unless($this->authorization->providerAuthorized($providerId), 403, 'EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED');

            $provider = Proveedor::query()->whereKey($providerId)->lockForUpdate()->firstOrFail();
            $origin = Aeropuerto::query()->whereKey((int) $publicationData['origin_airport_id'])->firstOrFail();
            abort_unless(strtolower((string) $origin->status) === 'active', 422, 'EMPTY_LEG_TEST_ORIGIN_AIRPORT_INACTIVE');

            $aircraft = Aeronave::query()->where('provider_id', $providerId)
                ->where('is_empty_leg_test', true)
                ->where('model', $template['model'])
                ->where('category', $template['category'])
                ->where('base_airport_id', $origin->id)
                ->where('capacity', '>=', (int) $template['capacity'])
                ->where('range_km', '>=', (int) $template['range_km'])
                ->where('status', 'inactive')->whereNull('approved_at')
                ->whereDoesntHave('documents')->whereDoesntHave('suscripcionesAeronave')
                ->lockForUpdate()->first();
            $aircraftCreated = false;

            if (! $aircraft) {
                $aircraft = $provider->aircraft()->create([
                    'model' => (string) $template['model'],
                    'category' => (string) $template['category'],
                    'registration' => 'TST-'.Str::upper(Str::random(12)),
                    'capacity' => (int) $template['capacity'],
                    'base_airport' => (string) $origin->icao,
                    'base_airport_id' => (int) $origin->id,
                    'range_km' => (int) $template['range_km'],
                    'speed_kmh' => (int) $template['speed_kmh'],
                    'hourly_rate' => 0,
                    'currency' => (string) $publicationData['currency'],
                    'status' => 'inactive',
                    'approved_at' => null,
                ]);
                $aircraft->forceFill(['is_empty_leg_test' => true])->save();
                $aircraftCreated = true;
            }

            $publicationData['aircraft_id'] = (int) $aircraft->id;
            unset($publicationData['aircraft_reference']);
            $leg = $this->emptyLegs->save($providerId, null, $publicationData);

            abort_unless(Schema::hasTable('audit_logs'), 503, 'EMPTY_LEG_TEST_AUTO_INVENTORY_AUDIT_UNAVAILABLE');
            RegistroAuditoria::query()->create([
                'user_id' => $actor->id,
                'action' => 'empty_leg.test_inventory_generated',
                'module' => 'empty_legs_test',
                'entity' => 'empty_leg',
                'entity_id' => (string) $leg->id,
                'result' => 'success',
                'description' => 'Inventario técnico sintético TEST creado o reutilizado desde plantilla segura.',
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'request_id' => $requestId,
                'new_values' => [
                    'provider_id' => $providerId,
                    'aircraft_id' => (int) $aircraft->id,
                    'empty_leg_id' => (int) $leg->id,
                    'template_code' => $templateCode,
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
                'template_code' => $templateCode,
            ];
        }, 3);
    }
}
