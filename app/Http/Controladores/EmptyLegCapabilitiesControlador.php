<?php

namespace App\Http\Controladores;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmptyLegCapabilitiesControlador extends ControladorBase
{
    public function show(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $allowlisted = collect(config('empty_legs.financial_admin_user_ids', []))
            ->map(fn ($id) => (int) $id)->contains($userId);
        $writesAvailable = $allowlisted
            && ! app()->environment('production')
            && (bool) config('empty_legs.payments_enabled', false);

        return $this->ok(['capabilities' => [
            'can_view_financials' => true,
            'can_request_refunds' => $writesAvailable,
            'can_reconcile_payments' => $writesAvailable,
            'can_reconcile_refunds' => $writesAvailable,
            'can_resolve_exceptions' => $writesAvailable,
            'can_view_charter_exceptions' => true,
        ], 'availability' => [
            'financial_writes' => $writesAvailable ? 'available_by_backend_configuration' : 'disabled_or_not_authorized',
            'production_financial_writes_enabled' => false,
        ]]);
    }
}
