<?php

namespace App\Http\Controladores;

use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\Usuario;
use App\Servicios\Administracion\AdminAuditServicio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Administrative account allowlist for isolated Charter TEST operations. */
class CharterTestPaymentAdminControlador extends ControladorBase
{
    public function index(Request $request)
    {
        $rows = CharterTestPaymentAuthorization::query()->with(['user:id,name,email,role', 'authorizer:id,name', 'revoker:id,name'])
            ->latest('id')->paginate(min(100, max(1, (int) $request->input('per_page', 25))));

        return response()->json(['success' => true, 'authorizations' => $rows->through(fn ($row) => [
            'user_id' => (int) $row->user_id, 'user' => $row->user ? ['name' => $row->user->name, 'email' => $row->user->email, 'role' => $row->user->role] : null,
            'active' => (bool) $row->active, 'reason' => $row->reason,
            'authorized_by' => $row->authorizer?->name, 'authorized_at' => $row->authorized_at?->toIso8601String(),
            'revoked_by' => $row->revoker?->name, 'revoked_at' => $row->revoked_at?->toIso8601String(),
        ])]);
    }

    public function authorizeUser(Request $request, int $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:500']]);
        $target = Usuario::query()->findOrFail($user);
        abort_unless(in_array(strtolower((string) $target->role), ['client', 'cliente'], true), 422, 'charter_test_authorization_requires_client_account');
        $actor = $request->user();
        abort_unless((int) $actor->id !== (int) $target->id, 403, 'charter_test_self_authorization_forbidden');

        [$row, $before] = DB::transaction(function () use ($target, $actor, $data) {
            $row = CharterTestPaymentAuthorization::query()->where('user_id', $target->id)->lockForUpdate()->first();
            $before = $row ? ['active' => (bool) $row->active, 'authorized_by' => $row->authorized_by,
                'revoked_by' => $row->revoked_by, 'authorized_at' => $row->authorized_at?->toIso8601String(),
                'revoked_at' => $row->revoked_at?->toIso8601String()] : null;
            if (! $row) {
                $row = CharterTestPaymentAuthorization::query()->create([
                    'user_id' => $target->id, 'authorized_by' => $actor->id, 'active' => true,
                    'reason' => trim($data['reason']), 'authorized_at' => now(),
                ]);
            } elseif (! $row->active) {
                $row->forceFill(['authorized_by' => $actor->id, 'revoked_by' => null, 'active' => true,
                    'reason' => trim($data['reason']), 'authorized_at' => now(), 'revoked_at' => null])->save();
            }

            return [$row->fresh(), $before];
        }, 3);
        app(AdminAuditServicio::class)->record(actor: $actor, action: $before && ($before['active'] ?? false)
            ? 'charter_test_authorization_reaffirmed' : 'charter_test_account_authorized',
            module: 'reservation_payments', entity: 'charter_test_payment_authorization', entityId: $row->id,
            before: $before, after: ['user_id' => $row->user_id, 'active' => $row->active, 'reason' => $row->reason],
            reason: trim($data['reason']), result: 'authorized', description: trim($data['reason']));

        return response()->json(['success' => true, 'authorization' => [
            'user_id' => (int) $row->user_id, 'active' => (bool) $row->active,
            'authorized_at' => $row->authorized_at?->toIso8601String(),
        ]], $before ? 200 : 201);
    }

    public function revokeUser(Request $request, int $user)
    {
        abort_if(config('financial_environment.environment') === 'demo'
            && $user === (int) config('financial_environment.demo_system_admin_user_id'),
            409, 'charter_demo_system_principal_cannot_be_revoked');
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:500']]);
        $target = Usuario::query()->findOrFail($user);
        $actor = $request->user();
        $row = DB::transaction(function () use ($target, $actor, $data) {
            $row = CharterTestPaymentAuthorization::query()->where('user_id', $target->id)->lockForUpdate()->firstOrFail();
            $before = ['active' => (bool) $row->active, 'authorized_by' => $row->authorized_by,
                'revoked_by' => $row->revoked_by, 'revoked_at' => $row->revoked_at?->toIso8601String()];
            if ($row->active) $row->forceFill(['active' => false, 'revoked_by' => $actor->id,
                'revoked_at' => now(), 'reason' => trim($data['reason'])])->save();
            $row->setAttribute('_audit_before', $before);
            return $row->fresh()->setAttribute('_audit_before', $before);
        }, 3);
        app(AdminAuditServicio::class)->record(actor: $actor, action: $row->active
            ? 'charter_test_authorization_revocation_reaffirmed' : 'charter_test_account_revoked',
            module: 'reservation_payments', entity: 'charter_test_payment_authorization', entityId: $row->id,
            before: $row->getAttribute('_audit_before'), after: ['user_id' => $row->user_id,
                'active' => (bool) $row->active, 'reason' => trim($data['reason'])],
            reason: trim($data['reason']), result: $row->active ? 'already_revoked' : 'revoked', description: trim($data['reason']));

        return response()->json(['success' => true, 'authorization' => [
            'user_id' => (int) $row->user_id, 'active' => (bool) $row->active,
            'revoked_at' => $row->revoked_at?->toIso8601String(),
        ]]);
    }
}
