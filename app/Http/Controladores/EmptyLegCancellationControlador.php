<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegCancellationCase;
use App\Modelos\EmptyLegRefundPolicy;
use App\Servicios\EmptyLegs\EmptyLegCancellationService;
use App\Servicios\EmptyLegs\EmptyLegRefundPolicyRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class EmptyLegCancellationControlador extends ControladorBase
{
    public function __construct(
        private readonly EmptyLegCancellationService $cancellations,
        private readonly EmptyLegRefundPolicyRegistry $policies,
    ) {}

    public function clientShow(Request $request, int $booking): JsonResponse
    {
        $case = EmptyLegCancellationCase::query()->with($this->relations())
            ->where('booking_id', $booking)->whereHas('booking', fn ($q) => $q->where('client_id', $request->user()->id))
            ->firstOrFail();

        return $this->ok(['cancellation' => $this->dto($case, includeHistory: true)]);
    }

    public function clientRequest(Request $request, int $booking): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $key = trim((string) $request->header('Idempotency-Key', ''));
        abort_unless(mb_strlen($key) >= 8 && mb_strlen($key) <= 255, 422, 'valid_idempotency_key_required');
        $case = $this->cancellations->request((int) $request->user()->id, $booking, trim($data['reason']), $key);

        return $this->ok(['cancellation' => $this->dto($case, includeHistory: true)], 201);
    }

    public function providerShow(Request $request, int $booking): JsonResponse
    {
        $providerId = (int) $this->resolvedProviderIdOrAbort($request, 403);
        $case = EmptyLegCancellationCase::query()->with($this->relations())
            ->whereHas('booking.publication.emptyLeg', fn ($q) => $q->where('provider_id', $providerId))
            ->whereHas('booking', function ($q) use ($providerId) {
                $q->whereHas('publication.emptyLeg', fn ($leg) => $leg->where('provider_id', $providerId));
            })->where('booking_id', $booking)->firstOrFail();
        abort_unless(app(\App\Servicios\EmptyLegs\EmptyLegTestAuthorization::class)
            ->providerCanAccessScope($providerId, $case->financial_scope === 'test'), 404);

        return $this->ok(['cancellation' => $this->dto($case, includeHistory: false, providerView: true)]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'financial_scope' => ['required', Rule::in(['test', 'live'])],
            'status' => ['sometimes', Rule::in(['cancellation_requested', 'pending_policy', 'pending_approval', 'refund_approved', 'refund_processing', 'refund_completed', 'cancelled', 'review_required', 'declined'])],
            'provider_id' => ['sometimes', 'integer', 'min:1'], 'booking_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = EmptyLegCancellationCase::query()->with($this->relations())->where('financial_scope', $filters['financial_scope'])
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['booking_id']), fn ($q) => $q->where('booking_id', $filters['booking_id']))
            ->when(isset($filters['provider_id']), fn ($q) => $q->whereHas('booking.publication.emptyLeg', fn ($leg) => $leg->where('provider_id', $filters['provider_id'])));
        $cases = $query->latest('id')->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
        $cases->through(fn (EmptyLegCancellationCase $case) => $this->dto($case, includeHistory: true));

        return $this->ok(['cancellations' => $cases, 'filters' => $filters]);
    }

    public function adminShow(int $case): JsonResponse
    {
        $record = EmptyLegCancellationCase::query()->with($this->relations())->findOrFail($case);

        return $this->ok(['cancellation' => $this->dto($record, includeHistory: true)]);
    }

    public function applyPolicy(Request $request, int $case): JsonResponse
    {
        return $this->ok(['cancellation' => $this->dto($this->cancellations->applyActivePolicy($case, (int) $request->user()->id), true)]);
    }

    public function authorize(Request $request, int $case): JsonResponse
    {
        $data = $request->validate(['authorization_reference' => ['required', 'string', 'min:8', 'max:160']]);
        $record = $this->cancellations->authorizeAndProcess($case, (int) $request->user()->id, $data['authorization_reference']);

        return $this->ok(['cancellation' => $this->dto($record, includeHistory: true)], 202);
    }

    public function decline(Request $request, int $case): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);

        return $this->ok(['cancellation' => $this->dto($this->cancellations->decline($case, (int) $request->user()->id, trim($data['reason'])), true)]);
    }

    public function policies(): JsonResponse
    {
        return $this->ok(['policies' => EmptyLegRefundPolicy::query()->latest('id')->limit(100)->get()->map(fn ($policy) => $this->policyDto($policy))]);
    }

    public function createPolicy(Request $request): JsonResponse
    {
        $policy = $this->policies->createDraft($request->all(), (int) $request->user()->id);
        $this->auditPolicy($request, 'created', $policy);

        return $this->ok(['policy' => $this->policyDto($policy)], 201);
    }

    public function submitPolicy(Request $request, int $policy): JsonResponse
    {
        $record = $this->policies->submit(EmptyLegRefundPolicy::query()->findOrFail($policy));
        $this->auditPolicy($request, 'submitted', $record);

        return $this->ok(['policy' => $this->policyDto($record)]);
    }

    public function approvePolicy(Request $request, int $policy): JsonResponse
    {
        $data = $request->validate(['approval_reference' => ['required', 'string', 'min:8', 'max:160']]);
        $record = $this->policies->approve(EmptyLegRefundPolicy::query()->findOrFail($policy), (int) $request->user()->id, $data['approval_reference']);
        $this->auditPolicy($request, 'approved', $record);

        return $this->ok(['policy' => $this->policyDto($record)]);
    }

    public function activatePolicy(Request $request, int $policy): JsonResponse
    {
        $record = $this->policies->activate(EmptyLegRefundPolicy::query()->findOrFail($policy));
        $this->auditPolicy($request, 'activated', $record);

        return $this->ok(['policy' => $this->policyDto($record)]);
    }

    public function retirePolicy(Request $request, int $policy): JsonResponse
    {
        $record = $this->policies->retire(EmptyLegRefundPolicy::query()->findOrFail($policy));
        $this->auditPolicy($request, 'retired', $record);

        return $this->ok(['policy' => $this->policyDto($record)]);
    }

    private function relations(): array
    {
        return ['booking.client', 'booking.publication.emptyLeg.provider', 'contract', 'attempt.refunds', 'policy', 'refund'];
    }

    private function dto(EmptyLegCancellationCase $case, bool $includeHistory = false, bool $providerView = false): array
    {
        $booking = $case->booking;
        $provider = $booking?->publication?->emptyLeg?->provider;
        $out = [
            'id' => (int) $case->id, 'uuid' => $case->uuid, 'booking_id' => (int) $case->booking_id,
            'folio' => $booking?->folio, 'client' => $booking?->client?->name,
            'provider' => $provider?->legal_name ?? $provider?->name,
            'financial_scope' => $case->financial_scope, 'is_test' => $case->financial_scope === 'test',
            'contract_status' => $case->contract?->status,
            'contract_rejection_reason' => $case->contract_rejection_reason,
            'cancellation_reason' => $case->cancellation_reason,
            'status' => $case->status,
            'amount_paid_minor' => $providerView ? null : (int) ($case->attempt?->amount_received_minor ?? 0),
            'proposed_refund_minor' => $providerView ? null : $case->proposed_amount_minor,
            'approved_refund_minor' => $providerView ? null : $case->approved_amount_minor,
            'currency' => $providerView ? null : $case->currency,
            'refund_policy_version' => $case->policy?->version,
            'refund_status' => $case->refund?->status?->value,
            'refund_requested_at' => $case->refund_requested_at?->toIso8601String(),
            'refund_completed_at' => $case->refund_completed_at?->toIso8601String(),
            'requested_by_user_id' => (int) $case->requested_by_user_id,
            'authorized_by_user_id' => $case->authorized_by_user_id ? (int) $case->authorized_by_user_id : null,
            'authorization_reference' => $case->authorization_reference,
            'requested_at' => $case->requested_at?->toIso8601String(),
            'authorized_at' => $case->authorized_at?->toIso8601String(),
            'cancelled_at' => $case->cancelled_at?->toIso8601String(),
            'seat_released_at' => $case->seat_released_at?->toIso8601String(),
            'seat_availability' => $this->seatAvailability($booking),
        ];
        if ($includeHistory) $out['history'] = $this->cancellations->history($case);

        return $out;
    }

    private function seatAvailability($booking): array
    {
        $publication = $booking?->publication;
        if (! $publication) return ['available' => null, 'remaining' => null];
        $now = now('UTC');
        $reserved = $publication->bookings()->where(function ($q) use ($now) {
            $q->where('status', 'confirmed')->orWhere(fn ($held) => $held->where('status', 'held')->where('expires_at', '>', $now));
        })->sum('quantity');
        $remaining = max(0, (int) $publication->offered_seats - (int) $reserved);

        return ['available' => $remaining > 0, 'remaining' => $remaining];
    }

    private function policyDto(EmptyLegRefundPolicy $policy): array
    {
        return [
            'id' => (int) $policy->id, 'version' => $policy->version, 'trigger' => $policy->trigger,
            'refund_percent' => (int) $policy->refund_percent, 'status' => $policy->status,
            'created_by_user_id' => (int) $policy->created_by_user_id,
            'approved_by_user_id' => $policy->approved_by_user_id ? (int) $policy->approved_by_user_id : null,
            'approval_reference' => $policy->approval_reference,
            'submitted_at' => $policy->submitted_at?->toIso8601String(), 'approved_at' => $policy->approved_at?->toIso8601String(),
            'activated_at' => $policy->activated_at?->toIso8601String(), 'retired_at' => $policy->retired_at?->toIso8601String(),
        ];
    }

    private function auditPolicy(Request $request, string $action, EmptyLegRefundPolicy $policy): void
    {
        $this->writeAudit($request, 'empty_leg_refund_policy_'.$action, 'empty_legs_finances', context: [
            'entity' => 'empty_leg_refund_policy', 'entity_id' => (string) $policy->id, 'result' => 'success',
            'metadata' => ['version' => $policy->version, 'status' => $policy->status, 'refund_percent' => (int) $policy->refund_percent],
        ]);
    }
}
