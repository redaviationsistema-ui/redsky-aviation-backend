<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Modelos\EmptyLegTestAccount;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\Proveedor;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Usuario;
use Illuminate\Support\Facades\DB;

class EmptyLegTestAdministrationService
{
    public function __construct(private readonly EmptyLegTestAuthorization $authorization) {}

    public function accounts() { $this->authorization->assertSchemaReady(); return EmptyLegTestAccount::query()->with(['user:id,name,email,role', 'authorizer:id,name,email'])->latest('id')->paginate(50); }
    public function account(int $id): EmptyLegTestAccount { $this->authorization->assertSchemaReady(); return EmptyLegTestAccount::query()->with(['user:id,name,email,role', 'authorizer:id,name,email'])->findOrFail($id); }
    public function providers(array $filters = [])
    {
        $this->authorization->assertSchemaReady();

        return Proveedor::query()
            ->whereHas('user', fn ($query) => $query->where('role', Usuario::ROLE_PROVIDER))
            ->with([
                'testAuthorization.authorizer:id,name,email',
                'aircraft' => fn ($query) => $query->where('is_empty_leg_test', true)
                    ->with('testSourceAircraft:id,provider_id,manufacturer,model,category,capacity,range_km,speed_kmh'),
            ])
            ->withCount([
                'aircraft as commercial_aircraft_count' => fn ($query) => $query->where('is_empty_leg_test', false),
                'aircraft as synthetic_test_aircraft_count' => fn ($query) => $query->where('is_empty_leg_test', true),
            ])
            ->selectSub(DB::table('empty_legs')->selectRaw('count(*)')
                ->whereColumn('empty_legs.provider_id', 'providers.id')->where('is_test', false), 'commercial_publication_count')
            ->selectSub(DB::table('empty_legs')->selectRaw('count(*)')
                ->whereColumn('empty_legs.provider_id', 'providers.id')->where('is_test', true), 'test_publication_count')
            ->when(isset($filters['approval_status']), fn ($query) => $query->where('approval_status', $filters['approval_status']))
            ->when(! empty($filters['search']), function ($query) use ($filters) {
                $search = trim((string) $filters['search']);
                $query->where(function ($scope) use ($search) {
                    $scope->where('company_name', 'ilike', '%'.$search.'%')
                        ->orWhere('commercial_name', 'ilike', '%'.$search.'%')
                        ->orWhereHas('user', fn ($user) => $user->where('name', 'ilike', '%'.$search.'%')
                            ->orWhere('email', 'ilike', '%'.$search.'%'));
                });
            })
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->through(function (Proveedor $provider): array {
                $scopes = $this->authorization->providerAllowedScopes($provider);

                return [
                    'id' => (int) $provider->id,
                    'provider_id' => (int) $provider->id,
                    'company_name' => $provider->company_name,
                    'commercial_name' => $provider->commercial_name,
                    'approval_status' => $provider->resolvedApprovalStatus(),
                    'access_enabled' => $scopes['live'],
                    'allowed_scopes' => $scopes['allowed_scopes'],
                    'active' => $provider->testAuthorization === null ? null : (bool) $provider->testAuthorization->active,
                    'authorization_status' => $provider->testAuthorization === null
                        ? 'not_authorized'
                        : ($provider->testAuthorization->active ? 'active' : 'revoked'),
                    'authorization_id' => $provider->testAuthorization?->id,
                    'reason' => $provider->testAuthorization?->reason,
                    'updated_at' => $provider->testAuthorization?->updated_at,
                    'authorizer' => $provider->testAuthorization?->authorizer,
                    'aircraft_metrics' => [
                        'commercial' => (int) $provider->commercial_aircraft_count,
                        'synthetic_test' => (int) $provider->synthetic_test_aircraft_count,
                    ],
                    'synthetic_aircraft' => $provider->aircraft->map(fn (Aeronave $aircraft): array => [
                        'id' => (int) $aircraft->id,
                        'manufacturer' => $aircraft->manufacturer,
                        'model' => $aircraft->model,
                        'category' => $aircraft->category,
                        'capacity' => (int) $aircraft->capacity,
                        'test_source_aircraft_id' => $aircraft->test_source_aircraft_id,
                        'test_source_aircraft' => $aircraft->testSourceAircraft ? [
                            'id' => (int) $aircraft->testSourceAircraft->id,
                            'manufacturer' => $aircraft->testSourceAircraft->manufacturer,
                            'model' => $aircraft->testSourceAircraft->model,
                            'category' => $aircraft->testSourceAircraft->category,
                            'capacity' => (int) $aircraft->testSourceAircraft->capacity,
                            'range_km' => $aircraft->testSourceAircraft->range_km,
                            'speed_kmh' => $aircraft->testSourceAircraft->speed_kmh,
                        ] : null,
                    ])->values()->all(),
                    'commercial_publication_count' => (int) $provider->commercial_publication_count,
                    'test_publication_count' => (int) $provider->test_publication_count,
                ];
            });
    }

    public function authorizeAccount(Usuario $actor, Usuario $user, string $reason, ?string $ip, ?string $agent): EmptyLegTestAccount
    {
        $this->authorization->assertSchemaReady();
        abort_unless($this->authorization->enabled(), 409, 'empty_leg_test_payments_disabled');
        abort_unless($user->role === Usuario::ROLE_CLIENT, 422, 'test_account_must_be_client');
        return DB::transaction(function () use ($actor, $user, $reason, $ip, $agent) {
            $row = EmptyLegTestAccount::query()->where('user_id', $user->id)->lockForUpdate()->first();
            $before = $row?->only(['active', 'reason']);
            if (! $row) $row = new EmptyLegTestAccount(['user_id' => $user->id]);
            $row->fill(['active' => true, 'authorized_by' => $actor->id, 'reason' => $reason])->save();
            $this->audit($actor, 'authorized', 'empty_leg_test_account', (int) $user->id, $before, $row->only(['active', 'reason']), $reason, $ip, $agent);
            return $row->load(['user:id,name,email,role', 'authorizer:id,name,email']);
        });
    }

    public function revokeAccount(Usuario $actor, EmptyLegTestAccount $row, string $reason, ?string $ip, ?string $agent): EmptyLegTestAccount
    {
        $this->authorization->assertSchemaReady();
        return DB::transaction(function () use ($actor, $row, $reason, $ip, $agent) {
            $row = EmptyLegTestAccount::query()->lockForUpdate()->findOrFail($row->id);
            $before = $row->only(['active', 'reason']);
            $row->fill(['active' => false, 'authorized_by' => $actor->id, 'reason' => $reason])->save();
            $this->audit($actor, 'revoked', 'empty_leg_test_account', (int) $row->user_id, $before, $row->only(['active', 'reason']), $reason, $ip, $agent);
            return $row->load(['user:id,name,email,role', 'authorizer:id,name,email']);
        });
    }

    public function associateProvider(Usuario $actor, Proveedor $provider, string $reason, ?string $ip, ?string $agent): EmptyLegTestProvider
    {
        $this->authorization->assertSchemaReady();
        abort_unless($provider->user()->where('role', Usuario::ROLE_PROVIDER)->exists(), 422, 'test_authorization_target_must_be_provider');
        return DB::transaction(function () use ($actor, $provider, $reason, $ip, $agent) {
            $row = EmptyLegTestProvider::query()->where('provider_id', $provider->id)->lockForUpdate()->first();
            $before = $row?->only(['active', 'reason']);
            if (! $row) $row = new EmptyLegTestProvider(['provider_id' => $provider->id]);
            $row->fill(['active' => true, 'authorized_by' => $actor->id, 'reason' => $reason])->save();
            $this->audit($actor, 'associated', 'empty_leg_test_provider', (int) $provider->id, $before, $row->only(['active', 'reason']), $reason, $ip, $agent);
            return $row->load(['provider:id,company_name,user_id', 'authorizer:id,name,email']);
        });
    }

    public function revokeProvider(Usuario $actor, EmptyLegTestProvider $row, string $reason, ?string $ip, ?string $agent): EmptyLegTestProvider
    {
        $this->authorization->assertSchemaReady();
        return DB::transaction(function () use ($actor, $row, $reason, $ip, $agent) {
            $row = EmptyLegTestProvider::query()->lockForUpdate()->findOrFail($row->id);
            $before = $row->only(['active', 'reason']);
            $row->fill(['active' => false, 'authorized_by' => $actor->id, 'reason' => $reason])->save();
            $this->audit($actor, 'revoked', 'empty_leg_test_provider', (int) $row->provider_id, $before, $row->only(['active', 'reason']), $reason, $ip, $agent);
            return $row->load(['provider:id,company_name,user_id', 'authorizer:id,name,email']);
        });
    }

    public function auditHistory() { $this->authorization->assertSchemaReady(); return RegistroAuditoria::query()->where('module', 'empty_leg_test_access')->latest('id')->paginate(100); }

    private function audit(Usuario $actor, string $action, string $entity, int $id, ?array $before, array $after, string $reason, ?string $ip, ?string $agent): void
    {
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('audit_logs'), 503, 'audit_unavailable');
        RegistroAuditoria::query()->create([
            'admin_user_id' => $actor->id, 'user_id' => $entity === 'empty_leg_test_account' ? $id : null,
            'action' => $action, 'module' => 'empty_leg_test_access', 'entity' => $entity, 'entity_id' => $id,
            'reason' => $reason, 'result' => 'success', 'old_values' => $before, 'new_values' => $after,
            'description' => "Empty Leg TEST {$action}", 'ip_address' => $ip, 'user_agent' => $agent,
        ]);
    }
}
