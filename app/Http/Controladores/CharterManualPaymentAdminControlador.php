<?php

namespace App\Http\Controladores;

use App\Exceptions\CharterManualEvidenceStorageException;
use App\Modelos\CharterManualPaymentReceipt;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Servicios\Pagos\CharterManualPaymentService;
use App\Servicios\Pagos\ReservationPaymentAuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CharterManualPaymentAdminControlador extends ControladorBase
{
    public function capabilities(Request $request)
    {
        $allowedIds = config('charter_payments.financial_admin_user_ids', []);
        $userId = (int) $request->user()->id;
        $canManage = in_array($userId, array_map('intval', $allowedIds), true);
        $canRegister = $this->hasPermission($userId, 'manual_payment');
        $canViewEvidence = $this->hasPermission($userId, 'evidence');
        $canViewContract = $this->hasPermission($userId, 'contract_document');

        return response()->json(['success' => true, 'charter_manual_payments' => [
            'can_confirm' => $canRegister && \App\Servicios\Pagos\CharterPaymentWriteSwitch::enabled(),
            'can_view_evidence' => $canViewEvidence,
        ], 'charter_finance' => [
            'can_view_financial' => $canManage,
            'can_register_manual_payment' => $canRegister && \App\Servicios\Pagos\CharterPaymentWriteSwitch::enabled(),
            'can_create_payment' => \App\Servicios\Pagos\CharterPaymentWriteSwitch::enabled(),
            'can_view_evidence' => $canViewEvidence,
            'can_view_contract_documents' => $canViewContract,
            'can_request_refund' => (bool) config('charter_payments.refunds_enabled')
                && in_array((int) $request->user()->id, array_map('intval', config('charter_payments.refund_user_ids', [])), true),
            'can_request_manual_refund' => (bool) config('charter_payments.manual_refunds_enabled')
                && in_array((int) $request->user()->id, array_map('intval', config('charter_payments.manual_refund_user_ids', [])), true),
            'can_view_refund_evidence' => in_array((int) $request->user()->id, array_map('intval', config('charter_payments.manual_refund_user_ids', [])), true),
            'can_view_refund_evidence' => in_array((int) $request->user()->id, array_map('intval', config('charter_payments.manual_refund_user_ids', [])), true),
            'can_view_refunds' => in_array((int) $request->user()->id, array_map('intval', config('charter_payments.refund_view_user_ids', [])), true),
            'can_view_reconciliation' => in_array((int) $request->user()->id, array_map('intval', config('charter_payments.reconciliation_user_ids', [])), true),
            'can_resolve_exceptions' => (bool) config('charter_payments.reconciliation_enabled')
                && in_array((int) $request->user()->id, array_map('intval', config('charter_payments.reconciliation_user_ids', [])), true),
            'can_view_audit' => in_array((int) $request->user()->id, array_map('intval', config('charter_payments.audit_user_ids', [])), true),
        ]]);
    }

    private function hasPermission(int $userId, string $permission): bool
    {
        $ids = config('charter_payments.'.$permission.'_user_ids', []);
        if ($ids === []) $ids = config('charter_payments.financial_admin_user_ids', []);
        return in_array($userId, array_map('intval', $ids), true);
    }

    public function authorization(Reserva $reservation, ReservationPaymentAuthorizationService $service)
    {
        return response()->json([
            'success' => true,
            'reservation_id' => $reservation->id,
            'authorization' => $service->evaluateForNewOperation($reservation),
        ]);
    }

    public function store(Request $request, Reserva $reservation, CharterManualPaymentService $service)
    {
        if (! \App\Servicios\Pagos\CharterPaymentWriteSwitch::enabled()) return \App\Servicios\Pagos\CharterPaymentWriteSwitch::blockedResponse();
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 8 || strlen($key) > 255) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'Se requiere una clave idempotente de 8 a 255 caracteres.']);
        }
        $data = $request->validate([
            'method' => ['required', 'string', 'max:40'],
            'institution' => ['nullable', 'string', 'max:160'],
            'reference' => ['nullable', 'string', 'max:200'],
            'amount_received' => ['required', 'string', 'max:32'],
            'currency' => ['required', 'string', 'size:3'],
            'received_at' => ['required', 'date'],
            'evidence' => ['nullable', 'file', 'max:'.(int) config('charter_payments.evidence_max_kb', 10240)],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        try {
            $result = $service->register($reservation, (int) $request->user()->id, $data, $key, $request->file('evidence'));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payment' => $e->getMessage()]);
        } catch (CharterManualEvidenceStorageException $e) {
            return response()->json(['success' => false, 'code' => 'evidence_storage_failed', 'message' => $e->getMessage()], 503);
        }

        $receipt = $result['receipt'];
        $payload = [
            'success' => ! isset($result['conflict']), 'outcome' => $result['outcome'],
            'financially_covered' => (bool) ($result['financially_covered'] ?? false),
            'confirmation_basis' => $result['confirmation_basis'] ?? null,
            'idempotent_replay' => (bool) ($result['idempotent'] ?? false),
            'receipt' => $this->serializeReceipt($receipt),
            'payment' => $result['payment'] ? $this->serializePayment($result['payment']) : null,
            'exception' => $receipt->review_code,
        ];
        if (isset($result['conflict'])) $payload['code'] = $result['conflict'];
        $status = isset($result['conflict']) ? 409 : (($result['outcome'] === 'review_required') ? 202 : (($result['idempotent'] ?? false) ? 200 : 201));
        return response()->json($payload, $status);
    }

    public function index(Request $request)
    {
        $query = CharterManualPaymentReceipt::query()->latest('id');
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        if ($request->filled('reservation_id')) $query->where('reservation_id', (int) $request->input('reservation_id'));
        $page = $query->paginate(min(100, max(1, (int) $request->input('per_page', 25))));
        return response()->json(['success' => true, 'receipts' => $page->through(fn ($receipt) => $this->serializeReceipt($receipt))]);
    }

    public function downloadEvidence(CharterManualPaymentReceipt $receipt)
    {
        $diskName = in_array($receipt->evidence_disk, ['charter_private', 'private'], true) ? $receipt->evidence_disk : '';
        abort_unless($diskName !== '' && $receipt->evidence_path, 404);
        abort_unless(Storage::disk($diskName)->exists($receipt->evidence_path), 404);
        return Storage::disk($diskName)->download($receipt->evidence_path, 'charter-payment-evidence-'.$receipt->id.'.'.pathinfo($receipt->evidence_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function serializeReceipt(CharterManualPaymentReceipt $receipt): array
    {
        $reference = (string) ($receipt->reference_encrypted ?? '');
        return [
            'id' => $receipt->id, 'reservation_id' => $receipt->reservation_id,
            'flight_request_id' => $receipt->flight_request_id, 'payment_id' => $receipt->payment_id,
            'created_by' => $receipt->created_by, 'confirmed_by' => $receipt->confirmed_by,
            'method' => $receipt->method, 'institution' => $receipt->institution,
            'reference_last4' => $reference !== '' ? mb_substr($reference, -4) : null, 'amount_minor' => $receipt->amount_minor,
            'currency' => $receipt->currency, 'received_at' => $receipt->received_at?->toIso8601String(),
            'status' => $receipt->status, 'review_code' => $receipt->review_code,
            'evidence_sha256' => $receipt->evidence_sha256,
            'evidence_url' => $receipt->evidence_path ? '/api/v1/admin/manual-charter-payments/'.$receipt->id.'/evidence' : null,
            'notes' => $receipt->notes, 'confirmed_at' => $receipt->confirmed_at?->toIso8601String(),
            'created_at' => $receipt->created_at?->toIso8601String(),
        ];
    }

    private function serializePayment(Pago $payment): array
    {
        return ['id' => $payment->id, 'provider' => $payment->provider, 'status' => $payment->status,
            'amount' => (string) $payment->amount, 'currency' => $payment->currency, 'paid_at' => $payment->paid_at?->toIso8601String()];
    }
}
