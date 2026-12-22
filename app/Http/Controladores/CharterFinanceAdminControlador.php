<?php

namespace App\Http\Controladores;

use App\Modelos\CharterRefund;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Servicios\Pagos\CharterFinancialSummaryService;
use App\Servicios\Pagos\CharterRefundService;
use App\Servicios\Pagos\CharterReconciliationService;
use App\Servicios\Pagos\CharterManualRefundService;
use App\Servicios\Administracion\AdminAuditServicio;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class CharterFinanceAdminControlador extends ControladorBase
{
    /** Aggregates the complete filtered reservation set; dates mean reservation creation dates. */
    public function indicators(Request $request, CharterFinancialSummaryService $summaries)
    {
        $filters = $this->validatedFinanceFilters($request);
        $filters['_reference_receipt_ids'] = $this->receiptIdsForReference($filters['reference'] ?? null);
        $totals = []; $counts = ['reservations' => 0, 'unknown_financial_amounts' => 0, 'processing_operations' => 0,
            'open_exceptions' => 0, 'signed_contracts' => 0, 'pending_contracts' => 0, 'manual_transactions' => 0, 'stripe_transactions' => 0];
        $this->reservationsQuery($filters)->chunkById(100, function ($batch) use ($summaries, $filters, &$totals, &$counts) {
            foreach ($summaries->summarizeMany($batch) as $id => $summary) {
                if (! $this->matchesSummaryFilters($summary, $filters)) continue;
                $counts['reservations']++;
                $counts['processing_operations'] += (int) $summary['totals']['processing_operations_count'];
                $counts['open_exceptions'] += count(array_filter($summary['exceptions'], fn ($exception) => $exception['status'] === 'open'));
                if (in_array($summary['contractual_status'], ['signed', 'signed_pdf_pending'], true)) $counts['signed_contracts']++;
                elseif ($summary['contractual_status'] === 'signature_pending') $counts['pending_contracts']++;
                foreach ($summary['transactions'] as $transaction) {
                    if ($transaction['provider'] === 'manual') $counts['manual_transactions']++;
                    if ($transaction['provider'] === 'stripe') $counts['stripe_transactions']++;
                }
                $currency = $summary['obligation']['currency'];
                $financialAmountUnknown = ! $currency || $summary['obligation']['amount_minor'] === null
                    || $summary['totals']['confirmed_collected_minor'] === null;
                if ($financialAmountUnknown) $counts['unknown_financial_amounts']++;
                $currencies = array_unique([...($currency ? [$currency] : []), ...array_keys($summary['totals_by_currency'])]);
                foreach ($currencies as $code) {
                    if (! empty($filters['currency']) && $code !== strtoupper($filters['currency'])) continue;
                    $totals[$code] ??= ['contracted_minor' => 0, 'collected_minor' => 0, 'refunded_minor' => 0,
                        'net_minor' => 0, 'contractual_balance_due_minor' => 0, 'reconciliation_pending_minor' => 0,
                        'overpaid_minor' => 0, 'unknown_fields' => []];
                    $values = [
                        'contracted_minor' => $code === $currency ? $summary['obligation']['amount_minor'] : ($currency ? 0 : null),
                        'collected_minor' => $code === $currency ? $summary['totals']['confirmed_collected_minor'] : ($summary['totals_by_currency'][$code]['confirmed_collected_minor'] ?? 0),
                        'refunded_minor' => $code === $currency ? $summary['totals']['confirmed_refunded_minor'] : ($summary['totals_by_currency'][$code]['confirmed_refunded_minor'] ?? 0),
                        'net_minor' => $code === $currency ? $summary['totals']['net_received_minor'] : ($summary['totals_by_currency'][$code]['net_received_minor'] ?? 0),
                        'contractual_balance_due_minor' => $code === $currency ? $summary['totals']['contractual_balance_due_minor'] : ($currency ? 0 : null),
                        'reconciliation_pending_minor' => $code === $currency ? $summary['totals']['reconciliation_pending_minor'] : ($summary['totals_by_currency'][$code]['reconciliation_pending_minor'] ?? 0),
                        'overpaid_minor' => $code === $currency ? $summary['totals']['overpaid_minor'] : ($currency ? 0 : null),
                    ];
                    foreach ($values as $field => $value) {
                        if ($value === null) { $totals[$code]['unknown_fields'][$field] = true; continue; }
                        $totals[$code][$field] += (int) $value;
                    }
                }
            }
        });
        foreach ($totals as &$currencyTotals) {
            foreach (array_keys($currencyTotals['unknown_fields']) as $field) $currencyTotals[$field] = null;
            unset($currencyTotals['unknown_fields']);
        }
        unset($currencyTotals);
        ksort($totals);
        return response()->json(['success' => true,
            'filter_semantics' => ['from' => 'reservation.created_at inclusive', 'to' => 'reservation.created_at inclusive', 'currency' => 'verified commercial snapshot currency; no conversion'],
            'metric_semantics' => ['contracted_minor' => 'verified commercial snapshot total for filtered reservations',
                'collected_minor' => 'confirmed identity-deduplicated captured payments',
                'refunded_minor' => 'completed refund amount; Stripe evidence or administrator-attested manual evidence, which is not bank reconciliation',
                'net_minor' => 'confirmed collection minus completed refunds',
                'contractual_balance_due_minor' => 'verified obligation minus net collection; never equals new-charge authorization',
                'reconciliation_pending_minor' => 'known amounts awaiting financial reconciliation; null when amount or currency is ambiguous'],
            'currency_totals' => $totals, 'counts' => $counts]);
    }

    /** Server-side filtered/paginated identity-deduplicated financial movements. */
    public function transactions(Request $request, CharterFinancialSummaryService $summaries)
    {
        $filters = $this->validatedFinanceFilters($request);
        $filters['_reference_receipt_ids'] = $this->receiptIdsForReference($filters['reference'] ?? null);
        // Transaction date filters apply to the movement itself, not reservation creation.
        $reservationFilters = $filters;
        unset($reservationFilters['from'], $reservationFilters['to'], $reservationFilters['reference'], $reservationFilters['currency']);
        $summaryFilters = $filters;
        unset($summaryFilters['currency']);
        $rows = collect();
        $this->reservationsQuery($reservationFilters)->chunkById(100, function ($batch) use ($summaries, $filters, $summaryFilters, &$rows) {
            $byId = $summaries->summarizeMany($batch);
            foreach ($batch as $reservation) {
                $summary = $byId[$reservation->id] ?? null;
                if (! $summary || ! $this->matchesSummaryFilters($summary, $summaryFilters)) continue;
                foreach ($summary['transactions'] as $transaction) {
                    $row = ['id' => $reservation->id.':'.($transaction['transaction_id'] ?? $transaction['operation_id'] ?? 'unknown'),
                        'transaction_id' => $transaction['transaction_id'], 'reference' => $transaction['reference'], 'payment_id' => $transaction['payment_id'],
                        'operation_id' => $transaction['operation_id'], 'reservation_id' => (int) $reservation->id,
                        'reservation_code' => $reservation->reservation_code, 'client_id' => (int) $reservation->client_id,
                        'client_name' => $reservation->client?->name, 'client_email' => $reservation->client?->email,
                        'method' => $transaction['method'], 'provider' => $transaction['provider'], 'source' => $transaction['source'],
                        'amount_minor' => $transaction['amount_minor'], 'currency' => $transaction['currency'], 'status' => $transaction['status'],
                        'financial_status' => $summary['financial_status'],
                        'created_at' => $transaction['created_at'], 'confirmed_at' => $transaction['confirmed_at'],
                        'refund' => $transaction['refund'], 'reconciliation_status' => $this->transactionReconciliationStatus($transaction, $summary),
                        'exception_ids' => $transaction['related_exception_ids'] ?? [], 'exception_codes' => $transaction['exception_codes'] ?? [],
                        'contract_status' => $summary['contractual_status'], 'operational_status' => $summary['operational_status']];
                    if (! empty($filters['method']) && $row['method'] !== $filters['method']) continue;
                    if (! empty($filters['provider']) && $row['provider'] !== $filters['provider']) continue;
                    if (! empty($filters['currency']) && strtoupper((string) $row['currency']) !== strtoupper($filters['currency'])) continue;
                    if (! $this->transactionMatchesReference($row, $filters)) continue;
                    if (! empty($filters['reconciliation_status']) && $row['reconciliation_status'] !== $filters['reconciliation_status']) continue;
                    if (! empty($filters['from']) && substr((string) $row['created_at'], 0, 10) < $filters['from']) continue;
                    if (! empty($filters['to']) && substr((string) $row['created_at'], 0, 10) > $filters['to']) continue;
                    if (! empty($filters['search']) && ! str_contains(mb_strtolower(json_encode([$row['transaction_id'], $row['reference'], $row['reservation_code'], $row['client_name'], $row['client_email']]) ?: ''), mb_strtolower($filters['search']))) continue;
                    $rows->push($row);
                }
            }
        });
        $sort = $filters['sort_by'] ?? 'created_at'; $direction = $filters['sort_direction'] ?? 'desc';
        $rows = $direction === 'asc' ? $rows->sortBy($sort) : $rows->sortByDesc($sort);
        $page = (int) ($filters['page'] ?? 1); $perPage = (int) ($filters['per_page'] ?? 25);
        $paginator = new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page,
            ['path' => $request->url(), 'query' => $request->query()]);
        return response()->json(['success' => true, 'filter_semantics' => ['from' => 'transaction.created_at inclusive', 'to' => 'transaction.created_at inclusive'], 'transactions' => $paginator]);
    }

    private function validatedFinanceFilters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:120'], 'currency' => ['nullable', 'string', 'size:3'],
            'client_id' => ['nullable', 'integer', 'min:1'], 'reservation_id' => ['nullable', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:200'], 'method' => ['nullable', 'string', 'max:40'],
            'provider' => ['nullable', 'in:stripe,manual'], 'financial_status' => ['nullable', 'string', 'max:40'],
            'contract_status' => ['nullable', 'string', 'max:40'], 'operational_status' => ['nullable', 'string', 'max:40'],
            'reconciliation_status' => ['nullable', 'in:open,review,clear'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'sort_by' => ['nullable', 'in:created_at,reservation_code,status,amount_minor'], 'sort_direction' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    private function reservationsQuery(array $filters)
    {
        $query = Reserva::query()->with([
            'client:id,name,email', 'flightRequest:id,status,origin,destination',
            'contract:id,reservation_id,status,docusign_status,completed_at,signed_at,signed_pdf_path,contract_pdf_path,terms_snapshot',
        ]);
        $query->where('is_test', false);
        if (! empty($filters['reservation_id'])) $query->whereKey($filters['reservation_id']);
        if (! empty($filters['client_id'])) $query->where('client_id', $filters['client_id']);
        if (! empty($filters['operational_status'])) $query->where(fn ($q) => $q->where('status', $filters['operational_status'])
            ->orWhereHas('flightRequest', fn ($flight) => $flight->where('status', $filters['operational_status'])));
        if (! empty($filters['from'])) $query->whereDate('created_at', '>=', $filters['from']);
        if (! empty($filters['to'])) $query->whereDate('created_at', '<=', $filters['to']);
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('reservation_code', 'like', $term)
                ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $term)->orWhere('email', 'like', $term))
                ->orWhereHas('payments', fn ($p) => $p->where('transaction_reference', 'like', $term)->orWhere('stripe_payment_intent_id', 'like', $term)->orWhere('stripe_checkout_session_id', 'like', $term)));
        }
        return $query;
    }

    private function matchesSummaryFilters(array $summary, array $filters): bool
    {
        if (! empty($filters['currency']) && strtoupper((string) $summary['obligation']['currency']) !== strtoupper($filters['currency'])) return false;
        if (! empty($filters['financial_status']) && $summary['financial_status'] !== $filters['financial_status']) return false;
        if (! empty($filters['contract_status']) && $summary['contractual_status'] !== $filters['contract_status']) return false;
        if (! empty($filters['provider']) && ! collect($summary['transactions'])->contains(fn ($transaction) => $transaction['provider'] === $filters['provider'])) return false;
        if (! empty($filters['method']) && ! collect($summary['transactions'])->contains(fn ($transaction) => $transaction['method'] === $filters['method'])) return false;
        if (! empty($filters['reference']) && ! collect($summary['transactions'])->contains(fn ($transaction) => $this->transactionMatchesReference($transaction, $filters))) return false;
        if (! empty($filters['reconciliation_status'])) {
            $hasOpen = count(array_filter($summary['exceptions'], fn ($exception) => $exception['status'] === 'open')) > 0;
            if ($filters['reconciliation_status'] === 'open' && ! $hasOpen) return false;
            if ($filters['reconciliation_status'] === 'review' && ! $summary['reconciliation_required']) return false;
            if ($filters['reconciliation_status'] === 'clear' && $summary['reconciliation_required']) return false;
        }
        return true;
    }

    private function transactionReconciliationStatus(array $transaction, array $summary): string
    {
        $openIds = array_column(array_filter($summary['exceptions'], fn ($exception) => $exception['status'] === 'open'), 'id');
        if (array_intersect($transaction['related_exception_ids'] ?? [], $openIds)) return 'open';
        return $summary['reconciliation_required'] ? 'review' : 'clear';
    }

    private function transactionMatchesReference(array $transaction, array $filters): bool
    {
        if (empty($filters['reference'])) return true;
        $reference = mb_strtolower(trim((string) ($filters['reference'] ?? '')));
        if (str_contains(mb_strtolower((string) ($transaction['reference'] ?? '')), $reference)) return true;
        if (preg_match('/^manual-receipt:(\d+)$/', (string) ($transaction['reference'] ?? ''), $matches) !== 1) return false;
        return in_array((int) $matches[1], $filters['_reference_receipt_ids'] ?? [], true);
    }

    /** Exact lookup of a private manual bank reference through its HMAC; never decrypts or returns it. */
    private function receiptIdsForReference(?string $reference): array
    {
        $reference = trim((string) $reference);
        if ($reference === '') return [];
        $hmacKey = (string) config('app.key');
        $identities = DB::table('charter_manual_payment_receipts')->select(['method', 'institution'])->distinct()->get();
        $hashes = $identities->map(fn ($row) => hash_hmac('sha256', strtolower((string) $row->method).'|'.mb_strtolower((string) $row->institution).'|'.mb_strtolower($reference), $hmacKey))->unique()->values();
        if ($hashes->isEmpty()) return [];
        return DB::table('charter_manual_payment_receipts')->whereIn('reference_hash', $hashes)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function index(Request $request, CharterFinancialSummaryService $summaries)
    {
        $filters = $this->validatedFinanceFilters($request);
        $filters['_reference_receipt_ids'] = $this->receiptIdsForReference($filters['reference'] ?? null);
        $rows = collect();
        $this->reservationsQuery($filters)->chunkById(100, function ($batch) use ($summaries, $filters, &$rows) {
            $summariesById = $summaries->summarizeMany($batch);
            foreach ($batch as $reservation) {
                $summary = $summariesById[$reservation->id] ?? null;
                if (! $summary || ! $this->matchesSummaryFilters($summary, $filters)) continue;
                $rows->push(['reservation' => ['id' => $reservation->id, 'code' => $reservation->reservation_code,
                    'client_name' => $reservation->client?->name, 'client_email' => $reservation->client?->email,
                    'status' => $reservation->status, 'created_at' => $reservation->created_at?->toIso8601String()],
                    'financial_summary' => $summary]);
            }
        });
        $sortBy = $filters['sort_by'] ?? 'created_at'; $direction = $filters['sort_direction'] ?? 'desc';
        $sortPath = $sortBy === 'amount_minor' ? 'financial_summary.obligation.amount_minor' : 'reservation.'.$sortBy;
        $rows = $direction === 'asc' ? $rows->sortBy(fn ($row) => data_get($row, $sortPath))
            : $rows->sortByDesc(fn ($row) => data_get($row, $sortPath));
        $page = (int) ($filters['page'] ?? 1); $perPage = (int) ($filters['per_page'] ?? 25);
        $paginator = new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page,
            ['path' => $request->url(), 'query' => $request->query()]);
        return response()->json(['success' => true, 'reservations' => $paginator]);
    }

    public function summary(Reserva $reservation, CharterFinancialSummaryService $summaries)
    {
        abort_if($reservation->is_test, 404, 'charter_test_reservation_not_in_production_report');
        $reservation->load(['client', 'flightRequest', 'contract', 'aircraft']);
        return response()->json(['success' => true, 'reservation' => [
            'id' => $reservation->id, 'code' => $reservation->reservation_code, 'status' => $reservation->status,
            'client' => $reservation->client ? ['id' => $reservation->client->id, 'name' => $reservation->client->name, 'email' => $reservation->client->email] : null,
            'route' => $reservation->flightRequest
                ? (string) $reservation->flightRequest->origin.' → '.(string) $reservation->flightRequest->destination : null,
            'aircraft' => $reservation->aircraft?->registration,
            'contract' => $reservation->contract ? ['id' => (int) $reservation->contract->id,
                'code' => $reservation->contract->contract_code,
                'status' => $reservation->contract->docusign_status ?: $reservation->contract->status,
                'signed_at' => $reservation->contract->signed_at?->toIso8601String(),
                'pdf_available' => filled($reservation->contract->signed_pdf_path) || filled($reservation->contract->contract_pdf_path)] : null,
        ], 'financial_summary' => $summaries->summarize($reservation)]);
    }

    public function refunds(Request $request)
    {
        $query = CharterRefund::query()->where(fn ($scope) => $scope->whereNull('stripe_mode')->orWhere('stripe_mode', '!=', 'test'))
            ->with(['payment:id,transaction_reference,stripe_payment_intent_id', 'requester:id,name'])->latest('id');
        if ($request->filled('reservation_id')) $query->where('reservation_id', (int) $request->input('reservation_id'));
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        $page = $query->paginate(min(100, max(1, (int) $request->input('per_page', 25))));
        $page->through(fn (CharterRefund $refund) => $this->serializeRefund($refund));
        return response()->json(['success' => true, 'refunds' => $page]);
    }

    public function contractPdf(Reserva $reservation)
    {
        abort_if($reservation->is_test, 404, 'charter_test_contract_not_available_in_production');
        $contract = $reservation->contract;
        abort_unless($contract, 404, 'charter_contract_not_found');
        $path = filled($contract->signed_pdf_path) ? $contract->signed_pdf_path : $contract->contract_pdf_path;
        $pdfDisk = null;
        foreach (['charter_private', 'local', 'private'] as $candidateDisk) {
            if (filled($path) && Storage::disk($candidateDisk)->exists($path)) { $pdfDisk = $candidateDisk; break; }
        }
        abort_unless($pdfDisk, 404, 'charter_contract_pdf_unavailable');
        $signed = filled($contract->signed_pdf_path);
        return Storage::disk($pdfDisk)->download($path,
            ($contract->contract_code ?: 'charter-contract-'.$contract->id).($signed ? '-signed' : '').'.pdf',
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function requestRefund(Request $request, Pago $payment, CharterRefundService $service)
    {
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:8', 'max:500']]);
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 8 || strlen($key) > 200) throw ValidationException::withMessages(['Idempotency-Key' => 'Se requiere una clave idempotente válida.']);
        $refund = $service->request($payment, (int) $request->user()->id, (int) $data['amount_minor'], $data['reason'], $key);
        return response()->json(['success' => true, 'refund' => $this->serializeRefund($refund)], $refund->status === 'processing' ? 202 : 200);
    }

    public function requestManualRefund(Request $request, Pago $payment, CharterManualRefundService $service)
    {
        abort_if($payment->reservation?->is_test, 409, 'charter_test_manual_refund_forbidden');
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:8', 'max:500'],
            'reference' => ['required', 'string', 'min:4', 'max:200'],
            'evidence' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) config('charter_payments.evidence_max_kb', 10240)],
        ]);
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 8 || strlen($key) > 200) throw ValidationException::withMessages(['Idempotency-Key' => 'Se requiere una clave idempotente válida.']);
        $refund = $service->refund($payment, (int) $request->user()->id, (int) $data['amount_minor'],
            trim($data['reason']), trim($data['reference']), $key, $request->file('evidence'));
        return response()->json(['success' => true, 'refund' => $this->serializeRefund($refund)]);
    }

    public function refundEvidence(CharterRefund $refund)
    {
        $diskName = in_array($refund->evidence_disk, ['charter_private', 'private'], true) ? $refund->evidence_disk : '';
        abort_unless($refund->provider === 'manual' && $diskName !== ''
            && $refund->evidence_path && Storage::disk($diskName)->exists($refund->evidence_path), 404);
        return Storage::disk($diskName)->download($refund->evidence_path, 'charter-manual-refund-evidence-'.$refund->id,
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function serializeRefund(CharterRefund $refund): array
    {
        $reference = (string) ($refund->manual_reference_encrypted ?? '');
        return ['id' => (int) $refund->id, 'payment_id' => (int) $refund->payment_id,
            'reservation_id' => (int) $refund->reservation_id, 'requested_by' => (int) $refund->requested_by,
            'requester' => $refund->requester ? ['id' => (int) $refund->requester->id, 'name' => $refund->requester->name] : null,
            'provider' => (string) $refund->provider, 'amount_minor' => (int) $refund->amount_minor,
            'currency' => (string) $refund->currency, 'status' => (string) $refund->status,
            'confirmation_basis' => $refund->provider === 'manual'
                ? 'administrator_reviewed_evidence_not_bank_reconciled' : 'stripe_verified_provider_response',
            'reason' => (string) $refund->reason, 'stripe_refund_id' => $refund->stripe_refund_id,
            'manual_reference_last4' => $reference !== '' ? mb_substr($reference, -4) : null,
            'evidence_available' => in_array($refund->evidence_disk, ['charter_private', 'private'], true) && filled($refund->evidence_path),
            'evidence_sha256' => $refund->evidence_sha256,
            'confirmed_at' => $refund->confirmed_at?->toIso8601String(), 'created_at' => $refund->created_at?->toIso8601String()];
    }

    public function resolveException(Request $request, int $exception, CharterReconciliationService $service)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:12', 'max:1000']]);
        return response()->json(['success' => true, ...$service->resolveStripeException(
            $exception, $request->user(), trim($data['reason']))]);
    }

    public function audit(Request $request, AdminAuditServicio $audit)
    {
        $filters = $request->validate([
            'reservation_id' => ['nullable', 'integer', 'min:1'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $audit->query([
            'module' => 'reservation_payments',
            'entity_id' => $filters['reservation_id'] ?? $filters['payment_id'] ?? null,
            'date_from' => $filters['from'] ?? null, 'date_to' => $filters['to'] ?? null,
            'per_page' => $filters['per_page'] ?? 25,
        ]);
        return response()->json(['success' => true, 'audit' => $page]);
    }
}
