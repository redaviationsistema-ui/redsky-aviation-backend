<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegTestAccount;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegTestAdministrationService;
use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmptyLegTestAdminControlador extends ControladorBase
{
    public function __construct(private readonly EmptyLegTestAdministrationService $service, private readonly EmptyLegTestAuthorization $authorization) {}

    private function actor(Request $request): Usuario
    {
        $actor = $request->user(); abort_unless($actor instanceof Usuario, 401);
        abort_unless($this->authorization->authorizedAdmin($actor), 403, 'empty_leg_test_admin_forbidden');
        $this->authorization->assertSchemaReady(); return $actor;
    }

    public function accounts(Request $request): JsonResponse { $this->actor($request); return $this->ok(['accounts' => $this->service->accounts()]); }
    public function account(Request $request, int $account): JsonResponse { $this->actor($request); return $this->ok(['account' => $this->service->account($account)]); }
    public function authorizeAccount(Request $request): JsonResponse
    {
        $actor = $this->actor($request); $data = $request->validate(['user_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $user = Usuario::query()->findOrFail($data['user_id']);
        return $this->ok(['account' => $this->service->authorizeAccount($actor, $user, $data['reason'], $request->ip(), $request->userAgent())], 201);
    }
    public function revokeAccount(Request $request, int $account): JsonResponse
    {
        $actor = $this->actor($request); $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        return $this->ok(['account' => $this->service->revokeAccount($actor, EmptyLegTestAccount::query()->findOrFail($account), $data['reason'], $request->ip(), $request->userAgent())]);
    }
    public function providers(Request $request): JsonResponse
    {
        $this->actor($request);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'string', 'max:120'],
            'approval_status' => ['sometimes', 'string', 'max:40'],
        ]);

        return $this->ok(['providers' => $this->service->providers($filters)]);
    }
    public function associateProvider(Request $request): JsonResponse
    {
        $actor = $this->actor($request); $data = $request->validate(['provider_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        return $this->ok(['provider' => $this->service->associateProvider($actor, Proveedor::query()->findOrFail($data['provider_id']), $data['reason'], $request->ip(), $request->userAgent())], 201);
    }
    public function revokeProvider(Request $request, int $provider): JsonResponse
    {
        $actor = $this->actor($request); $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        return $this->ok(['provider' => $this->service->revokeProvider($actor, EmptyLegTestProvider::query()->findOrFail($provider), $data['reason'], $request->ip(), $request->userAgent())]);
    }
    public function audit(Request $request): JsonResponse { $this->actor($request); return $this->ok(['audit' => $this->service->auditHistory()]); }
}
