<?php

use App\Http\Controladores\EmptyLegBookingControlador;
use App\Http\Controladores\EmptyLegCancellationControlador;
use App\Http\Controladores\EmptyLegContractControlador;
use App\Http\Controladores\EmptyLegContractAdminControlador;
use App\Http\Controladores\EmptyLegContractTemplateAdminControlador;
use App\Http\Controladores\EmptyLegContractTestAuthorizationAdminControlador;
use App\Http\Controladores\EmptyLegTermsAdminControlador;
use App\Http\Controladores\EmptyLegTermsControlador;
use App\Http\Controladores\EmptyLegControlador;
use App\Http\Controladores\EmptyLegFinancialControlador;
use App\Http\Controladores\EmptyLegPaymentControlador;
use App\Http\Controladores\NotificacionControlador;
use App\Http\Controladores\EmptyLegCapabilitiesControlador;
use App\Http\Controladores\EmptyLegOperationalControlador;
use App\Http\Controladores\EmptyLegTestAdminControlador;
use App\Http\Intermediarios\EmptyLegLocalTraceIntermediario;
use Illuminate\Support\Facades\Route;

$clientTrace = app()->environment('testing') && filter_var(env('EMPTY_LEG_8A3_TRACE', false), FILTER_VALIDATE_BOOL)
    ? [EmptyLegLocalTraceIntermediario::class]
    : [];
$clientEmptyLegMiddleware = array_merge(['auth.token', 'role:client'], $clientTrace);

Route::get('/operator/empty-legs/provider-capabilities', [EmptyLegControlador::class, 'providerCapabilities'])
    ->middleware(['auth.token', 'role:provider']);

Route::prefix('operator/empty-legs')->middleware(['auth.token', 'role:provider', 'operator.empty-leg-provider'])->group(function () {
    Route::get('/', [EmptyLegControlador::class, 'providerIndex']);
    Route::get('/test-inventory', [EmptyLegControlador::class, 'testInventory']);
    Route::post('/', [EmptyLegControlador::class, 'store']);
    Route::get('/{leg}', [EmptyLegControlador::class, 'providerShow'])->whereNumber('leg');
    Route::get('/{leg}/bookings', [EmptyLegBookingControlador::class, 'providerIndex'])->whereNumber('leg');
    Route::patch('/{leg}', [EmptyLegControlador::class, 'update'])->whereNumber('leg');
    Route::delete('/{leg}', [EmptyLegControlador::class, 'destroyDraft'])->whereNumber('leg');
    Route::delete('/{leg}/permanent', [EmptyLegControlador::class, 'permanentlyDelete'])->whereNumber('leg');
    Route::post('/{leg}/archive', [EmptyLegControlador::class, 'archive'])->whereNumber('leg');
    Route::post('/{leg}/restore', [EmptyLegControlador::class, 'restore'])->whereNumber('leg');
    Route::post('/{leg}/{action}', [EmptyLegControlador::class, 'transition'])
        ->whereNumber('leg')->whereIn('action', ['publish', 'pause', 'cancel']);
});

Route::post('/operator/empty-legs/{leg}/complete', [EmptyLegOperationalControlador::class, 'completeProvider'])
    ->middleware(['auth.token', 'role:provider', 'operator.verified'])->whereNumber('leg');
Route::get('/operator/empty-leg-completions', [EmptyLegOperationalControlador::class, 'providerCompletions'])
    ->middleware(['auth.token', 'role:provider', 'operator.verified']);

Route::prefix('client/empty-legs')->middleware($clientEmptyLegMiddleware)->group(function () use ($clientEmptyLegMiddleware) {
    Route::get('/', [EmptyLegControlador::class, 'clientIndex']);
    Route::get('/{leg}', [EmptyLegControlador::class, 'clientShow'])->whereNumber('leg');
    Route::post('/{leg}/bookings', [EmptyLegBookingControlador::class, 'store'])
        ->whereNumber('leg')->middleware('throttle:12,1');
});

Route::prefix('admin/empty-legs')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/test-access/accounts', [EmptyLegTestAdminControlador::class, 'accounts'])->middleware('empty-leg.financial-admin:empty_legs.test_access.accounts.read');
    Route::get('/test-access/accounts/{account}', [EmptyLegTestAdminControlador::class, 'account'])->whereNumber('account')->middleware('empty-leg.financial-admin:empty_legs.test_access.accounts.read');
    Route::post('/test-access/accounts', [EmptyLegTestAdminControlador::class, 'authorizeAccount'])->middleware('empty-leg.financial-admin:empty_legs.test_access.accounts.authorize');
    Route::post('/test-access/accounts/{account}/revoke', [EmptyLegTestAdminControlador::class, 'revokeAccount'])->whereNumber('account')->middleware('empty-leg.financial-admin:empty_legs.test_access.accounts.revoke');
    Route::get('/test-access/providers', [EmptyLegTestAdminControlador::class, 'providers'])->middleware('empty-leg.financial-admin:empty_legs.test_access.providers.read');
    Route::post('/test-access/providers', [EmptyLegTestAdminControlador::class, 'associateProvider'])->middleware('empty-leg.financial-admin:empty_legs.test_access.providers.authorize');
    Route::post('/test-access/providers/{provider}/revoke', [EmptyLegTestAdminControlador::class, 'revokeProvider'])->whereNumber('provider')->middleware('empty-leg.financial-admin:empty_legs.test_access.providers.revoke');
    Route::get('/test-access/audit', [EmptyLegTestAdminControlador::class, 'audit'])->middleware('empty-leg.financial-admin:empty_legs.test_access.audit.read');
    Route::get('/contract-templates', [EmptyLegContractAdminControlador::class, 'templates']);
    Route::get('/contract-templates/{template}/events', [EmptyLegContractAdminControlador::class, 'templateEvents'])->whereNumber('template');
    Route::get('/contract-templates/{template}', [EmptyLegContractAdminControlador::class, 'template'])->whereNumber('template');
    Route::get('/contracts/summary', [EmptyLegContractAdminControlador::class, 'summary']);
    Route::get('/contracts', [EmptyLegContractAdminControlador::class, 'contracts']);
    Route::get('/contracts/{contract}/events', [EmptyLegContractAdminControlador::class, 'contractEvents'])->whereNumber('contract');
    Route::get('/contracts/{contract}/pdf', [EmptyLegContractAdminControlador::class, 'pdf'])->whereNumber('contract');
    Route::get('/contracts/{contract}/signed-pdf', [EmptyLegContractAdminControlador::class, 'signedPdf'])->whereNumber('contract');
    Route::get('/contracts/{contract}', [EmptyLegContractAdminControlador::class, 'contract'])->whereNumber('contract');
    Route::get('/financial-capabilities', [EmptyLegCapabilitiesControlador::class, 'show']);
    Route::post('/{leg}/complete', [EmptyLegOperationalControlador::class, 'completeAdmin'])->whereNumber('leg');
    Route::get('/', [EmptyLegControlador::class, 'adminIndex']);
    Route::get('/{leg}', [EmptyLegControlador::class, 'adminShow'])->whereNumber('leg');
});

Route::prefix('client/empty-leg-notifications')->middleware(['auth.token', 'role:client'])->group(function () {
    Route::get('/', [NotificacionControlador::class, 'index'])->defaults('domain', 'empty_legs');
    Route::get('/unread-count', [NotificacionControlador::class, 'unreadCount'])->defaults('domain', 'empty_legs');
    Route::post('/{notification}/read', [NotificacionControlador::class, 'markAsRead']);
});

Route::prefix('operator/empty-leg-notifications')->middleware(['auth.token', 'role:provider', 'operator.verified'])->group(function () {
    Route::get('/', [NotificacionControlador::class, 'index'])->defaults('domain', 'empty_legs');
    Route::get('/unread-count', [NotificacionControlador::class, 'unreadCount'])->defaults('domain', 'empty_legs');
    Route::post('/{notification}/read', [NotificacionControlador::class, 'markAsRead']);
});

Route::prefix('admin/empty-leg-notifications')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/', [NotificacionControlador::class, 'index'])->defaults('domain', 'empty_legs');
    Route::get('/unread-count', [NotificacionControlador::class, 'unreadCount'])->defaults('domain', 'empty_legs');
    Route::post('/{notification}/read', [NotificacionControlador::class, 'markAsRead']);
});

Route::prefix('client/empty-leg-bookings')->middleware($clientEmptyLegMiddleware)->group(function () use ($clientEmptyLegMiddleware) {
    Route::get('/', [EmptyLegBookingControlador::class, 'clientIndex']);
    Route::get('/{booking}', [EmptyLegBookingControlador::class, 'clientShow'])->whereNumber('booking');
    Route::put('/{booking}/passengers', [EmptyLegBookingControlador::class, 'passengers'])->whereNumber('booking');
    Route::post('/{booking}/cancel', [EmptyLegBookingControlador::class, 'cancel'])->whereNumber('booking');
    Route::get('/{booking}/cancellation', [EmptyLegCancellationControlador::class, 'clientShow'])->whereNumber('booking');
    Route::post('/{booking}/cancellation-requests', [EmptyLegCancellationControlador::class, 'clientRequest'])
        ->whereNumber('booking')->middleware('throttle:6,1');
    Route::get('/{booking}/reschedule-proposals', [EmptyLegOperationalControlador::class, 'clientProposals'])->whereNumber('booking');
    Route::post('/{booking}/reschedule-proposals/{proposal}/accept', [EmptyLegOperationalControlador::class, 'decideRescheduleProposal'])
        ->defaults('decision', 'accept')->whereNumber('booking');
    Route::post('/{booking}/reschedule-proposals/{proposal}/reject', [EmptyLegOperationalControlador::class, 'decideRescheduleProposal'])
        ->defaults('decision', 'reject')->whereNumber('booking');
    Route::get('/{booking}/payment-availability', [EmptyLegPaymentControlador::class, 'availability'])->whereNumber('booking');
    Route::post('/{booking}/payment-intents', [EmptyLegPaymentControlador::class, 'createIntent'])
        ->whereNumber('booking')->middleware('throttle:6,1');
    Route::get('/{booking}/payments', [EmptyLegPaymentControlador::class, 'index'])->whereNumber('booking');
    Route::get('/{booking}/contract', [EmptyLegContractControlador::class, 'show'])->whereNumber('booking');
    Route::post('/{booking}/contract/generate', [EmptyLegContractControlador::class, 'generate'])
        ->whereNumber('booking')->middleware('throttle:6,1');
    Route::post('/{booking}/contract/signature', [EmptyLegContractControlador::class, 'startSignature'])
        ->whereNumber('booking')->middleware('throttle:6,1');
    Route::get('/{booking}/terms', [EmptyLegTermsControlador::class, 'show'])->whereNumber('booking');
    Route::post('/{booking}/terms/accept', [EmptyLegTermsControlador::class, 'accept'])
        ->whereNumber('booking')->middleware('throttle:6,1');
    Route::get('/{booking}/contract/pdf', [EmptyLegContractControlador::class, 'pdf'])->whereNumber('booking');
    Route::get('/{booking}/contract/signed-pdf', [EmptyLegContractControlador::class, 'signedPdf'])->whereNumber('booking');
    Route::get('/{booking}/payments/{payment}', [EmptyLegPaymentControlador::class, 'show'])->whereNumber('booking');
    Route::post('/{booking}/payments/{payment}/reconcile', [EmptyLegPaymentControlador::class, 'reconcile'])
        ->whereNumber('booking')->middleware('throttle:6,1');
    Route::post('/{booking}/payments/{payment}/recover', [EmptyLegPaymentControlador::class, 'recover'])
        ->whereNumber('booking')->middleware('throttle:6,1');
});

Route::get('/operator/empty-leg-bookings/{booking}', [EmptyLegBookingControlador::class, 'providerShow'])
    ->middleware(['auth.token', 'role:provider', 'operator.empty-leg-provider'])->whereNumber('booking');
Route::get('/operator/empty-leg-bookings/{booking}/contract', [EmptyLegContractControlador::class, 'providerShow'])
    ->middleware(['auth.token', 'role:provider', 'operator.empty-leg-provider'])->whereNumber('booking');
Route::get('/operator/empty-leg-bookings/{booking}/cancellation', [EmptyLegCancellationControlador::class, 'providerShow'])
    ->middleware(['auth.token', 'role:provider', 'operator.empty-leg-provider'])->whereNumber('booking');
Route::post('/operator/empty-leg-bookings/{booking}/reschedule-proposals', [EmptyLegOperationalControlador::class, 'createRescheduleProposal'])
    ->middleware(['auth.token', 'role:provider', 'operator.empty-leg-provider'])->whereNumber('booking');
Route::get('/operator/empty-leg-bookings/{booking}/reschedule-proposals', [EmptyLegOperationalControlador::class, 'providerProposals'])
    ->middleware(['auth.token', 'role:provider', 'operator.empty-leg-provider'])->whereNumber('booking');

Route::prefix('admin/empty-leg-bookings')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/', [EmptyLegBookingControlador::class, 'adminIndex']);
    Route::get('/{booking}/contract-test-authorization', [EmptyLegContractTestAuthorizationAdminControlador::class, 'show'])->whereNumber('booking')->middleware('empty-leg.financial-admin:empty_legs.test_contracts.read');
    Route::post('/{booking}/contract-test-authorizations', [EmptyLegContractTestAuthorizationAdminControlador::class, 'authorize'])->whereNumber('booking')->middleware('empty-leg.financial-admin:empty_legs.test_contracts.authorize');
    Route::post('/{booking}/contract-test-authorizations/{authorization}/revoke', [EmptyLegContractTestAuthorizationAdminControlador::class, 'revoke'])->whereNumber('booking')->whereNumber('authorization')->middleware('empty-leg.financial-admin:empty_legs.test_contracts.revoke');
    Route::get('/{booking}', [EmptyLegBookingControlador::class, 'adminShow'])->whereNumber('booking');
});

Route::prefix('admin/empty-leg-contract-templates')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/signatory-candidates', [EmptyLegContractTemplateAdminControlador::class, 'signatoryCandidates']);
    Route::post('/signatory-candidates/{user}/verification-notification', [EmptyLegContractTemplateAdminControlador::class, 'sendRepresentativeVerification'])->whereNumber('user')->middleware('throttle:6,1');
    Route::get('/', [EmptyLegContractAdminControlador::class, 'templates']);
    Route::get('/{template}/preview', [EmptyLegContractAdminControlador::class, 'draftPreview'])->whereNumber('template');
    Route::get('/{template}/events', [EmptyLegContractAdminControlador::class, 'templateEvents'])->whereNumber('template');
    Route::get('/{template}', [EmptyLegContractAdminControlador::class, 'template'])->whereNumber('template');
    Route::post('/', [EmptyLegContractTemplateAdminControlador::class, 'store']);
    Route::post('/{template}/submit', [EmptyLegContractTemplateAdminControlador::class, 'submit'])->whereNumber('template');
    Route::post('/{template}/clone', [EmptyLegContractTemplateAdminControlador::class, 'cloneDraft'])->whereNumber('template');
    Route::post('/{template}/approve', [EmptyLegContractTemplateAdminControlador::class, 'approve'])->whereNumber('template');
    Route::post('/{template}/reject', [EmptyLegContractTemplateAdminControlador::class, 'reject'])->whereNumber('template');
    Route::post('/{template}/activate', [EmptyLegContractTemplateAdminControlador::class, 'activate'])->whereNumber('template');
    Route::post('/{template}/retire', [EmptyLegContractTemplateAdminControlador::class, 'retire'])->whereNumber('template');
});

Route::prefix('admin/empty-leg-terms')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/', [EmptyLegTermsAdminControlador::class, 'index']);
    Route::post('/', [EmptyLegTermsAdminControlador::class, 'store']);
    Route::post('/{terms}/submit', [EmptyLegTermsAdminControlador::class, 'submit'])->whereNumber('terms');
    Route::post('/{terms}/approve', [EmptyLegTermsAdminControlador::class, 'approve'])->whereNumber('terms');
    Route::post('/{terms}/activate', [EmptyLegTermsAdminControlador::class, 'activate'])->whereNumber('terms');
    Route::post('/{terms}/retire', [EmptyLegTermsAdminControlador::class, 'retire'])->whereNumber('terms');
});

Route::prefix('admin/empty-leg-refund-policies')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/', [EmptyLegCancellationControlador::class, 'policies'])->middleware('empty-leg.financial-admin:empty_legs.refunds.read');
    Route::post('/', [EmptyLegCancellationControlador::class, 'createPolicy'])->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
    Route::post('/{policy}/submit', [EmptyLegCancellationControlador::class, 'submitPolicy'])->whereNumber('policy')->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
    Route::post('/{policy}/approve', [EmptyLegCancellationControlador::class, 'approvePolicy'])->whereNumber('policy')->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
    Route::post('/{policy}/activate', [EmptyLegCancellationControlador::class, 'activatePolicy'])->whereNumber('policy')->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
    Route::post('/{policy}/retire', [EmptyLegCancellationControlador::class, 'retirePolicy'])->whereNumber('policy')->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
});

Route::prefix('admin/empty-leg-cancellations')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/', [EmptyLegCancellationControlador::class, 'adminIndex'])->middleware('empty-leg.financial-admin:empty_legs.refunds.read');
    Route::get('/{case}', [EmptyLegCancellationControlador::class, 'adminShow'])->whereNumber('case')->middleware('empty-leg.financial-admin:empty_legs.refunds.read');
    Route::post('/{case}/apply-active-policy', [EmptyLegCancellationControlador::class, 'applyPolicy'])->whereNumber('case')->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
    Route::post('/{case}/authorize', [EmptyLegCancellationControlador::class, 'authorize'])->whereNumber('case')->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
    Route::post('/{case}/decline', [EmptyLegCancellationControlador::class, 'decline'])->whereNumber('case')->middleware('empty-leg.financial-admin:empty_legs.refunds.create');
});

Route::prefix('admin/empty-leg-contracts')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/summary', [EmptyLegContractAdminControlador::class, 'summary']);
    Route::get('/automation-policy', [EmptyLegContractAdminControlador::class, 'automationPolicy'])->middleware('empty-leg.financial-admin:financial_permissions.read');
    Route::put('/automation-policy', [EmptyLegContractAdminControlador::class, 'updateAutomationPolicy'])->middleware('empty-leg.financial-admin:financial_permissions.assign');
    Route::get('/test-bookings', [EmptyLegContractAdminControlador::class, 'testBookings'])->middleware('empty-leg.financial-admin:empty_legs.test_contracts.read');
    Route::get('/', [EmptyLegContractAdminControlador::class, 'contracts']);
    Route::get('/{contract}/events', [EmptyLegContractAdminControlador::class, 'contractEvents'])->whereNumber('contract');
    Route::get('/{contract}/pdf', [EmptyLegContractAdminControlador::class, 'pdf'])->whereNumber('contract');
    Route::get('/{contract}/signed-pdf', [EmptyLegContractAdminControlador::class, 'signedPdf'])->whereNumber('contract');
    Route::post('/{contract}/representative-signature', [EmptyLegContractAdminControlador::class, 'representativeSignature'])->whereNumber('contract');
    Route::get('/{contract}', [EmptyLegContractAdminControlador::class, 'contract'])->whereNumber('contract');
});

Route::prefix('operator')->middleware(['auth.token', 'role:provider', 'operator.empty-leg-provider'])->group(function () {
    Route::get('/empty-legs/financial-summary', [EmptyLegFinancialControlador::class, 'providerSummary']);
    Route::get('/empty-legs/{leg}/financial-summary', [EmptyLegFinancialControlador::class, 'providerLegSummary'])->whereNumber('leg');
    Route::get('/empty-leg-bookings/{booking}/payments', [EmptyLegFinancialControlador::class, 'providerPayments'])->whereNumber('booking');
    Route::get('/empty-leg-bookings/{booking}/refunds', [EmptyLegFinancialControlador::class, 'providerRefunds'])->whereNumber('booking');
});

Route::prefix('admin')->middleware(['auth.token', 'role:admin'])->group(function () {
    Route::get('/empty-leg-reschedule-proposals', [EmptyLegOperationalControlador::class, 'adminProposals']);
    Route::get('/empty-leg-completions', [EmptyLegOperationalControlador::class, 'adminCompletions']);
    Route::get('/empty-legs/financial-summary', [EmptyLegFinancialControlador::class, 'adminSummary'])->middleware('empty-leg.financial-admin:empty_legs.financial_reports.read');
    Route::get('/empty-leg-payments', [EmptyLegFinancialControlador::class, 'adminPayments'])->middleware('empty-leg.financial-admin:empty_legs.payments.read');
    Route::get('/empty-leg-payments/{payment}', [EmptyLegFinancialControlador::class, 'adminPayment'])->middleware('empty-leg.financial-admin:empty_legs.payments.read');
    Route::get('/empty-leg-refunds', [EmptyLegFinancialControlador::class, 'adminRefunds'])->middleware('empty-leg.financial-admin:empty_legs.refunds.read');
    Route::get('/empty-leg-refunds/{refund}', [EmptyLegFinancialControlador::class, 'adminRefund'])->middleware('empty-leg.financial-admin:empty_legs.refunds.read');
    Route::get('/empty-leg-financial-exceptions', [EmptyLegFinancialControlador::class, 'adminExceptions'])->middleware('empty-leg.financial-admin:empty_legs.exceptions.read');
    Route::get('/empty-leg-financial-exceptions/{exception}', [EmptyLegFinancialControlador::class, 'adminException'])->middleware('empty-leg.financial-admin:empty_legs.exceptions.read');
    Route::get('/charter-payment-exceptions', [EmptyLegFinancialControlador::class, 'charterExceptions'])->middleware('charter.financial-admin');
    Route::post('/charter-payment-exceptions/{exception}/reconcile', [EmptyLegFinancialControlador::class, 'reconcileCharterException'])->whereNumber('exception')->middleware(['charter.financial-admin:reconciliation', 'throttle:12,1']);
    Route::post('/empty-leg-payments/{payment}/refunds', [EmptyLegFinancialControlador::class, 'createRefund'])->middleware(['empty-leg.financial-admin:empty_legs.refunds.create', 'throttle:6,1']);
    Route::post('/empty-leg-payments/{payment}/reconcile', [EmptyLegFinancialControlador::class, 'reconcilePayment'])->middleware(['empty-leg.financial-admin:empty_legs.payments.reconcile', 'throttle:12,1']);
    Route::post('/empty-leg-refunds/{refund}/reconcile', [EmptyLegFinancialControlador::class, 'reconcileRefund'])->middleware(['empty-leg.financial-admin:empty_legs.refunds.reconcile', 'throttle:12,1']);
    Route::post('/empty-leg-financial-exceptions/{exception}/resolve', [EmptyLegFinancialControlador::class, 'resolveException'])->middleware(['empty-leg.financial-admin:empty_legs.exceptions.resolve', 'throttle:6,1']);
});
