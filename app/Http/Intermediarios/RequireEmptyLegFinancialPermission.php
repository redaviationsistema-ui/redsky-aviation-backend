<?php

namespace App\Http\Intermediarios;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireEmptyLegFinancialPermission
{
    public function __construct(private readonly RequirePersistedFinancialPermission $permissionMiddleware) {}

    public function handle(Request $request, Closure $next, string $permission = ''): Response
    {
        abort_if($permission === '', 500, 'empty_leg_financial_permission_not_configured');
        return $this->permissionMiddleware->handle($request, $next, $permission);
    }
}
