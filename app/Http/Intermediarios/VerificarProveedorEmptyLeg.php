<?php

namespace App\Http\Intermediarios;

use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Allows persisted TEST providers to manage only their isolated Empty Leg catalog. */
class VerificarProveedorEmptyLeg
{
    public function __construct(
        private readonly EmptyLegTestAuthorization $testAuthorization,
        private readonly VerificarProveedorAprobado $liveApproval,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $provider = $user?->provider ?: $user?->ownedProvider;
        if ($provider && $this->testAuthorization->providerHasTestClassification((int) $provider->id)) {
            abort_unless($this->testAuthorization->providerAuthorized((int) $provider->id), 404,
                'EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED');

            return $next($request);
        }

        return $this->liveApproval->handle($request, $next);
    }
}
