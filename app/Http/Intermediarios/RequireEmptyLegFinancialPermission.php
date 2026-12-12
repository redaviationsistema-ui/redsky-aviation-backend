<?php

namespace App\Http\Intermediarios;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireEmptyLegFinancialPermission
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = (int) ($request->user()?->id ?? 0);
        $allowed = collect(config('empty_legs.financial_admin_user_ids', []))
            ->map(fn ($id) => (int) $id)->filter()->contains($userId);

        abort_unless($userId > 0 && $allowed, 403, 'financial_permission_required');

        return $next($request);
    }
}
