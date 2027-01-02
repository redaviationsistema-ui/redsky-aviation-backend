<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterManualPaymentReceipt;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/** Read-only, identity-aware financial view of one Charter reservation. */
class CharterFinancialSummaryService
{
    public function __construct(
        private readonly CommercialSnapshotService $commercialSnapshotService,
        private readonly ReservationPaymentAuthorizationService $authorizationService,
    ) {}

    /** Build authoritative summaries for bounded batches without per-reservation reads. */
    public function summarizeMany(EloquentCollection $reservations): array
    {
        if ($reservations->isEmpty()) return [];
        $reservations->loadMissing(['flightRequest', 'contract']);
        $ids = $reservations->modelKeys();
        $flightIds = $reservations->pluck('flight_request_id')->filter()->unique()->values();
        $payments = Pago::query()->where(function ($query) use ($ids, $flightIds) {
            $query->whereIn('reservation_id', $ids);
            if ($flightIds->isNotEmpty()) $query->orWhere(function ($legacy) use ($flightIds) {
                $legacy->whereNull('reservation_id')->whereIn('flight_request_id', $flightIds);
            });
        })->where(function ($query) {
            $query->whereNull('payment_type')->orWhere('payment_type', 'reservation');
        })->orderBy('id')->get()->groupBy(function ($payment) use ($reservations) {
            if ($payment->reservation_id) return (int) $payment->reservation_id;
            return (int) ($reservations->firstWhere('flight_request_id', $payment->flight_request_id)?->id ?? 0);
        });
        $operations = CharterPaymentOperation::query()->whereIn('reservation_id', $ids)->orderBy('generation')->get()->groupBy('reservation_id');
        $receipts = CharterManualPaymentReceipt::query()->whereIn('reservation_id', $ids)->orderBy('id')->get()->groupBy('reservation_id');
        $exceptions = DB::table('charter_payment_exceptions')->whereIn('reservation_id', $ids)->orderBy('id')->get()->groupBy('reservation_id');
        $paymentIds = $payments->flatten()->pluck('id')->unique()->values();
        $refunds = $paymentIds->isEmpty() ? collect() : \App\Modelos\CharterRefund::query()
            ->whereIn('payment_id', $paymentIds)->get(['id', 'payment_id', 'stripe_refund_id', 'amount_minor', 'status', 'currency'])->groupBy('payment_id');

        $result = [];
        foreach ($reservations as $reservation) {
            $result[(int) $reservation->id] = $this->summarize($reservation, [
                'payments' => $payments->get((int) $reservation->id, collect()),
                'operations' => $operations->get((int) $reservation->id, collect()),
                'receipts' => $receipts->get((int) $reservation->id, collect()),
                'exceptions' => $exceptions->get((int) $reservation->id, collect()),
                'refunds' => $refunds,
            ], false);
        }
        return $result;
    }

    public function summarize(Reserva $reservation, ?array $prefetched = null, bool $includeAuthorization = true): array
    {
        $reservation->loadMissing(['flightRequest', 'contract']);
        $payments = $prefetched['payments'] ?? Pago::query()
            ->where(function ($query) use ($reservation) {
                $query->where('reservation_id', $reservation->id);
                if ($reservation->flight_request_id) {
                    $query->orWhere(function ($legacy) use ($reservation) {
                        $legacy->whereNull('reservation_id')
                            ->where('flight_request_id', $reservation->flight_request_id);
                    });
                }
            })
            ->where(function ($query) {
                $query->whereNull('payment_type')->orWhere('payment_type', 'reservation');
            })->orderBy('id')->get();
        $operations = $prefetched['operations'] ?? CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->orderBy('generation')->get();
        $receipts = $prefetched['receipts'] ?? CharterManualPaymentReceipt::query()->where('reservation_id', $reservation->id)->orderBy('id')->get();
        $exceptions = $prefetched['exceptions'] ?? DB::table('charter_payment_exceptions')->where('reservation_id', $reservation->id)->orderBy('id')->get();
        $refunds = $prefetched['refunds'] ?? collect();
        if (! array_key_exists('refunds', $prefetched ?? [])) {
            $paymentIds = $payments->pluck('id')->unique()->values();
            $refunds = $paymentIds->isEmpty() ? collect() : \App\Modelos\CharterRefund::query()
                ->whereIn('payment_id', $paymentIds)->get(['id', 'payment_id', 'stripe_refund_id', 'amount_minor', 'status', 'currency'])->groupBy('payment_id');
        }

        // TEST operations are simulated Stripe traffic. Keep them visible to the
        // owner for diagnosis, but remove their payments and operations from the
        // commercial totals and processing state entirely.
        $testOperations = $operations->filter(fn ($operation) => $operation->stripe_mode === 'test')->values();
        $testPaymentIds = $testOperations->pluck('payment_id')->filter()->map(fn ($id) => (int) $id)->all();
        $testPayments = $payments->filter(fn ($payment) => $payment->stripe_mode === 'test'
            || in_array((int) $payment->id, $testPaymentIds, true)
            || is_array(data_get($payment->gateway_response, 'stripe_test_result')))->values();
        $testPaymentIds = array_values(array_unique([...$testPaymentIds, ...$testPayments->pluck('id')->map(fn ($id) => (int) $id)->all()]));
        $testSimulations = $testOperations->map(function ($operation) {
            $result = (array) data_get($operation->response_payload, 'test_result', []);
            $completed = $operation->state === 'succeeded'
                && ($result['result'] ?? null) === 'simulated_success'
                && ($result['commercial_settlement'] ?? true) === false;

            return [
                'operation_id' => (int) $operation->id,
                'generation' => (int) $operation->generation,
                'status' => $completed ? 'succeeded' : (in_array($operation->state, ['creating', 'pending', 'uncertain'], true)
                    ? 'processing' : (string) $operation->state),
                'amount_minor' => (int) ($result['amount_received_minor'] ?? $operation->amount_minor),
                'currency' => strtoupper((string) ($result['currency'] ?? $operation->currency)),
                'mode' => 'test',
                'livemode' => false,
                'commercial_settlement' => false,
            ];
        })->values()->all();
        $payments = $payments->reject(fn ($payment) => in_array((int) $payment->id, $testPaymentIds, true))->values();
        $operations = $operations->reject(fn ($operation) => $operation->stripe_mode === 'test')->values();

        [$obligationMinor, $obligationCurrency, $snapshotIssue] = $this->resolveObligation($reservation);
        $contract = $reservation->contract;
        $contractualStatus = $this->contractState($reservation, $snapshotIssue);
        $units = $this->buildIdentityGroups($payments, $operations, $receipts);
        $confirmedByCurrency = [];
        $refundedByCurrency = [];
        $pendingByCurrency = [];
        $transactions = [];
        $ambiguousUnknownAmount = false;
        $confirmedAmountUnknown = false;
        $reconciliationRequired = $snapshotIssue !== null;
        $reconciliationCodes = [];
        if ($snapshotIssue) $reconciliationCodes[] = $snapshotIssue;
        $processingCount = 0;
        $pendingReceiptIds = [];
        $allReceiptIds = $receipts->map(fn ($receipt) => (int) $receipt->id)->all();
        $exceptionPendingByIdentity = [];

        foreach ($units as $unit) {
            $item = $this->classifyUnit($unit, $refunds);
            $transactions[] = $item['transaction'];
            if ($item['reconciliation_required']) {
                $reconciliationRequired = true;
                $reconciliationCodes = [...$reconciliationCodes, ...$item['reconciliation_codes']];
                if ($item['pending_amount_unknown']) {
                    $ambiguousUnknownAmount = true;
                } elseif ($item['pending_amount_minor'] > 0 && $item['currency']) {
                    $pendingByCurrency[$item['currency']] = ($pendingByCurrency[$item['currency']] ?? 0) + $item['pending_amount_minor'];
                }
            }
            if ($item['confirmed_amount_unknown']) $confirmedAmountUnknown = true;
            if ($item['processing']) $processingCount++;
            if ($item['transaction']['source'] === 'manual_receipt' && $item['transaction']['status'] === 'review_required') {
                foreach ($unit['receipts'] as $receipt) $pendingReceiptIds[(int) $receipt->id] = true;
            }
            if ($item['counted']) {
                $currency = $item['currency'];
                $confirmedByCurrency[$currency] = ($confirmedByCurrency[$currency] ?? 0) + $item['confirmed_amount_minor'];
                $refundedByCurrency[$currency] = ($refundedByCurrency[$currency] ?? 0) + $item['refunded_amount_minor'];
            }
        }

        foreach ($exceptions as $exception) {
            $details = is_array($exception->details) ? $exception->details : (json_decode((string) $exception->details, true) ?: []);
            $receiptId = (int) data_get($details, 'receipt_id', 0);
            $stripeId = (string) $exception->stripe_payment_intent_id;
            $represented = $receiptId > 0 && in_array($receiptId, $allReceiptIds, true);
            if (! $represented && $stripeId !== '') {
                foreach ($units as $unit) {
                    if (in_array('pi:'.$stripeId, $unit['identities'], true)) {
                        $represented = true;
                        break;
                    }
                }
            }
            if ($represented) {
                foreach ($units as $unitIndex => $unit) {
                    $matchesException = ($receiptId > 0 && in_array('receipt:'.$receiptId, $unit['identities'], true))
                        || ($stripeId !== '' && in_array('pi:'.$stripeId, $unit['identities'], true));
                    if ($matchesException && isset($transactions[$unitIndex])) {
                        $transactions[$unitIndex]['related_exception_ids'][] = (int) $exception->id;
                        $transactions[$unitIndex]['exception_codes'][] = (string) $exception->code;
                        $transactions[$unitIndex]['related_exception_ids'] = array_values(array_unique($transactions[$unitIndex]['related_exception_ids']));
                        $transactions[$unitIndex]['exception_codes'] = array_values(array_unique($transactions[$unitIndex]['exception_codes']));
                    }
                }
                if ($exception->status === 'open') {
                    $reconciliationRequired = true;
                    $reconciliationCodes[] = (string) $exception->code;
                    if (! ($receiptId > 0 && in_array($receiptId, $allReceiptIds, true))) {
                        $this->recordPendingExceptionAmount($exceptionPendingByIdentity, $stripeId ?: 'exception:'.$exception->id, $exception, $ambiguousUnknownAmount);
                    }
                }
                continue;
            }
            if ($exception->status === 'open') {
                $reconciliationRequired = true;
                $reconciliationCodes[] = (string) $exception->code;
                $this->recordPendingExceptionAmount($exceptionPendingByIdentity, $stripeId ?: 'exception:'.$exception->id, $exception, $ambiguousUnknownAmount);
            }
        }

        foreach ($exceptionPendingByIdentity as [$currency, $minor]) {
            $pendingByCurrency[$currency] = ($pendingByCurrency[$currency] ?? 0) + $minor;
        }

        foreach ($receipts as $receipt) {
            if ($receipt->status !== 'review_required' || isset($pendingReceiptIds[(int) $receipt->id])) continue;
            $reconciliationRequired = true;
            $reconciliationCodes[] = (string) ($receipt->review_code ?: 'manual_receipt_requires_review');
            $currency = $this->currency($receipt->currency);
            $minor = $this->integerMinor($receipt->amount_minor);
            if ($currency && $minor !== null) {
                $pendingByCurrency[$currency] = ($pendingByCurrency[$currency] ?? 0) + $minor;
            } else {
                $ambiguousUnknownAmount = true;
            }
        }

        $confirmedMinor = $obligationCurrency && ! $confirmedAmountUnknown ? ($confirmedByCurrency[$obligationCurrency] ?? 0) : null;
        $refundedMinor = $obligationCurrency && ! $confirmedAmountUnknown ? ($refundedByCurrency[$obligationCurrency] ?? 0) : null;
        $netMinor = $confirmedMinor !== null && $refundedMinor !== null ? $confirmedMinor - $refundedMinor : null;
        $offCurrency = count(array_diff(array_unique([...array_keys($confirmedByCurrency), ...array_keys($refundedByCurrency), ...array_keys($pendingByCurrency)]), [$obligationCurrency])) > 0;
        if ($offCurrency) {
            $reconciliationRequired = true;
            $reconciliationCodes[] = 'payment_currency_differs_from_contract';
        }

        $overpaidMinor = $obligationMinor !== null && $netMinor !== null ? max(0, $netMinor - $obligationMinor) : null;
        if (($overpaidMinor ?? 0) > 0) {
            $reconciliationRequired = true;
            $reconciliationCodes[] = 'confirmed_amount_exceeds_contract';
        }
        $balanceKnown = $obligationMinor !== null && $netMinor !== null && ! $ambiguousUnknownAmount;
        $balanceDueMinor = $balanceKnown ? max(0, $obligationMinor - $netMinor) : null;
        $reconciliationPendingMinor = $ambiguousUnknownAmount || $obligationCurrency === null
            ? null
            : ($pendingByCurrency[$obligationCurrency] ?? 0);

        $obligationCovered = $obligationMinor === null || $netMinor === null
            ? null
            : $netMinor >= $obligationMinor;
        $refundState = $this->refundState($confirmedMinor, $refundedMinor, $transactions, $exceptions);
        $financialStatus = $this->financialState(
            $reconciliationRequired,
            $refundState,
            $processingCount,
            $confirmedMinor,
            $obligationMinor,
            $netMinor,
        );
        $authorization = null;
        if ($includeAuthorization) {
            $authorizationResult = $this->authorizationService->evaluateForNewOperation($reservation);
            $authorization = [
                'authorized' => (bool) $authorizationResult['authorized'],
                'can_pay' => (bool) $authorizationResult['can_pay'],
                'payment_status' => $authorizationResult['payment_status'],
                'blocking_reasons' => $authorizationResult['blocking_reasons'],
                'request_status' => $authorizationResult['request_status'],
                'reservation_status' => $authorizationResult['reservation_status'],
                'contract_status' => $authorizationResult['contract_status'],
            ];
        }

        return [
            'schema_version' => 1,
            'reservation_id' => (int) $reservation->id,
            'obligation' => [
                'available' => $obligationMinor !== null,
                'amount_minor' => $obligationMinor,
                'amount' => $obligationMinor === null ? null : $this->formatMinor($obligationMinor),
                'currency' => $obligationCurrency,
                'source' => $obligationMinor === null ? null : 'verified_commercial_snapshot',
                'issue' => $snapshotIssue,
            ],
            'totals' => [
                'confirmed_collected_minor' => $confirmedMinor,
                'confirmed_collected' => $confirmedMinor === null ? null : $this->formatMinor($confirmedMinor),
                'confirmed_refunded_minor' => $refundedMinor,
                'confirmed_refunded' => $refundedMinor === null ? null : $this->formatMinor($refundedMinor),
                'net_received_minor' => $netMinor,
                'net_received' => $netMinor === null ? null : $this->formatMinor($netMinor),
                'contractual_balance_due_minor' => $balanceDueMinor,
                'contractual_balance_due' => $balanceDueMinor === null ? null : $this->formatMinor($balanceDueMinor),
                'reconciliation_pending_minor' => $reconciliationPendingMinor,
                'reconciliation_pending' => $reconciliationPendingMinor === null ? null : $this->formatMinor($reconciliationPendingMinor),
                'processing_operations_count' => $processingCount,
                'overpaid_minor' => $overpaidMinor,
                'overpaid' => $overpaidMinor === null ? null : $this->formatMinor($overpaidMinor),
            ],
            'totals_by_currency' => $this->currencyTotals($confirmedByCurrency, $refundedByCurrency, $pendingByCurrency),
            'obligation_financially_covered' => $obligationCovered,
            'financial_status' => $financialStatus,
            'test_simulations' => $testSimulations,
            'refund_status' => $refundState,
            'reconciliation_required' => $reconciliationRequired,
            'reconciliation_codes' => array_values(array_unique($reconciliationCodes)),
            'contractual_status' => $contractualStatus,
            'contract' => [
                'status' => $contractualStatus,
                'signature_verified' => strtolower((string) $contract?->docusign_status) === 'completed'
                    && $contract?->completed_at !== null
                    && (filled($contract?->docusign_envelope_id)
                        || (! $contract?->is_test && filled($contract?->signed_pdf_path) && $contract?->signed_at !== null
                            && $contract?->signed_by_user_id !== null)),
                'signed_pdf_status' => $this->signedPdfStatus($contract),
            ],
            'operational_status' => (string) ($reservation->flightRequest?->status ?: $reservation->status),
            'reservation_operational_status' => (string) $reservation->status,
            'flight_operational_status' => $reservation->flightRequest?->status,
            'payment_authorization' => $authorization,
            'transactions' => $transactions,
            'exceptions' => $exceptions->map(fn ($exception) => [
                'id' => (int) $exception->id,
                'status' => (string) $exception->status,
                'code' => (string) $exception->code,
                'amount_minor' => $this->integerMinor($exception->amount_minor),
                'currency' => $this->currency($exception->currency),
                'created_at' => $exception->created_at,
                'resolved_at' => $exception->resolved_at,
            ])->values()->all(),
        ];
    }

    private function resolveObligation(Reserva $reservation): array
    {
        try {
            $this->commercialSnapshotService->assertIntegrity($reservation);
        } catch (\Throwable) {
            return [null, null, 'commercial_snapshot_unavailable_or_invalid'];
        }
        $amount = $this->moneyToMinor(data_get($reservation->commercial_snapshot, 'total_amount'));
        $currency = $this->currency(data_get($reservation->commercial_snapshot, 'currency'));
        if ($amount === null || $amount <= 0 || $currency === null) {
            return [null, $currency, 'commercial_snapshot_amount_or_currency_invalid'];
        }
        return [$amount, $currency, null];
    }

    private function contractState(Reserva $reservation, ?string $snapshotIssue): string
    {
        $contract = $reservation->contract;
        if (! $contract) return $snapshotIssue ? 'inconsistent' : 'signature_pending';
        $status = strtolower(trim((string) $contract->docusign_status));
        if ($status === 'completed' && $contract->completed_at) {
            try {
                $this->commercialSnapshotService->assertContractMatchesReservation($reservation, $contract);
            } catch (\Throwable) {
                return 'inconsistent';
            }
            return $this->signedPdfStatus($contract) === 'pending_retrieval' ? 'signed_pdf_pending' : 'signed';
        }
        if ($status === 'completed' || $contract->completed_at) return 'inconsistent';
        return 'signature_pending';
    }

    private function signedPdfStatus($contract): string
    {
        if (! $contract) return 'not_applicable';
        if (filled($contract->signed_pdf_path)) return 'available';
        $status = strtolower((string) data_get($contract->terms_snapshot, 'docusign.signed_pdf_status', ''));
        return in_array($status, ['pending_retrieval', 'pending', 'failed'], true) ? 'pending_retrieval' : 'unknown';
    }

    private function buildIdentityGroups($payments, $operations, $receipts): array
    {
        $entries = [];
        foreach ($payments as $payment) {
            $gateway = (array) ($payment->gateway_response ?? []);
            $identities = ['payment:'.$payment->id];
            if (filled($payment->stripe_payment_intent_id)) $identities[] = 'pi:'.$payment->stripe_payment_intent_id;
            if (filled($payment->stripe_checkout_session_id)) $identities[] = 'cs:'.$payment->stripe_checkout_session_id;
            if ((int) data_get($gateway, 'charter_operation_id') > 0) $identities[] = 'operation:'.(int) data_get($gateway, 'charter_operation_id');
            $receiptId = (int) data_get($gateway, 'receipt_id', 0);
            if ($receiptId > 0) $identities[] = 'receipt:'.$receiptId;
            if (preg_match('/^manual-receipt:(\d+)$/', (string) $payment->transaction_reference, $match)) $identities[] = 'receipt:'.$match[1];
            $entries[] = ['type' => 'payment', 'record' => $payment, 'identities' => $identities];
        }
        foreach ($operations as $operation) {
            $identities = ['operation:'.$operation->id, 'payment:'.($operation->payment_id ?: 'none-'.$operation->id)];
            if (filled($operation->stripe_payment_intent_id)) $identities[] = 'pi:'.$operation->stripe_payment_intent_id;
            if (filled($operation->stripe_checkout_session_id)) $identities[] = 'cs:'.$operation->stripe_checkout_session_id;
            $entries[] = ['type' => 'operation', 'record' => $operation, 'identities' => $identities];
        }
        foreach ($receipts as $receipt) {
            $identities = ['receipt:'.$receipt->id];
            if ($receipt->payment_id) $identities[] = 'payment:'.$receipt->payment_id;
            $entries[] = ['type' => 'receipt', 'record' => $receipt, 'identities' => $identities];
        }

        $parent = array_keys($entries);
        $find = function (int $id) use (&$find, &$parent): int {
            if ($parent[$id] !== $id) $parent[$id] = $find($parent[$id]);
            return $parent[$id];
        };
        $union = function (int $left, int $right) use (&$parent, $find): void {
            $a = $find($left); $b = $find($right);
            if ($a !== $b) $parent[$b] = $a;
        };
        $owners = [];
        foreach ($entries as $index => $entry) {
            foreach ($entry['identities'] as $identity) {
                if (isset($owners[$identity])) $union($index, $owners[$identity]);
                else $owners[$identity] = $index;
            }
        }
        $groups = [];
        foreach ($entries as $index => $entry) {
            $root = $find($index);
            $groups[$root] ??= ['payments' => [], 'operations' => [], 'receipts' => [], 'identities' => []];
            $groups[$root][$entry['type'].'s'][] = $entry['record'];
            $groups[$root]['identities'] = [...$groups[$root]['identities'], ...$entry['identities']];
        }
        return array_values(array_map(function ($group) {
            $group['identities'] = array_values(array_unique($group['identities']));
            return $group;
        }, $groups));
    }

    private function classifyUnit(array $unit, $refundsByPayment = null): array
    {
        $payments = $unit['payments']; $operations = $unit['operations']; $receipts = $unit['receipts'];
        $paidRows = array_values(array_filter($payments, function ($payment) {
            $status = strtolower((string) $payment->status);
            $hasRefund = is_array(data_get($payment->gateway_response, 'stripe_refund_evidence'));
            return $status === 'paid' || ($status === 'refunded' && strtolower((string) $payment->provider) === 'stripe' && $hasRefund);
        }));
        $confirmedReceipts = array_values(array_filter($receipts, fn ($receipt) => $receipt->status === 'confirmed'));
        $reviewReceipts = array_values(array_filter($receipts, fn ($receipt) => $receipt->status === 'review_required'));
        $succeededOperations = array_values(array_filter($operations, fn ($operation) => in_array($operation->state, ['succeeded', 'refunded'], true)));
        $activeOperations = array_values(array_filter($operations, fn ($operation) => in_array($operation->state, ['creating', 'pending', 'uncertain'], true)));
        $uncertainOperation = count(array_filter($operations, fn ($operation) => $operation->state === 'uncertain')) > 0;
        $stripePayments = array_values(array_filter($paidRows, fn ($payment) => strtolower((string) $payment->provider) === 'stripe'));
        $manualPayments = array_values(array_filter($paidRows, fn ($payment) => strtolower((string) $payment->provider) === 'manual'));
        $otherPaidPayments = array_values(array_filter($paidRows, fn ($payment) => ! in_array(strtolower((string) $payment->provider), ['stripe', 'manual'], true)));
        $operationStripe = array_values(array_filter($succeededOperations, fn ($operation) => filled($operation->stripe_payment_intent_id) || filled($operation->stripe_checkout_session_id)));
        $manualValid = $confirmedReceipts !== [] && $manualPayments !== [] && count($confirmedReceipts) === 1;
        $hasStripeEvidence = $stripePayments !== [] || $operationStripe !== [];
        $codes = [];
        if ($uncertainOperation) $codes[] = 'charter_payment_operation_uncertain';
        $confirmed = false;
        $source = $receipts !== [] ? 'manual_receipt' : 'attempt';
        if (($hasStripeEvidence && ($manualPayments !== [] || $confirmedReceipts !== [])) || $otherPaidPayments !== []) {
            $codes[] = 'financial_identity_or_provider_conflict';
        } elseif ($hasStripeEvidence || $manualValid) {
            $stripeIdentityVerified = $stripePayments === [] || count(array_filter($stripePayments, fn ($payment) =>
                filled($payment->stripe_payment_intent_id) || filled($payment->stripe_checkout_session_id)
                || (int) data_get($payment->gateway_response, 'charter_operation_id') > 0
            )) === count($stripePayments);
            $stripeOperationIdentityVerified = $operationStripe === [] || count(array_filter($operationStripe, fn ($op) =>
                filled($op->stripe_payment_intent_id) || filled($op->stripe_checkout_session_id)
            )) === count($operationStripe);
            if (! $stripeIdentityVerified || ! $stripeOperationIdentityVerified) {
                $codes[] = 'stripe_payment_identity_unverifiable';
            }
            $source = $manualValid && ! $hasStripeEvidence ? 'manual_receipt' : 'stripe';
            $confirmed = $stripeIdentityVerified && $stripeOperationIdentityVerified;
        } elseif ($manualPayments !== [] || $confirmedReceipts !== []) {
            $codes[] = 'manual_payment_confirmation_unverifiable';
        }

        $candidateAmounts = [];
        foreach ($stripePayments as $payment) $candidateAmounts[] = [$this->moneyToMinor($this->rawPaymentAmount($payment)), $this->currency($payment->currency)];
        foreach ($manualPayments as $payment) $candidateAmounts[] = [$this->moneyToMinor($this->rawPaymentAmount($payment)), $this->currency($payment->currency)];
        foreach ($confirmedReceipts as $receipt) $candidateAmounts[] = [$this->integerMinor($receipt->amount_minor), $this->currency($receipt->currency)];
        foreach ($operationStripe as $operation) $candidateAmounts[] = [$this->integerMinor($operation->amount_minor), $this->currency($operation->currency)];
        $knownAmounts = array_values(array_filter($candidateAmounts, fn ($row) => $row[0] !== null && $row[1] !== null));
        $amounts = array_values(array_unique(array_map(fn ($row) => $row[0].':'.$row[1], $knownAmounts)));
        if (count($amounts) > 1) $codes[] = 'financial_identity_amount_or_currency_mismatch';
        if ($candidateAmounts !== [] && count($knownAmounts) !== count($candidateAmounts)) $codes[] = 'financial_amount_unknown';
        if ($manualValid) {
            $linkedReceiptIds = array_map(fn ($receipt) => (int) $receipt->id, $confirmedReceipts);
            $linked = array_filter($manualPayments, fn ($payment) => in_array((int) ($payment->gateway_response['receipt_id'] ?? 0), $linkedReceiptIds, true)
                || in_array('receipt:'.(int) ($payment->gateway_response['receipt_id'] ?? 0), $unit['identities'], true));
            if (count($linked) !== count($manualPayments)) $codes[] = 'manual_payment_receipt_relationship_mismatch';
        }
        $countBlockingCodes = array_diff($codes, ['charter_payment_operation_uncertain']);
        $counted = $confirmed && $countBlockingCodes === [] && $knownAmounts !== [];
        $amountMinor = $counted ? $knownAmounts[0][0] : null;
        $currency = $knownAmounts[0][1] ?? $this->currency($payments[0]->currency ?? $operations[0]->currency ?? $receipts[0]->currency ?? null);

        $refundMinor = 0; $refundStatus = 'none'; $refundRecords = [];
        if ($counted && in_array($source, ['stripe', 'manual_receipt'], true)) {
            $evidence = [];
            if ($source === 'stripe') {
                foreach ($stripePayments as $payment) {
                    $refund = data_get($payment->gateway_response, 'stripe_refund_evidence');
                    if (is_array($refund)) $evidence[] = $refund;
                }
                foreach ($operationStripe as $operation) {
                    $refund = data_get($operation->response_payload, 'refund');
                    if (is_array($refund)) $evidence[] = $refund;
                }
            }
            $refundablePayments = $source === 'stripe' ? $stripePayments : $manualPayments;
            $paymentIds = array_map(fn ($payment) => (int) $payment->id, $refundablePayments);
            $localRefunds = $paymentIds === [] ? collect() : collect($paymentIds)->flatMap(
                fn ($paymentId) => $refundsByPayment?->get($paymentId, collect()) ?? collect()
            );
            $localSucceededMinor = 0;
            $localRefundProcessing = false;
            foreach ($localRefunds as $localRefund) {
                $refundRecords[] = ['id' => (int) $localRefund->id, 'provider_refund_id' => $localRefund->stripe_refund_id,
                    'status' => (string) $localRefund->status, 'amount_minor' => (int) $localRefund->amount_minor,
                    'currency' => $this->currency($localRefund->currency)];
                if ($this->currency($localRefund->currency) !== $currency) {
                    $codes[] = 'refund_currency_mismatch';
                    continue;
                }
                if ($localRefund->status === 'succeeded') $localSucceededMinor += (int) $localRefund->amount_minor;
                elseif ($localRefund->status === 'processing') {
                    $localRefundProcessing = true;
                } elseif ($localRefund->status === 'failed') {
                    $refundStatus = 'refund_'.$localRefund->status;
                }
            }
            foreach ($evidence as $refund) {
                $status = strtolower((string) ($refund['status'] ?? ''));
                $value = $this->integerMinor($refund['amount_minor'] ?? null);
                $original = $this->integerMinor($refund['original_amount_minor'] ?? $amountMinor);
                if (in_array($status, ['refunded', 'partial_refund_review'], true)) {
                    if ($value === null || $original !== $amountMinor || $value > $amountMinor) {
                        $codes[] = 'refund_amount_or_identity_mismatch';
                    } else {
                        $refundMinor = max($refundMinor, $value);
                        $refundStatus = $status === 'refunded' ? 'refunded' : 'partially_refunded';
                        if ($status === 'partial_refund_review') $codes[] = 'partial_refund_requires_reconciliation';
                    }
                } elseif (in_array($status, ['pending', 'processing', 'failed'], true)) {
                    $refundStatus = 'refund_'.$status;
                }
            }
            // A successful Stripe API response/webhook and its cumulative charge evidence
            // may describe the same refund. Use the greater verified cumulative amount.
            $refundMinor = max($refundMinor, $localSucceededMinor);
            if ($localSucceededMinor > 0 && $refundStatus === 'none') $refundStatus = $localSucceededMinor >= $amountMinor ? 'refunded' : 'partially_refunded';
            if ($localRefundProcessing) $refundStatus = 'refund_processing';
        }
        if ($refundMinor > $amountMinor) $codes[] = 'refund_exceeds_capture';

        $pendingAmount = null;
        if ($reviewReceipts !== []) {
            $receiptMinor = array_map(fn ($receipt) => $this->integerMinor($receipt->amount_minor), $reviewReceipts);
            if (in_array(null, $receiptMinor, true)) $codes[] = 'manual_receipt_amount_unknown';
            else $pendingAmount = max($receiptMinor);
        } elseif (! $counted && $paidRows !== []) {
            $valid = array_map(fn ($payment) => $this->moneyToMinor($this->rawPaymentAmount($payment)), $paidRows);
            if (in_array(null, $valid, true)) $codes[] = 'historical_payment_amount_unknown';
            else $pendingAmount = max($valid);
        }
        $review = $reviewReceipts !== [] || $codes !== [];
        $hasManualMarker = count(array_filter($payments, fn ($payment) => strtolower((string) $payment->provider) === 'manual'
            && strtolower((string) $payment->status) === 'pending'
            && (bool) data_get($payment->gateway_response, 'contract_signature_placeholder')
            && ! filled($payment->stripe_payment_intent_id) && ! filled($payment->stripe_checkout_session_id))) > 0;
        $hasStripePending = count(array_filter($payments, fn ($payment) => strtolower((string) $payment->provider) === 'stripe'
            && strtolower((string) $payment->status) === 'pending')) > 0;
        $processing = $activeOperations !== [] || $hasStripePending;
        $operation = $operations[0] ?? null;
        $receipt = $confirmedReceipts[0] ?? $reviewReceipts[0] ?? null;
        $transactionStatus = $review ? 'review_required'
            : ($counted ? ($refundStatus !== 'none' ? $refundStatus : 'confirmed')
                : ($hasManualMarker ? 'marker_pending' : ($processing ? 'processing' : (strtolower((string) ($payments[0]->status ?? $operation?->state ?? 'unknown'))))));
        $provider = strtolower((string) ($payments[0]->provider ?? '')) ?: ($operation ? 'stripe' : ($receipts !== [] ? 'manual' : null));
        $method = $receipt?->method
            ?? data_get($payments[0]->gateway_response ?? [], 'method')
            ?? ($payments[0]->payment_method ?? null)
            ?? ($operation?->channel ? ($operation->channel === 'checkout' ? 'stripe_checkout' : 'stripe_payment_intent') : null);

        return [
            'counted' => $counted,
            'confirmed_amount_unknown' => $paidRows !== [] && (in_array('financial_amount_unknown', $codes, true)
                || in_array('financial_identity_amount_or_currency_mismatch', $codes, true)),
            'confirmed_amount_minor' => $amountMinor,
            'refunded_amount_minor' => $counted ? $refundMinor : 0,
            'currency' => $currency,
            'processing' => $processing,
            'reconciliation_required' => $review,
            'reconciliation_codes' => array_values(array_unique($codes)),
            'pending_amount_minor' => $pendingAmount,
            'pending_amount_unknown' => $pendingAmount === null && (in_array('financial_amount_unknown', $codes, true)
                || in_array('historical_payment_amount_unknown', $codes, true)
                || in_array('manual_receipt_amount_unknown', $codes, true)
                || in_array('financial_identity_amount_or_currency_mismatch', $codes, true)),
            'transaction' => [
                'transaction_id' => $this->safeTransactionReference($unit),
                'operation_id' => $operation?->id,
                'generation' => $operation?->generation,
                'payment_mode' => $operation?->stripe_mode ?? ($payments[0]->stripe_mode ?? null),
                'livemode' => $operation?->livemode ?? ($payments[0]->livemode ?? null),
                'payment_id' => count($payments) === 1 ? (int) $payments[0]->id : null,
                'method' => $method,
                'provider' => $provider,
                'source' => $source,
                'amount_minor' => $amountMinor ?? ($knownAmounts[0][0] ?? ($receipt?->amount_minor ?? null)),
                'currency' => $currency,
                'status' => $transactionStatus,
                'created_at' => $this->earliestCreatedAt($unit),
                'confirmed_at' => $receipt?->confirmed_at ?? ($payments[0]->paid_at ?? null),
                'refund' => ['status' => $refundStatus, 'amount_minor' => $counted ? $refundMinor : null,
                    'refund_ids' => array_column($refundRecords, 'id'), 'items' => $refundRecords],
                'evidence_available' => $receipt !== null
                    && in_array($receipt->evidence_disk, ['charter_private', 'private'], true)
                    && filled($receipt->evidence_path),
                'evidence_url' => $receipt?->evidence_path ? '/api/v1/admin/manual-charter-payments/'.$receipt->id.'/evidence' : null,
                'administrator_id' => $receipt?->confirmed_by ?? $receipt?->created_by,
                'reference' => $receipt ? 'manual-receipt:'.$receipt->id : $this->safeTransactionReference($unit),
                'exception_codes' => array_values(array_unique($codes)),
            ],
        ];
    }

    private function safeTransactionReference(array $unit): ?string
    {
        foreach ($unit['payments'] as $payment) {
            if (filled($payment->stripe_payment_intent_id)) return (string) $payment->stripe_payment_intent_id;
            if (filled($payment->stripe_checkout_session_id)) return (string) $payment->stripe_checkout_session_id;
            if (preg_match('/^manual-receipt:(\d+)$/', (string) $payment->transaction_reference, $match)) return 'manual-receipt:'.$match[1];
        }
        foreach ($unit['operations'] as $operation) {
            if (filled($operation->stripe_payment_intent_id)) return (string) $operation->stripe_payment_intent_id;
            if (filled($operation->stripe_checkout_session_id)) return (string) $operation->stripe_checkout_session_id;
        }
        return $unit['receipts'] ? 'manual-receipt:'.$unit['receipts'][0]->id : null;
    }

    private function earliestCreatedAt(array $unit): mixed
    {
        $dates = [];
        foreach (['payments', 'operations', 'receipts'] as $type) foreach ($unit[$type] as $record) if ($record->created_at) $dates[] = $record->created_at;
        usort($dates, fn ($a, $b) => $a <=> $b);
        return $dates[0] ?? null;
    }

    private function currencyTotals(array $collected, array $refunded, array $pending): array
    {
        $currencies = array_unique([...array_keys($collected), ...array_keys($refunded), ...array_keys($pending)]);
        $totals = [];
        foreach ($currencies as $currency) {
            $collectedMinor = $collected[$currency] ?? 0;
            $refundedMinor = $refunded[$currency] ?? 0;
            $pendingMinor = $pending[$currency] ?? 0;
            $totals[$currency] = [
                'confirmed_collected_minor' => $collectedMinor,
                'confirmed_collected' => $this->formatMinor($collectedMinor),
                'confirmed_refunded_minor' => $refundedMinor,
                'confirmed_refunded' => $this->formatMinor($refundedMinor),
                'net_received_minor' => $collectedMinor - $refundedMinor,
                'net_received' => $this->formatMinor($collectedMinor - $refundedMinor),
                'reconciliation_pending_minor' => $pendingMinor,
                'reconciliation_pending' => $this->formatMinor($pendingMinor),
            ];
        }
        ksort($totals);
        return $totals;
    }

    private function refundState(?int $collected, ?int $refunded, array $transactions, $exceptions): string
    {
        foreach ($transactions as $transaction) {
            $status = $transaction['refund']['status'] ?? '';
            if (in_array($status, ['refund_pending', 'refund_processing', 'refund_failed'], true)) return $status;
        }
        foreach ($exceptions as $exception) {
            $details = is_array($exception->details) ? $exception->details : (json_decode((string) $exception->details, true) ?: []);
            $status = strtolower((string) data_get($details, 'refund_status', ''));
            if (in_array($status, ['pending', 'processing', 'failed'], true)) return 'refund_'.$status;
        }
        if (($refunded ?? 0) > 0 && $collected !== null) {
            return $refunded >= $collected ? 'refunded' : 'partially_refunded';
        }
        return 'none';
    }

    private function financialState(bool $review, string $refundState, int $processing, ?int $collected, ?int $obligation, ?int $net): string
    {
        if ($review) return 'requires_review';
        if ($refundState === 'refunded') return 'refunded';
        if ($refundState === 'partially_refunded') return 'partially_refunded';
        if (in_array($refundState, ['refund_pending', 'refund_processing', 'refund_failed'], true)) return $refundState;
        if ($processing > 0) return 'processing';
        if ($obligation === null || $collected === null || $net === null) return 'information_unavailable';
        if ($net >= $obligation) return 'covered';
        return $net > 0 ? 'partially_paid' : 'pending';
    }

    private function moneyToMinor(mixed $value): ?int
    {
        $value = trim((string) $value);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $parts)) return null;
        $whole = ltrim($parts[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        if (strlen($whole) > 12 || (strlen($whole) === 12 && (int) $whole > intdiv(PHP_INT_MAX, 100))) return null;
        $fraction = str_pad($parts[2] ?? '', 2, '0');
        return ((int) $whole * 100) + (int) $fraction;
    }

    private function rawPaymentAmount(Pago $payment): mixed
    {
        return $payment->getRawOriginal('amount') ?? $payment->getAttributes()['amount'] ?? null;
    }

    private function integerMinor(mixed $value): ?int
    {
        if (is_int($value)) return $value >= 0 ? $value : null;
        if (is_string($value) && preg_match('/^\d+$/', $value)) return (int) $value;
        return null;
    }

    private function currency(mixed $value): ?string
    {
        $currency = strtoupper(trim((string) $value));
        return preg_match('/^[A-Z]{3}$/', $currency) ? $currency : null;
    }

    private function recordPendingExceptionAmount(array &$pending, string $identity, object $exception, bool &$unknown): void
    {
        $currency = $this->currency($exception->currency);
        $minor = $this->integerMinor($exception->amount_minor);
        if (! $currency || $minor === null) {
            $unknown = true;
            return;
        }
        $key = $identity.'|'.$currency;
        $pending[$key] = [$currency, max($pending[$key][1] ?? 0, $minor)];
    }

    private function formatMinor(int $value): string
    {
        $whole = intdiv(abs($value), 100);
        $fraction = abs($value) % 100;
        return ($value < 0 ? '-' : '').$whole.'.'.str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);
    }
}
