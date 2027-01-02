<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterManualPaymentReceipt;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\CharterRefund;
use App\Modelos\ContratoReserva;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Pagos\CharterStripeRefundGateway;
use App\Servicios\Pagos\CharterFinancialSummaryService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CharterFinancialSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_empty_obligation_reports_known_zero_collected_and_full_balance(): void
    {
        $ctx = $this->context();
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame(1599000, $summary['obligation']['amount_minor']);
        $this->assertSame(0, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(1599000, $summary['totals']['contractual_balance_due_minor']);
        $this->assertSame('pending', $summary['financial_status']);
        $this->assertFalse($summary['obligation_financially_covered']);
    }

    public function test_manual_signature_marker_is_not_counted_as_a_payment_or_processing_money(): void
    {
        $ctx = $this->context();
        $this->payment($ctx, ['provider' => 'manual', 'status' => 'pending', 'stripe_payment_intent_id' => null,
            'stripe_checkout_session_id' => null, 'gateway_response' => ['contract_signature_placeholder' => true]]);
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame(0, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(0, $summary['totals']['processing_operations_count']);
        $this->assertSame('marker_pending', $summary['transactions'][0]['status']);
        $this->assertSame(1599000, $summary['totals']['contractual_balance_due_minor']);
    }

    public function test_pending_payment_intent_and_checkout_session_do_not_count_as_received(): void
    {
        foreach (['payment_intent', 'checkout'] as $channel) {
            $ctx = $this->context();
            $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'pending', 'stripe_payment_intent_id' => $channel === 'payment_intent' ? 'pi_pending_'.$ctx['reservation']->id : null,
                'stripe_checkout_session_id' => $channel === 'checkout' ? 'cs_pending_'.$ctx['reservation']->id : null]);
            $this->operation($ctx, $payment, ['channel' => $channel, 'state' => 'pending',
                'stripe_payment_intent_id' => $payment->stripe_payment_intent_id,
                'stripe_checkout_session_id' => $payment->stripe_checkout_session_id]);
            $summary = $this->summary($ctx['reservation']);
            $this->assertSame(0, $summary['totals']['confirmed_collected_minor']);
            $this->assertSame(1, $summary['totals']['processing_operations_count']);
            $this->assertSame('processing', $summary['financial_status']);
        }
    }

    public function test_paid_stripe_payment_and_its_payment_intent_checkout_and_operation_are_counted_once(): void
    {
        $ctx = $this->context();
        $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_same_charge',
            'stripe_checkout_session_id' => 'cs_same_charge', 'gateway_response' => ['charter_operation_id' => 7]]);
        $operation = $this->operation($ctx, $payment, ['id' => 7, 'channel' => 'checkout', 'state' => 'succeeded',
            'stripe_payment_intent_id' => 'pi_same_charge', 'stripe_checkout_session_id' => 'cs_same_charge']);
        $payment->forceFill(['gateway_response' => ['charter_operation_id' => $operation->id]])->save();
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_same_charge',
            'stripe_checkout_session_id' => 'cs_same_charge']);

        $summary = $this->summary($ctx['reservation']);
        $this->assertSame(1599000, $summary['totals']['confirmed_collected_minor']);
        $this->assertCount(1, $summary['transactions']);
        $this->assertSame('covered', $summary['financial_status']);
    }

    public function test_successful_test_simulation_is_visible_but_never_counted_as_commercial_money_or_processing(): void
    {
        $ctx = $this->context();
        $payment = $this->payment($ctx, [
            'status' => 'pending', 'stripe_mode' => 'test', 'livemode' => false,
            'stripe_payment_intent_id' => 'pi_test_simulation_only',
            'gateway_response' => ['stripe_test_result' => [
                'result' => 'simulated_success', 'commercial_settlement' => false,
            ]],
        ]);
        $operation = $this->operation($ctx, $payment, [
            'stripe_mode' => 'test', 'livemode' => false, 'state' => 'succeeded',
            'stripe_payment_intent_id' => 'pi_test_simulation_only',
            'response_payload' => ['test_result' => [
                'result' => 'simulated_success', 'commercial_settlement' => false,
                'amount_received_minor' => 1599000, 'currency' => 'USD',
            ]],
        ]);

        $summary = $this->summary($ctx['reservation']);
        $this->assertSame(0, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(0, $summary['totals']['processing_operations_count']);
        $this->assertSame(1599000, $summary['totals']['contractual_balance_due_minor']);
        $this->assertSame('pending', $summary['financial_status']);
        $this->assertFalse($summary['reconciliation_required']);
        $this->assertSame($operation->id, $summary['test_simulations'][0]['operation_id']);
        $this->assertSame('succeeded', $summary['test_simulations'][0]['status']);
        $this->assertFalse($summary['test_simulations'][0]['commercial_settlement']);
        $this->assertCount(0, $summary['transactions']);

        $clientSummary = $this->withToken(TokenApi::issue($ctx['client'], 'client-summary-test-simulation'))
            ->getJson('/api/v1/cliente/reservas/'.$ctx['reservation']->id.'/financial-summary')
            ->assertOk()
            ->assertJsonPath('financial_summary.financial_status', 'pending')
            ->assertJsonPath('financial_summary.totals.confirmed_collected_minor', 0)
            ->assertJsonPath('financial_summary.totals.contractual_balance_due_minor', 1599000)
            ->assertJsonPath('financial_summary.test_simulations.0.status', 'succeeded')
            ->assertJsonPath('financial_summary.test_simulations.0.amount_minor', 1599000)
            ->assertJsonPath('financial_summary.test_simulations.0.commercial_settlement', false);
        $this->assertArrayNotHasKey('response_payload', $clientSummary->json('financial_summary.test_simulations.0'));
    }

    public function test_completed_live_payment_returns_terminal_authorization_without_allowing_another_charge(): void
    {
        config([
            'financial_environment.environment' => 'live',
            'charter_payments.mode' => 'live',
            'charter_payments.live_payments_enabled' => true,
            'services.stripe.secret' => 'sk_live_charter_authorization_test',
            'services.stripe.publishable' => 'pk_live_charterauthorizationtest',
            'services.stripe.webhook_secret' => 'whsec_live_charter_authorization_test',
            'services.stripe.webhook_secret_mode' => 'live',
        ]);
        $ctx = $this->context();
        $this->payment($ctx, [
            'provider' => 'stripe',
            'status' => 'paid',
            'stripe_mode' => 'live',
            'livemode' => true,
            'stripe_payment_intent_id' => 'pi_live_paid_terminal',
        ]);

        $this->withToken(TokenApi::issue($ctx['client'], 'client-live-payment-terminal'))
            ->getJson('/api/v1/cliente/reservas/'.$ctx['reservation']->id.'/payment-authorization')
            ->assertOk()
            ->assertJsonPath('authorized', false)
            ->assertJsonPath('can_pay', false)
            ->assertJsonPath('payment_mode', 'live')
            ->assertJsonPath('payment_state', 'paid')
            ->assertJsonPath('payment_completed', true)
            ->assertJsonPath('paid_amount_minor', 1599000)
            ->assertJsonPath('balance_due_minor', 0);
    }

    public function test_distinct_paid_stripe_identities_are_both_visible_as_overpayment(): void
    {
        $ctx = $this->context();
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_distinct_one']);
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_distinct_two']);
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame(3198000, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(1599000, $summary['totals']['overpaid_minor']);
        $this->assertTrue($summary['reconciliation_required']);
        $this->assertSame('requires_review', $summary['financial_status']);
        $this->assertCount(2, $summary['transactions']);
    }

    public function test_charter_refunds_are_counted_once_and_pending_refunds_remain_processing(): void
    {
        $ctx = $this->context();
        $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_summary_refund_test']);
        $admin = $this->admin();
        CharterRefund::query()->create(['payment_id' => $payment->id, 'reservation_id' => $ctx['reservation']->id,
            'requested_by' => $admin->id, 'amount_minor' => 350000, 'currency' => 'USD', 'status' => 'succeeded',
            'reason' => 'Verified administrative refund', 'idempotency_key_hash' => hash('sha256', 'refund-ok'),
            'stripe_refund_id' => 're_summary_success', 'confirmed_at' => now()]);
        CharterRefund::query()->create(['payment_id' => $payment->id, 'reservation_id' => $ctx['reservation']->id,
            'requested_by' => $admin->id, 'amount_minor' => 100000, 'currency' => 'USD', 'status' => 'processing',
            'reason' => 'Another refund still processing', 'idempotency_key_hash' => hash('sha256', 'refund-pending')]);

        $summary = $this->summary($ctx['reservation']);
        $this->assertSame(350000, $summary['totals']['confirmed_refunded_minor']);
        $this->assertSame(1249000, $summary['totals']['net_received_minor']);
        $this->assertSame('refund_processing', $summary['refund_status']);
    }

    public function test_administrative_refund_requires_scoped_permission_and_uses_mocked_stripe_idempotently(): void
    {
        $ctx = $this->context();
        $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_refund_endpoint',
            'stripe_mode' => 'test', 'livemode' => false]);
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id],
            'charter_payments.refund_user_ids' => [$admin->id], 'charter_payments.refunds_enabled' => true,
            'services.stripe.secret' => 'sk_test_unit']);
        $gateway = \Mockery::mock(CharterStripeRefundGateway::class);
        $gateway->shouldReceive('createRefund')->once()->withArgs(function ($payload, $key) use ($payment) {
            return $payload['payment_intent'] === $payment->stripe_payment_intent_id
                && $payload['amount'] === 250000 && str_starts_with($key, 'charter-refund-');
        })->andReturnUsing(fn ($payload) => (object) [
            'id' => 're_mock_pending', 'status' => 'pending', 'amount' => 250000, 'currency' => 'usd',
            'livemode' => false, 'metadata' => $payload['metadata'],
        ]);
        $this->app->instance(CharterStripeRefundGateway::class, $gateway);

        $response = $this->withToken(TokenApi::issue($admin, 'refund-admin'))
            ->postJson('/api/v1/admin/charter-finance/payments/'.$payment->id.'/refunds', [
                'amount_minor' => 250000, 'reason' => 'Customer cancellation request',
            ], ['Idempotency-Key' => 'refund-operation-001'])->assertAccepted();
        $response->assertJsonPath('refund.status', 'processing')
            ->assertJsonPath('refund.amount_minor', 250000)
            ->assertJsonMissingPath('refund.client_secret');
        $this->assertDatabaseHas('charter_refunds', ['payment_id' => $payment->id,
            'amount_minor' => 250000, 'status' => 'processing', 'stripe_refund_id' => 're_mock_pending']);
        $this->withToken(TokenApi::issue($admin, 'refund-admin'))
            ->postJson('/api/v1/admin/charter-finance/payments/'.$payment->id.'/refunds', [
                'amount_minor' => 250000, 'reason' => 'Customer cancellation request',
            ], ['Idempotency-Key' => 'refund-operation-001'])->assertAccepted()
            ->assertJsonPath('refund.id', $response->json('refund.id'));
    }

    public function test_refund_cannot_exceed_original_payment_after_successful_refunds(): void
    {
        $ctx = $this->context();
        $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_refund_limit',
            'stripe_mode' => 'test', 'livemode' => false]);
        $admin = $this->admin();
        CharterRefund::query()->create(['payment_id' => $payment->id, 'reservation_id' => $ctx['reservation']->id,
            'requested_by' => $admin->id, 'amount_minor' => 1000000, 'currency' => 'USD', 'status' => 'succeeded',
            'reason' => 'Verified prior refund', 'idempotency_key_hash' => hash('sha256', 'prior-refund-limit')]);
        config(['charter_payments.financial_admin_user_ids' => [$admin->id],
            'charter_payments.refund_user_ids' => [$admin->id], 'charter_payments.refunds_enabled' => true,
            'services.stripe.secret' => 'sk_test_unit']);
        $gateway = \Mockery::mock(CharterStripeRefundGateway::class);
        $gateway->shouldNotReceive('createRefund');
        $this->app->instance(CharterStripeRefundGateway::class, $gateway);
        $this->withToken(TokenApi::issue($admin, 'refund-limit'))
            ->postJson('/api/v1/admin/charter-finance/payments/'.$payment->id.'/refunds', [
                'amount_minor' => 600000, 'reason' => 'Requested above remaining balance',
            ], ['Idempotency-Key' => 'refund-operation-limit'])->assertUnprocessable();
    }

    public function test_stripe_refund_transport_uncertainty_is_persisted_and_retried_with_same_provider_identity(): void
    {
        $ctx = $this->context();
        $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_refund_uncertain',
            'stripe_mode' => 'test', 'livemode' => false]);
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id], 'charter_payments.refund_user_ids' => [$admin->id],
            'charter_payments.refunds_enabled' => true, 'services.stripe.secret' => 'sk_test_unit']);
        $keys = [];
        $gateway = \Mockery::mock(CharterStripeRefundGateway::class);
        $gateway->shouldReceive('createRefund')->twice()->andReturnUsing(function ($payload, $key) use (&$keys) {
            $keys[] = $key;
            if (count($keys) === 1) throw new \RuntimeException('simulated Stripe transport timeout');
            return (object) ['id' => 're_recovered', 'status' => 'succeeded', 'amount' => $payload['amount'], 'currency' => 'usd',
                'livemode' => false, 'metadata' => $payload['metadata']];
        });
        $this->app->instance(CharterStripeRefundGateway::class, $gateway);
        $path = '/api/v1/admin/charter-finance/payments/'.$payment->id.'/refunds';
        $payload = ['amount_minor' => 250000, 'reason' => 'Retry uncertain Stripe refund'];
        $this->withToken(TokenApi::issue($admin, 'refund-recovery'))->postJson($path, $payload,
            ['Idempotency-Key' => 'refund-recovery-operation'])->assertAccepted()->assertJsonPath('refund.status', 'processing');
        $first = CharterRefund::query()->sole();
        $this->withToken(TokenApi::issue($admin, 'refund-recovery'))->postJson($path, $payload,
            ['Idempotency-Key' => 'refund-recovery-operation'])->assertOk()
            ->assertJsonPath('refund.id', $first->id)->assertJsonPath('refund.status', 'succeeded');
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame(1, CharterRefund::query()->count());
    }

    public function test_exception_resolution_requires_matching_retrieved_stripe_evidence_and_audit_context(): void
    {
        $ctx = $this->context();
        $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_abc123',
            'stripe_mode' => 'test', 'livemode' => false]);
        $admin = $this->admin();
        $this->exception($ctx, ['stripe_payment_intent_id' => $payment->stripe_payment_intent_id, 'code' => 'charter_webhook_identity_unresolved']);
        $exception = DB::table('charter_payment_exceptions')->where('stripe_payment_intent_id', $payment->stripe_payment_intent_id)->first();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id],
            'charter_payments.reconciliation_user_ids' => [$admin->id],
            'charter_payments.reconciliation_enabled' => true, 'services.stripe.secret' => 'sk_test_unit']);
        $gateway = \Mockery::mock(CharterStripeRefundGateway::class);
        $gateway->shouldReceive('retrievePaymentIntent')->once()->with('pi_abc123', 'test')
            ->andReturn((object) ['status' => 'succeeded', 'amount_received' => 1599000, 'currency' => 'usd',
                'livemode' => false, 'metadata' => (object) ['financial_product' => 'charter_reservation', 'payment_mode' => 'test']]);
        $this->app->instance(CharterStripeRefundGateway::class, $gateway);

        $this->withToken(TokenApi::issue($admin, 'reconcile-admin'))
            ->postJson('/api/v1/admin/charter-finance/exceptions/'.$exception->id.'/resolve', [
                'reason' => 'Stripe capture verified against the original local payment record.',
            ])->assertOk()->assertJsonPath('resolution.outcome', 'verified_stripe_capture_matches_local_payment');
        $stored = DB::table('charter_payment_exceptions')->where('id', $exception->id)->first();
        $this->assertSame('resolved', $stored->status);
        $this->assertSame($admin->id, data_get(json_decode($stored->details, true), 'resolution.administrator_id'));
        $this->assertSame('open', data_get(json_decode($stored->details, true), 'resolution.previous_status'));
    }

    public function test_manual_refund_requires_its_own_capability_and_private_evidence_without_stripe(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        $receipt = $this->receipt($ctx, ['status' => 'confirmed', 'confirmed_by' => $admin->id, 'confirmed_at' => now()]);
        $payment = $this->payment($ctx, ['provider' => 'manual', 'status' => 'paid', 'stripe_payment_intent_id' => null,
            'stripe_checkout_session_id' => null, 'transaction_reference' => 'manual-receipt:'.$receipt->id,
            'gateway_response' => ['receipt_id' => $receipt->id, 'confirmation_basis' => 'admin_evidence_not_bank_verified']]);
        $receipt->forceFill(['payment_id' => $payment->id])->save();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id],
            'charter_payments.manual_refund_user_ids' => [$admin->id],
            'charter_payments.manual_refunds_enabled' => true]);
        Storage::fake('charter_private');

        $this->withToken(TokenApi::issue($admin, 'manual-refund'))
            ->post('/api/v1/admin/charter-finance/payments/'.$payment->id.'/manual-refunds', [
                'amount_minor' => 125000, 'reason' => 'Bank refund confirmed by administrator',
                'reference' => 'BANK-REFUND-5566', 'evidence' => UploadedFile::fake()->create('refund.pdf', 10, 'application/pdf'),
            ], ['Idempotency-Key' => 'manual-refund-operation-01'])
            ->assertOk()->assertJsonPath('refund.provider', 'manual')
            ->assertJsonPath('refund.status', 'succeeded')
            ->assertJsonPath('refund.manual_reference_last4', '5566')
            ->assertJsonMissingPath('refund.manual_reference_encrypted')
            ->assertJsonMissingPath('refund.evidence_path');

        $refund = CharterRefund::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('manual', $refund->provider);
        $this->assertSame(125000, $refund->amount_minor);
        Storage::disk('charter_private')->assertExists($refund->evidence_path);
        $summary = $this->summary($ctx['reservation']);
        $this->assertSame(125000, $summary['totals']['confirmed_refunded_minor']);
        $this->assertSame(1474000, $summary['totals']['net_received_minor']);
    }

    public function test_manual_confirmed_receipt_counts_admin_confirmed_basis_and_coexisting_stripe_payment_remains_visible(): void
    {
        $ctx = $this->context();
        $receipt = $this->receipt($ctx, ['status' => 'confirmed', 'amount_minor' => 1599000, 'confirmed_by' => $this->admin()->id]);
        $this->payment($ctx, ['provider' => 'manual', 'status' => 'paid', 'transaction_reference' => 'manual-receipt:'.$receipt->id,
            'gateway_response' => ['receipt_id' => $receipt->id, 'confirmation_basis' => 'admin_evidence_not_bank_verified']]);
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_manual_and_stripe']);
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame(3198000, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(1599000, $summary['totals']['overpaid_minor']);
        $this->assertCount(2, $summary['transactions']);
        $manual = collect($summary['transactions'])->firstWhere('source', 'manual_receipt');
        $this->assertSame('manual-receipt:'.$receipt->id, $manual['reference']);
        $this->assertSame($receipt->confirmed_by, $manual['administrator_id']);
    }

    public function test_review_receipt_is_pending_reconciliation_not_collected_and_balance_remains_accounting_due(): void
    {
        $ctx = $this->context();
        $this->receipt($ctx, ['status' => 'review_required', 'amount_minor' => 1599000, 'review_code' => 'evidence_missing']);
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame(0, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(1599000, $summary['totals']['reconciliation_pending_minor']);
        $this->assertSame(1599000, $summary['totals']['contractual_balance_due_minor']);
        $this->assertSame('requires_review', $summary['financial_status']);
        $this->assertFalse($summary['payment_authorization']['authorized']);
        $this->assertContains('MANUAL_PAYMENT_REQUIRES_REVIEW', $summary['payment_authorization']['blocking_reasons']);
    }

    public function test_partial_and_full_refunds_use_webhook_minor_unit_evidence(): void
    {
        $partial = $this->context();
        $this->payment($partial, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_partial',
            'gateway_response' => ['stripe_refund_evidence' => ['status' => 'partial_refund_review', 'amount_minor' => 25055, 'original_amount_minor' => 1599000]]]);
        $this->exception($partial, ['stripe_payment_intent_id' => 'pi_partial', 'amount_minor' => 25055,
            'code' => 'charter_partial_refund_requires_review', 'details' => ['refund_status' => 'succeeded']]);
        $partialSummary = $this->summary($partial['reservation']);
        $this->assertSame(25055, $partialSummary['totals']['confirmed_refunded_minor']);
        $this->assertSame(1573945, $partialSummary['totals']['net_received_minor']);
        $this->assertSame('partially_refunded', $partialSummary['refund_status']);
        $this->assertSame('requires_review', $partialSummary['financial_status']);
        $this->assertSame(25055, $partialSummary['totals']['reconciliation_pending_minor']);
        $this->assertSame(25055, $partialSummary['totals']['contractual_balance_due_minor']);

        $full = $this->context();
        $this->payment($full, ['provider' => 'stripe', 'status' => 'refunded', 'stripe_payment_intent_id' => 'pi_full',
            'gateway_response' => ['stripe_refund_evidence' => ['status' => 'refunded', 'amount_minor' => 1599000, 'original_amount_minor' => 1599000]]]);
        $fullSummary = $this->summary($full['reservation']);
        $this->assertSame(1599000, $fullSummary['totals']['confirmed_collected_minor']);
        $this->assertSame(1599000, $fullSummary['totals']['confirmed_refunded_minor']);
        $this->assertSame(0, $fullSummary['totals']['net_received_minor']);
        $this->assertSame('refunded', $fullSummary['financial_status']);
    }

    public function test_refund_pending_and_failed_exceptions_are_reported_but_not_counted_as_refunds(): void
    {
        foreach (['pending', 'failed'] as $refundStatus) {
            $ctx = $this->context();
            $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_refund_'.$refundStatus]);
            $exceptionId = 'pi_refund_'.$refundStatus;
            $this->exception($ctx, ['stripe_payment_intent_id' => $exceptionId, 'code' => 'charter_refund_event_requires_charge_reconciliation',
                'details' => ['refund_status' => $refundStatus, 'refund_id' => 're_'.$refundStatus]]);
            $summary = $this->summary($ctx['reservation']);
            $this->assertSame(0, $summary['totals']['confirmed_refunded_minor']);
            $this->assertSame('refund_'.$refundStatus, $summary['refund_status']);
            $this->assertSame(1599000, $summary['totals']['confirmed_collected_minor']);
            $this->assertSame($summary['exceptions'][0]['id'], $summary['transactions'][0]['related_exception_ids'][0]);
        }
    }

    public function test_unknown_amount_identity_mismatch_and_currency_discrepancy_are_not_silently_zeroed_or_combined(): void
    {
        $unknown = $this->context();
        $this->payment($unknown, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_unknown_amount', 'amount' => '-1.00']);
        $summary = $this->summary($unknown['reservation']);
        $this->assertNull($summary['totals']['confirmed_collected_minor']);
        $this->assertNull($summary['totals']['reconciliation_pending_minor']);
        $this->assertNull($summary['totals']['contractual_balance_due_minor']);
        $this->assertContains('financial_amount_unknown', $summary['reconciliation_codes']);

        $currency = $this->context();
        $this->payment($currency, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_mxn', 'amount' => '25.55', 'currency' => 'MXN']);
        $summary = $this->summary($currency['reservation']);
        $this->assertSame(0, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(2555, $summary['totals_by_currency']['MXN']['confirmed_collected_minor']);
        $this->assertSame(1599000, $summary['totals']['contractual_balance_due_minor']);
        $this->assertTrue($summary['reconciliation_required']);
    }

    public function test_historical_paid_payment_without_verifiable_identity_is_not_counted(): void
    {
        $ctx = $this->context();
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => null, 'stripe_checkout_session_id' => null]);
        $summary = $this->summary($ctx['reservation']);
        $this->assertSame(0, $summary['totals']['confirmed_collected_minor']);
        $this->assertSame(1599000, $summary['totals']['reconciliation_pending_minor']);
        $this->assertTrue($summary['reconciliation_required']);
    }

    public function test_pending_stripe_payment_without_a_charter_operation_blocks_fresh_payment_authorization(): void
    {
        $ctx = $this->context();
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'pending', 'stripe_payment_intent_id' => 'pi_orphan_pending']);
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame('processing', $summary['financial_status']);
        $this->assertFalse($summary['payment_authorization']['authorized']);
        $this->assertContains('STRIPE_PAYMENT_REQUIRES_RECONCILIATION', $summary['payment_authorization']['blocking_reasons']);
    }

    public function test_uncertain_operation_and_open_exception_are_distinct_and_never_report_authorized_payment(): void
    {
        $ctx = $this->context();
        $this->operation($ctx, null, ['state' => 'uncertain', 'channel' => 'payment_intent']);
        $this->exception($ctx, ['code' => 'charter_webhook_identity_unresolved']);
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame(1, $summary['totals']['processing_operations_count']);
        $this->assertSame('requires_review', $summary['financial_status']);
        $this->assertFalse($summary['payment_authorization']['authorized']);
        $this->assertContains('PAYMENT_OPERATION_ACTIVE_OR_UNCERTAIN', $summary['payment_authorization']['blocking_reasons']);
        $this->assertSame('review_required', $summary['transactions'][0]['status']);
        $this->assertContains('charter_webhook_identity_unresolved', $summary['reconciliation_codes']);
    }

    public function test_contract_pdf_and_operational_state_remain_independent_and_summary_does_not_mutate(): void
    {
        $ctx = $this->context();
        $ctx['reservation']->update(['status' => 'paid']);
        $ctx['flight']->update(['status' => 'payment_confirmed']);
        $ctx['reservation']->contract->forceFill(['terms_snapshot' => [
            ...$ctx['reservation']->commercial_snapshot,
            'commercial_snapshot_hash' => $ctx['reservation']->commercial_snapshot_hash,
            'docusign' => ['signed_pdf_status' => 'pending_retrieval'],
        ], 'docusign_envelope_id' => 'env-summary-verified'])->save();
        $before = [$ctx['reservation']->fresh()->status, $ctx['flight']->fresh()->status];
        $summary = $this->summary($ctx['reservation']);

        $this->assertSame('signed_pdf_pending', $summary['contractual_status']);
        $this->assertTrue($summary['contract']['signature_verified']);
        $this->assertSame('pending_retrieval', $summary['contract']['signed_pdf_status']);
        $this->assertSame('payment_confirmed', $summary['operational_status']);
        $this->assertSame($before, [$ctx['reservation']->fresh()->status, $ctx['flight']->fresh()->status]);
    }

    public function test_cancelled_reservation_status_is_reported_without_being_derived_from_money(): void
    {
        $ctx = $this->context();
        $ctx['reservation']->update(['status' => 'cancelled']);
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_after_cancel']);
        $summary = $this->summary($ctx['reservation']);
        $this->assertSame('reserved', $summary['operational_status']);
        $this->assertSame('cancelled', $summary['reservation_operational_status']);
        $this->assertSame('covered', $summary['financial_status']);
        $this->assertSame('cancelled', $ctx['reservation']->fresh()->status);
    }

    public function test_invalid_commercial_snapshot_returns_null_amounts_not_zero(): void
    {
        $ctx = $this->context();
        $ctx['reservation']->forceFill(['commercial_snapshot_hash' => str_repeat('0', 64)])->save();
        $summary = $this->summary($ctx['reservation']);
        $this->assertNull($summary['obligation']['amount_minor']);
        $this->assertNull($summary['totals']['contractual_balance_due_minor']);
        $this->assertNull($summary['obligation_financially_covered']);
        $this->assertSame('requires_review', $summary['financial_status']);
    }

    public function test_summary_route_requires_financial_permission_and_returns_only_safe_transaction_fields(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        $payment = $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_safe_reference',
            'gateway_response' => ['client_secret' => 'must-not-escape']]);
        $summary = app(CharterFinancialSummaryService::class)->summarize($ctx['reservation']);
        $this->assertSame('pi_safe_reference', $summary['transactions'][0]['reference']);
        $this->assertArrayNotHasKey('client_secret', $summary['transactions'][0]);

        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $response = $this->withToken(TokenApi::issue($admin, 'summary-admin'))
            ->getJson('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/financial-summary')->assertOk();
        $response->assertJsonPath('financial_summary.totals.confirmed_collected_minor', 1599000)
            ->assertJsonMissingPath('financial_summary.transactions.0.client_secret');

        $otherAdmin = $this->admin();
        $this->withToken(TokenApi::issue($otherAdmin, 'summary-no-permission'))
            ->getJson('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/financial-summary')->assertForbidden();
    }

    public function test_client_financial_summary_is_owner_scoped_and_does_not_expose_admin_metadata(): void
    {
        $ctx = $this->context();
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid',
            'stripe_payment_intent_id' => 'pi_client_view',
            'gateway_response' => ['client_secret' => 'must-not-escape']]);

        $response = $this->withToken(TokenApi::issue($ctx['client'], 'client-summary'))
            ->getJson('/api/v1/cliente/reservas/'.$ctx['reservation']->id.'/financial-summary')
            ->assertOk()
            ->assertJsonPath('financial_summary.obligation.amount', '15990.00')
            ->assertJsonPath('financial_summary.totals.confirmed_collected', '15990.00')
            ->assertJsonMissingPath('financial_summary.transactions.0.client_secret')
            ->assertJsonMissingPath('financial_summary.transactions.0.reference')
            ->assertJsonMissingPath('financial_summary.exceptions');

        $this->assertArrayNotHasKey('administrator_id', $response->json('financial_summary.transactions.0'));
        $other = $this->context();
        $this->withToken(TokenApi::issue($ctx['client'], 'client-summary-other'))
            ->getJson('/api/v1/cliente/reservas/'.$other['reservation']->id.'/financial-summary')
            ->assertForbidden();
    }

    public function test_batched_summaries_match_single_reservation_calculation_and_global_indicators_cover_all_filtered_rows(): void
    {
        $first = $this->context(); $second = $this->context();
        $this->payment($first, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_global_paid']);
        $this->payment($second, ['provider' => 'stripe', 'status' => 'pending', 'stripe_payment_intent_id' => 'pi_global_pending']);
        $summaries = app(CharterFinancialSummaryService::class);
        $batch = $summaries->summarizeMany(Reserva::query()->with(['client', 'flightRequest', 'contract'])
            ->whereIn('id', [$first['reservation']->id, $second['reservation']->id])->get());
        $this->assertSame($summaries->summarize($first['reservation']->fresh())['totals'], $batch[$first['reservation']->id]['totals']);

        $admin = $this->admin(); config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $response = $this->withToken(TokenApi::issue($admin, 'global-finance-indicators'))
            ->getJson('/api/v1/admin/charter-finance/indicators?per_page=1')->assertOk();
        $response->assertJsonPath('counts.reservations', 2)
            ->assertJsonPath('currency_totals.USD.contracted_minor', 3198000)
            ->assertJsonPath('currency_totals.USD.collected_minor', 1599000)
            ->assertJsonPath('counts.processing_operations', 1);
        $filtered = $this->withToken(TokenApi::issue($admin, 'global-finance-filtered'))
            ->getJson('/api/v1/admin/charter-finance/indicators?financial_status=covered&per_page=1')->assertOk();
        $filtered->assertJsonPath('counts.reservations', 1)
            ->assertJsonPath('currency_totals.USD.contracted_minor', 1599000);
    }

    public function test_independent_transaction_endpoint_deduplicates_stripe_identity_and_paginates_all_reservations(): void
    {
        $ctx = $this->context();
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_independent_dedupe']);
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_independent_dedupe']);
        $admin = $this->admin(); config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $this->withToken(TokenApi::issue($admin, 'independent-charter-transactions'))
            ->getJson('/api/v1/admin/charter-finance/transactions?per_page=1')
            ->assertOk()->assertJsonPath('transactions.total', 1)
            ->assertJsonPath('transactions.data.0.reservation_id', $ctx['reservation']->id)
            ->assertJsonMissingPath('transactions.data.0.client_secret');
        $other = $this->admin();
        $this->withToken(TokenApi::issue($other, 'unauthorized-charter-transactions'))
            ->getJson('/api/v1/admin/charter-finance/transactions')->assertForbidden();
    }

    public function test_global_indicators_preserve_verified_collection_when_contract_amount_is_unknown(): void
    {
        $ctx = $this->context();
        $ctx['reservation']->forceFill(['commercial_snapshot_hash' => str_repeat('0', 64)])->save();
        $this->payment($ctx, ['provider' => 'stripe', 'status' => 'paid', 'stripe_payment_intent_id' => 'pi_known_paid_unknown_contract']);
        $admin = $this->admin(); config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $response = $this->withToken(TokenApi::issue($admin, 'unknown-global-obligation'))
            ->getJson('/api/v1/admin/charter-finance/indicators')->assertOk();
        $response->assertJsonPath('currency_totals.USD.contracted_minor', null)
            ->assertJsonPath('currency_totals.USD.collected_minor', 1599000)
            ->assertJsonPath('currency_totals.USD.contractual_balance_due_minor', null)
            ->assertJsonPath('counts.unknown_financial_amounts', 1);
    }

    public function test_private_manual_bank_reference_can_filter_transactions_without_being_returned(): void
    {
        $ctx = $this->context();
        $reference = 'PRIVATE-BANK-REF-8831';
        $receipt = $this->receipt($ctx, ['status' => 'confirmed', 'reference_encrypted' => $reference,
            'reference_hash' => hash_hmac('sha256', 'bank_transfer||'.mb_strtolower($reference), (string) config('app.key'))]);
        $payment = $this->payment($ctx, ['provider' => 'manual', 'status' => 'paid', 'stripe_payment_intent_id' => null,
            'stripe_checkout_session_id' => null, 'transaction_reference' => 'manual-receipt:'.$receipt->id,
            'gateway_response' => ['receipt_id' => $receipt->id, 'confirmation_basis' => 'admin_evidence_not_bank_verified']]);
        $receipt->forceFill(['payment_id' => $payment->id])->save();
        config(['charter_payments.financial_admin_user_ids' => [$receipt->created_by]]);
        $response = $this->withToken(TokenApi::issue(Usuario::query()->findOrFail($receipt->created_by), 'private-reference-search'))
            ->getJson('/api/v1/admin/charter-finance/transactions?reference='.urlencode($reference))->assertOk();
        $response->assertJsonPath('transactions.total', 1)
            ->assertJsonPath('transactions.data.0.reference', 'manual-receipt:'.$receipt->id)
            ->assertJsonMissing(['reference' => $reference]);
    }

    private function summary(Reserva $reservation): array
    {
        return app(CharterFinancialSummaryService::class)->summarize($reservation->fresh());
    }

    private function payment(array $ctx, array $overrides = []): Pago
    {
        return Pago::query()->create(array_replace([
            'user_id' => $ctx['client']->id, 'reservation_id' => $ctx['reservation']->id,
            'flight_request_id' => $ctx['flight']->id, 'payment_type' => 'reservation', 'amount' => '15990.00',
            'currency' => 'USD', 'provider' => 'stripe', 'status' => 'paid',
            'stripe_payment_intent_id' => 'pi_summary_'.$ctx['reservation']->id.'_'.bin2hex(random_bytes(3)),
            'stripe_mode' => ($overrides['provider'] ?? 'stripe') === 'stripe' ? 'live' : null,
            'livemode' => ($overrides['provider'] ?? 'stripe') === 'stripe' ? true : null,
        ], $overrides));
    }

    private function operation(array $ctx, ?Pago $payment, array $overrides = []): CharterPaymentOperation
    {
        return CharterPaymentOperation::query()->create(array_replace([
            'reservation_id' => $ctx['reservation']->id, 'flight_request_id' => $ctx['flight']->id,
            'user_id' => $ctx['client']->id, 'payment_id' => $payment?->id,
            'obligation_fingerprint' => hash('sha256', 'summary'.$ctx['reservation']->id.random_bytes(4)),
            'channel' => 'payment_intent', 'state' => 'pending', 'generation' => 1,
            'stripe_idempotency_key' => 'summary-'.$ctx['reservation']->id.'-'.bin2hex(random_bytes(5)),
            'amount_minor' => 1599000, 'currency' => 'USD', 'request_payload' => [],
        ], $overrides));
    }

    private function receipt(array $ctx, array $overrides = []): CharterManualPaymentReceipt
    {
        $admin = $this->admin();
        return CharterManualPaymentReceipt::query()->create(array_replace([
            'reservation_id' => $ctx['reservation']->id, 'flight_request_id' => $ctx['flight']->id,
            'created_by' => $admin->id, 'method' => 'bank_transfer', 'amount_minor' => 1599000,
            'currency' => 'USD', 'received_at' => now(), 'status' => 'review_required',
            'idempotency_key_hash' => hash('sha256', bin2hex(random_bytes(8))), 'payload_hash' => hash('sha256', bin2hex(random_bytes(8))),
            'reference_hash' => hash('sha256', bin2hex(random_bytes(8))),
        ], $overrides));
    }

    private function exception(array $ctx, array $overrides = []): void
    {
        $data = array_replace([
            'reservation_id' => $ctx['reservation']->id, 'flight_request_id' => $ctx['flight']->id,
            'stripe_payment_intent_id' => 'pi_exception_'.$ctx['reservation']->id.'_'.bin2hex(random_bytes(3)),
            'amount_minor' => 1599000, 'currency' => 'USD', 'status' => 'open',
            'stripe_mode' => 'test', 'livemode' => false,
            'code' => 'charter_test_exception', 'details' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ], $overrides);
        $data['details'] = json_encode($data['details']);
        DB::table('charter_payment_exceptions')->insert($data);
    }

    private function admin(): Usuario
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        return $admin;
    }

    private function context(): array
    {
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $providerUser = Usuario::factory()->create(['role' => Usuario::ROLE_PROVIDER, 'status' => 'active']);
        $provider = Proveedor::query()->create(['user_id' => $providerUser->id, 'company_name' => 'Summary provider', 'commercial_name' => 'Summary provider', 'approval_status' => 'approved']);
        $aircraft = Aeronave::query()->create(['provider_id' => $provider->id, 'model' => 'Citation', 'registration' => 'XS-'.strtoupper(substr(uniqid(), -7)),
            'capacity' => 6, 'base_airport' => 'MMMX', 'range_km' => 2500, 'speed_kmh' => 700, 'hourly_rate' => 5000, 'status' => 'active', 'currency' => 'USD']);
        $flight = SolicitudVuelo::query()->create(['client_id' => $client->id, 'origin' => 'MMMX', 'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(5), 'passengers' => 2, 'trip_type' => 'one_way', 'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id, 'final_price' => 15990, 'currency' => 'USD', 'status' => 'reserved', 'workflow_status' => 'contract_signed', 'payment_status' => 'pending']);
        $reservation = Reserva::query()->create(['client_id' => $client->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flight->id, 'reservation_code' => 'SUMMARY-'.$flight->id, 'status' => 'pending_payment', 'total_amount' => '15990.00', 'currency' => 'USD']);
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing($reservation);
        $contract = ContratoReserva::query()->create(['reservation_id' => $reservation->id, 'contract_code' => 'CTR-SUMMARY-'.$reservation->id,
            'status' => 'completed', 'docusign_status' => 'completed', 'completed_at' => now(), 'signed_at' => now(),
            'terms_snapshot' => [...$reservation->commercial_snapshot, 'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash]]);
        return compact('client', 'providerUser', 'provider', 'aircraft', 'flight', 'reservation', 'contract');
    }
}
