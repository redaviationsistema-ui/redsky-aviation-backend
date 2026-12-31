<?php

$userIds = static fn (string $name, string $fallback = ''): array => array_values(array_filter(
    array_map('intval', explode(',', (string) env($name, $fallback)))
));
$financialAdmins = $userIds('CHARTER_FINANCIAL_ADMIN_USER_IDS');
$refundAdmins = $userIds('CHARTER_REFUND_ADMIN_USER_IDS');
$manualRefundAdmins = $userIds('CHARTER_MANUAL_REFUND_ADMIN_USER_IDS');

return [
    // Server-owned Stripe mode for new Charter payment operations only. It does
    // not change request, quote, reservation, contract, or Empty Legs scope.
    'mode' => strtolower(trim((string) env('CHARTER_PAYMENT_MODE', 'live'))),
    // Server-side kill switch for any new Charter financial obligation/write.
    // Kept off unless an operator deliberately enables it after release approval.
    'payment_writes_enabled' => (bool) env('CHARTER_PAYMENT_WRITES_ENABLED', false),
    // TEST payment writes require the central TEST switch and verified contract;
    // reservation ownership and commercial snapshot checks remain in the flow.
    'live_payments_enabled' => (bool) env('CHARTER_LIVE_PAYMENTS_ENABLED', true),
    'test_payments_enabled' => (bool) env('CHARTER_TEST_PAYMENTS_ENABLED', false),
    // Separate kill switch for creating synthetic Charter test fixtures.
    'test_fixtures_enabled' => (bool) env('CHARTER_TEST_FIXTURES_ENABLED', false),
    'test_payment_admin_user_ids' => $userIds('CHARTER_TEST_PAYMENT_ADMIN_USER_IDS'),
    'financial_admin_user_ids' => $financialAdmins,
    'manual_payment_user_ids' => $userIds('CHARTER_MANUAL_PAYMENT_ADMIN_USER_IDS', implode(',', $financialAdmins)),
    'evidence_user_ids' => $userIds('CHARTER_EVIDENCE_ADMIN_USER_IDS', implode(',', $financialAdmins)),
    'contract_document_user_ids' => $userIds('CHARTER_CONTRACT_DOCUMENT_ADMIN_USER_IDS', implode(',', $financialAdmins)),
    'refund_user_ids' => $refundAdmins,
    'refund_view_user_ids' => array_values(array_unique([...$refundAdmins, ...$manualRefundAdmins])),
    'manual_refund_user_ids' => $manualRefundAdmins,
    'reconciliation_user_ids' => $userIds('CHARTER_RECONCILIATION_ADMIN_USER_IDS'),
    'audit_user_ids' => $userIds('CHARTER_FINANCIAL_AUDIT_USER_IDS'),
    'manual_methods' => ['bank_transfer', 'wire_transfer', 'cashier_check'],
    'evidence_max_kb' => 10240,
    'refunds_enabled' => (bool) env('CHARTER_REFUNDS_ENABLED', false),
    'manual_refunds_enabled' => (bool) env('CHARTER_MANUAL_REFUNDS_ENABLED', false),
    'reconciliation_enabled' => (bool) env('CHARTER_RECONCILIATION_ENABLED', false),
];
