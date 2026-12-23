<?php

namespace App\Http\Intermediarios;

use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Allows providers with at least one persisted commercial or TEST entitlement. */
class VerificarProveedorEmptyLeg
{
    public function __construct(
        private readonly EmptyLegTestAuthorization $testAuthorization,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $provider = $user?->provider ?: $user?->ownedProvider;
        abort_unless($provider && (
            $this->testAuthorization->providerAuthorized((int) $provider->id)
            || $this->testAuthorization->providerCommerciallyApproved($provider)
        ), 403, 'EMPTY_LEG_PROVIDER_HAS_NO_ALLOWED_SCOPE');

        return $next($request);
    }
}
