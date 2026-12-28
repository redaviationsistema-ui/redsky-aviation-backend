<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractTestAuthorization;
use App\Servicios\EmptyLegs\EmptyLegContractTestAuthorizationService;
use App\Modelos\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmptyLegContractTestAuthorizationAdminControlador extends ControladorBase
{
    public function __construct(private readonly EmptyLegContractTestAuthorizationService $authorizations) {}

    public function show(Request $request, int $booking): JsonResponse
    {
        $row = EmptyLegBooking::query()->with('publication.emptyLeg.aircraft')->findOrFail($booking);
        abort_unless((bool) $row->is_test, 404);

        return $this->ok(['authorization' => $this->present($this->authorizations->show($row))]);
    }

    public function authorize(Request $request, int $booking): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'expires_at' => ['required', 'date', 'after:now', 'before_or_equal:+30 days'],
        ]);
        $actor = $request->user();
        abort_unless($actor instanceof Usuario && $actor->role === Usuario::ROLE_ADMIN && $actor->status === 'active', 403);
        $row = EmptyLegBooking::query()->with('publication.emptyLeg.aircraft')->findOrFail($booking);
        $authorization = $this->authorizations->authorize(
            $row, $actor, $data['reason'], new \DateTimeImmutable($data['expires_at']), $request->ip(), $request->userAgent(),
        );

        return $this->ok(['authorization' => $this->present($authorization)], 201);
    }

    public function revoke(Request $request, int $booking, int $authorization): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        $actor = $request->user();
        abort_unless($actor instanceof Usuario && $actor->role === Usuario::ROLE_ADMIN && $actor->status === 'active', 403);
        $row = EmptyLegContractTestAuthorization::query()->whereKey($authorization)
            ->where('empty_leg_booking_id', $booking)->firstOrFail();

        return $this->ok(['authorization' => $this->present($this->authorizations->revoke(
            $row, $actor, $data['reason'], $request->ip(), $request->userAgent(),
        ))]);
    }

    private function present(?EmptyLegContractTestAuthorization $row): ?array
    {
        if (! $row) return null;

        return [
            'id' => (int) $row->id,
            'booking_id' => (int) $row->empty_leg_booking_id,
            'template_version' => (string) $row->template_version,
            'status' => (string) $row->status,
            'reason' => (string) $row->reason,
            'authorized_at' => $row->authorized_at?->toIso8601String(),
            'expires_at' => $row->expires_at?->toIso8601String(),
            'authorized_by' => $row->authorizedBy?->name,
            'revoked_at' => $row->revoked_at?->toIso8601String(),
            'revoked_by' => $row->revokedBy?->name,
            'revoked_reason' => $row->revoked_reason,
        ];
    }
}
