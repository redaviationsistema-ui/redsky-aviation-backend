<?php

namespace App\Servicios\EmptyLegs;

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
    public function providers() { $this->authorization->assertSchemaReady(); return EmptyLegTestProvider::query()->with(['provider:id,company_name,user_id', 'authorizer:id,name,email'])->latest('id')->paginate(50); }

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
        abort_unless($this->authorization->enabled(), 409, 'empty_leg_test_payments_disabled');
        abort_if(DB::table('empty_legs')->where('provider_id', $provider->id)->exists(), 409, 'provider_has_existing_empty_legs');
        abort_if(DB::table('aircraft')->where('provider_id', $provider->id)->where('is_empty_leg_test', false)->exists(), 409, 'provider_has_productive_aircraft');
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
