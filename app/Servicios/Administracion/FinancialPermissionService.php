<?php

namespace App\Servicios\Administracion;

use App\Modelos\FinancialPermission;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Usuario;
use App\Modelos\UserFinancialPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinancialPermissionService
{
    public function schemaReady(): bool
    {
        return Schema::hasTable('financial_permissions') && Schema::hasTable('user_financial_permissions');
    }

    public function userHas(Usuario $user, string $code): bool
    {
        if (! $this->schemaReady() || ! $this->isActiveAdmin($user)) return false;

        return UserFinancialPermission::query()->where('user_id', $user->id)->where('is_active', true)
            ->whereNull('revoked_at')->whereHas('permission', fn ($query) => $query->where('code', $code)->where('is_active', true))
            ->exists();
    }

    public function catalog()
    {
        $this->assertSchemaReady();
        return FinancialPermission::query()->orderBy('product')->orderBy('code')->get();
    }

    public function forUser(Usuario $user)
    {
        $this->assertSchemaReady();
        return UserFinancialPermission::query()->with(['permission:id,code,product,action,description,is_active', 'grantedBy:id,name', 'revokedBy:id,name'])
            ->where('user_id', $user->id)->latest('id')->paginate(100);
    }

    public function grant(Usuario $actor, Usuario $target, string $code, string $reason, ?string $ip, ?string $agent, ?string $requestId = null): UserFinancialPermission
    {
        $this->assertSchemaReady();
        abort_unless($this->isActiveAdmin($actor), 403, 'financial_permission_actor_inactive_or_not_admin');
        abort_unless($actor->id !== $target->id, 403, 'financial_permission_self_assignment_forbidden');
        abort_unless($this->isActiveAdmin($target), 422, 'financial_permission_target_must_be_active_admin');
        abort_unless($this->userHas($actor, 'financial_permissions.assign'), 403, 'financial_permission_assign_forbidden');

        return DB::transaction(function () use ($actor, $target, $code, $reason, $ip, $agent, $requestId): UserFinancialPermission {
            $lockedActor = Usuario::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $lockedTarget = Usuario::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->isActiveAdmin($lockedActor), 403, 'financial_permission_actor_inactive_or_not_admin');
            abort_unless($this->userHas($lockedActor, 'financial_permissions.assign'), 403, 'financial_permission_assign_forbidden');
            abort_unless($this->isActiveAdmin($lockedTarget), 422, 'financial_permission_target_must_be_active_admin');
            $permission = FinancialPermission::query()->where('code', $code)->where('is_active', true)->lockForUpdate()->first();
            abort_unless($permission, 404, 'financial_permission_not_found');
            $existing = UserFinancialPermission::query()->where('user_id', $target->id)
                ->where('financial_permission_id', $permission->id)->where('is_active', true)->lockForUpdate()->first();
            abort_if($existing, 409, 'financial_permission_already_assigned');

            $row = UserFinancialPermission::query()->create([
                'user_id' => $lockedTarget->id, 'financial_permission_id' => $permission->id,
                'granted_by_user_id' => $actor->id, 'reason' => trim($reason), 'granted_at' => now(), 'is_active' => true,
            ]);
            $this->audit($actor, $target, $permission, 'financial_permission_assigned', null, $row, $reason, $ip, $agent, $requestId);
            return $row->load(['permission', 'grantedBy:id,name']);
        }, 3);
    }

    public function revoke(Usuario $actor, Usuario $target, int $assignmentId, string $reason, ?string $ip, ?string $agent, ?string $requestId = null): UserFinancialPermission
    {
        $this->assertSchemaReady();
        abort_unless($this->isActiveAdmin($actor), 403, 'financial_permission_actor_inactive_or_not_admin');
        abort_unless($this->userHas($actor, 'financial_permissions.revoke'), 403, 'financial_permission_revoke_forbidden');

        return DB::transaction(function () use ($actor, $target, $assignmentId, $reason, $ip, $agent, $requestId): UserFinancialPermission {
            $lockedActor = Usuario::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->isActiveAdmin($lockedActor), 403, 'financial_permission_actor_inactive_or_not_admin');
            abort_unless($this->userHas($lockedActor, 'financial_permissions.revoke'), 403, 'financial_permission_revoke_forbidden');
            $row = UserFinancialPermission::query()->with('permission')->where('user_id', $target->id)->lockForUpdate()->findOrFail($assignmentId);
            abort_unless($row->is_active && $row->revoked_at === null, 409, 'financial_permission_already_revoked');
            $before = ['is_active' => true, 'revoked_at' => null];
            $row->forceFill(['is_active' => false, 'revoked_by_user_id' => $actor->id, 'revoked_reason' => trim($reason), 'revoked_at' => now()])->save();
            $this->audit($actor, $target, $row->permission, 'financial_permission_revoked', $before, $row, $reason, $ip, $agent, $requestId);
            return $row->fresh(['permission', 'grantedBy:id,name', 'revokedBy:id,name']);
        }, 3);
    }

    public function auditForUser(Usuario $target)
    {
        abort_unless(Schema::hasTable('audit_logs'), 503, 'financial_permission_audit_unavailable');
        return RegistroAuditoria::query()->with('user:id,name,email')->where('module', 'financial_permissions')
            ->where('metadata->target_user_id', (int) $target->id)->latest('id')->paginate(100);
    }

    public function bootstrapGrant(Usuario $actor, Usuario $target, string $reason): void
    {
        $this->assertSchemaReady();
        abort_unless($this->isActiveAdmin($target), 422, 'financial_permission_target_must_be_active_admin');
        DB::transaction(function () use ($actor, $target, $reason): void {
            $assignPermissionId = FinancialPermission::query()->where('code', 'financial_permissions.assign')->value('id');
            abort_unless($assignPermissionId, 503, 'financial_permission_catalog_incomplete');
            abort_if(UserFinancialPermission::query()->where('financial_permission_id', $assignPermissionId)->where('is_active', true)->exists(), 409, 'financial_permission_bootstrap_already_completed');
            foreach (['financial_permissions.read', 'financial_permissions.assign', 'financial_permissions.revoke'] as $code) {
                $permission = FinancialPermission::query()->where('code', $code)->where('is_active', true)->firstOrFail();
                if (UserFinancialPermission::query()->where('user_id', $target->id)->where('financial_permission_id', $permission->id)->where('is_active', true)->exists()) continue;
                $row = UserFinancialPermission::query()->create([
                    'user_id' => $target->id, 'financial_permission_id' => $permission->id,
                    'granted_by_user_id' => $actor->id, 'reason' => $reason, 'granted_at' => now(), 'is_active' => true,
                ]);
                $this->audit($actor, $target, $permission, 'financial_permission_bootstrapped', null, $row, $reason, null, null, null);
            }
        }, 3);
    }

    public function assertSchemaReady(): void
    {
        abort_unless($this->schemaReady(), 503, 'financial_permission_schema_unavailable');
    }

    private function isActiveAdmin(Usuario $user): bool
    {
        return $user->status === 'active'
            && Schema::hasTable('roles') && Schema::hasTable('user_roles')
            && $user->roles()->where('roles.code', Usuario::ROLE_ADMIN)->where('roles.is_active', true)->exists();
    }

    private function audit(Usuario $actor, Usuario $target, FinancialPermission $permission, string $action, ?array $before, UserFinancialPermission $row, string $reason, ?string $ip, ?string $agent, ?string $requestId): void
    {
        abort_unless(Schema::hasTable('audit_logs'), 503, 'financial_permission_audit_unavailable');
        app(AdminAuditServicio::class)->record(
            actor: $actor, action: $action, module: 'financial_permissions', entity: 'user_financial_permission', entityId: $row->id,
            before: $before, after: ['target_user_id' => (int) $target->id, 'permission' => $permission->code, 'product' => $permission->product,
                'is_active' => (bool) $row->is_active, 'revoked_at' => $row->revoked_at?->toIso8601String()],
            reason: $reason, result: 'success', metadata: ['target_user_id' => (int) $target->id, 'permission_id' => (int) $permission->id],
            ipAddress: $ip, userAgent: $agent, requestId: $requestId,
        );
    }
}
