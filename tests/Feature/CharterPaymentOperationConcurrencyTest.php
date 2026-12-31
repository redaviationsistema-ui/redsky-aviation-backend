<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\CharterRefund;
use App\Modelos\Cotizacion;
use App\Modelos\ContratoReserva;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Servicios\Pagos\CharterPaymentOperationService;
use App\Servicios\Pagos\CharterManualPaymentService;
use App\Servicios\Pagos\CharterRefundService;
use App\Servicios\Pagos\CharterStripeRefundGateway;
use App\Servicios\Contratos\ContratoReservaServicio;
use App\Servicios\Contratos\DocuSignServicio;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Support\TestDatabaseIsolationGuard;
use Tests\TestCase;

class CharterPaymentOperationConcurrencyTest extends TestCase
{
    /** @var array<int, array<string, int>> */
    private array $syntheticReservationContexts = [];

    /** @var array<int, string> */
    private array $syntheticTemporaryDirectories = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'charter_payments.payment_writes_enabled' => true,
            'charter_payments.live_payments_enabled' => true,
        ]);
        $this->bindSyntheticLiveModeResolver();
    }

    protected function tearDown(): void
    {
        $cleanupErrors = [];
        foreach (array_reverse($this->syntheticReservationContexts) as $context) {
            try {
                $this->deleteReservationContext($context);
            } catch (\Throwable $exception) {
                $cleanupErrors[] = $exception->getMessage();
            }
        }
        foreach (array_reverse($this->syntheticTemporaryDirectories) as $directory) {
            try {
                $this->removeSyntheticDirectory($directory);
            } catch (\Throwable $exception) {
                $cleanupErrors[] = $exception->getMessage();
            }
        }

        parent::tearDown();

        if ($cleanupErrors !== []) {
            throw new \RuntimeException('Synthetic Charter fixture cleanup failed: '.implode('; ', $cleanupErrors));
        }
    }

    public function test_independent_processes_share_one_operation_and_lock_out_a_second_channel(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            self::markTestSkipped('This concurrency test requires the isolated PostgreSQL profile.');
        }
        if (! function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required to create simultaneous independent PHP processes.');
        }

        $sameChannel = $this->createReservationContext('A2-SAME');
        $sameResults = $this->race([
            ['ids' => $sameChannel, 'channel' => 'checkout', 'marker' => 'worker-a'],
            ['ids' => $sameChannel, 'channel' => 'checkout', 'marker' => 'worker-b'],
        ]);
        self::assertCount(2, $sameResults);
        self::assertCount(0, array_filter($sameResults, fn (array $result) => isset($result['conflict']) || ! array_key_exists('should_call_stripe', $result)));
        self::assertTrue($sameResults[0]['should_call_stripe']);
        self::assertTrue($sameResults[1]['should_call_stripe']);
        self::assertSame($sameResults[0]['operation_id'], $sameResults[1]['operation_id']);
        self::assertSame($sameResults[0]['idempotency_key'], $sameResults[1]['idempotency_key']);
        self::assertSame($sameResults[0]['request_payload'], $sameResults[1]['request_payload']);
        self::assertSame(1, Pago::query()->where('reservation_id', $sameChannel['reservation_id'])->count());

        $crossChannel = $this->createReservationContext('A2-CROSS');
        $crossResults = $this->race([
            ['ids' => $crossChannel, 'channel' => 'checkout', 'marker' => 'worker-checkout'],
            ['ids' => $crossChannel, 'channel' => 'payment_intent', 'marker' => 'worker-intent'],
        ]);
        self::assertCount(1, array_filter($crossResults, fn (array $result) => isset($result['conflict'])));
        self::assertCount(1, array_filter($crossResults, fn (array $result) => ! isset($result['conflict'])));
        self::assertSame(1, \App\Modelos\CharterPaymentOperation::query()->where('reservation_id', $crossChannel['reservation_id'])->count());
        self::assertSame(1, Pago::query()->where('reservation_id', $crossChannel['reservation_id'])->count());

        $this->deleteReservationContext($sameChannel);
        $this->deleteReservationContext($crossChannel);
    }

    public function test_synthetic_fixture_cleanup_runs_after_a_controlled_exception(): void
    {
        $context = $this->createReservationContext('A6-CLEANUP-EXCEPTION');
        $reservationId = $context['reservation_id'];

        try {
            try {
                throw new \RuntimeException('controlled fixture failure');
            } catch (\RuntimeException $exception) {
                self::assertSame('controlled fixture failure', $exception->getMessage());
            }
        } finally {
            $this->deleteReservationContext($context);
        }

        $this->assertDatabaseMissing('reservations', ['id' => $reservationId]);
    }

    public function test_independent_webhook_workers_converge_on_one_charter_payment(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            self::markTestSkipped('This webhook concurrency test requires isolated PostgreSQL.');
        }
        if (! function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required to create simultaneous independent PHP processes.');
        }
        $ids = $this->createReservationContext('A3-WEBHOOK');
        [$operation, $payment] = $this->createPendingPayment($ids, 'pi_a3_concurrent');
        $results = $this->raceWebhook([
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id, 'event_id' => 'evt_a3_concurrent_a'],
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id, 'event_id' => 'evt_a3_concurrent_b'],
        ]);
        self::assertSame([true, true], array_values($results));
        self::assertSame('succeeded', $operation->fresh()->state);
        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->where('status', 'paid')->count());
        $this->deleteReservationContext($ids);
    }

    public function test_concurrent_scope_mismatch_webhooks_create_one_review_exception(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('Concurrent exception persistence requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A3-EXCEPTION-RACE');
        [$operation, $payment] = $this->createPendingPayment($ids, 'pi_a3_exception_race');
        $results = $this->raceWebhook([
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_exception_scope_a', 'mode' => 'test', 'livemode' => false],
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_exception_scope_b', 'mode' => 'test', 'livemode' => false],
        ]);

        self::assertSame([true, true], array_values($results));
        self::assertSame(1, DB::table('charter_payment_exceptions')->where('stripe_payment_intent_id', 'pi_a3_exception_race')->count());
        $exception = DB::table('charter_payment_exceptions')->where('stripe_payment_intent_id', 'pi_a3_exception_race')->first();
        self::assertSame('test', $exception->stripe_mode);
        self::assertFalse((bool) $exception->livemode);
        self::assertSame('open', $exception->status);
        self::assertSame('pending', $payment->fresh()->status);
        self::assertSame('pending', $operation->fresh()->state);
        $this->deleteReservationContext($ids);
    }

    public function test_concurrent_failed_and_successful_events_cannot_leave_payment_failed(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('This concurrency test requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A3-MIXED-EVENTS');
        [$operation, $payment] = $this->createPendingPayment($ids, 'pi_a3_concurrent');

        $this->raceWebhook([
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_mixed_failed', 'event_type' => 'payment_intent.payment_failed'],
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_mixed_succeeded', 'event_type' => 'payment_intent.succeeded'],
        ]);

        self::assertSame('succeeded', $operation->fresh()->state);
        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame('paid', SolicitudVuelo::query()->findOrFail($ids['flight_request_id'])->payment_status);
        self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->where('status', 'paid')->count());
        $this->deleteReservationContext($ids);
    }

    public function test_independent_docusign_completions_create_one_financial_placeholder(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('DocuSign concurrency requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A4-DOCUSIGN-DUPLICATE');
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing(
            Reserva::query()->findOrFail($ids['reservation_id'])
        );
        $contract = $this->createSignedContractContext($ids, $reservation, 'env-a4-duplicate');

        $this->raceWebhook([
            ['ids' => $ids, 'action' => 'docusign', 'contract_id' => $contract->id, 'envelope_id' => 'env-a4-duplicate'],
            ['ids' => $ids, 'action' => 'docusign', 'contract_id' => $contract->id, 'envelope_id' => 'env-a4-duplicate'],
        ]);

        self::assertSame('completed', $contract->fresh()->docusign_status);
        self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->count());
        self::assertSame(0, CharterPaymentOperation::query()->where('reservation_id', $ids['reservation_id'])->count());
        $this->deleteReservationContext($ids);
    }

    public function test_docusign_completion_racing_stripe_success_preserves_one_paid_obligation(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('DocuSign/Stripe concurrency requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A4-DOCUSIGN-STRIPE');
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing(
            Reserva::query()->findOrFail($ids['reservation_id'])
        );
        $contract = $this->createSignedContractContext($ids, $reservation, 'env-a4-stripe-race');
        [$operation, $payment] = $this->createPendingPayment($ids, 'pi_a4_race');

        $this->raceWebhook([
            ['ids' => $ids, 'action' => 'docusign', 'contract_id' => $contract->id, 'envelope_id' => 'env-a4-stripe-race'],
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id, 'event_id' => 'evt_a4_race'],
        ]);

        self::assertSame('completed', $contract->fresh()->docusign_status);
        self::assertSame('succeeded', $operation->fresh()->state);
        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->where('status', 'paid')->count());
        self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->count());
        $this->deleteReservationContext($ids);
    }

    public function test_independent_manual_confirmation_races_with_payment_intent_and_checkout_acquisition(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('Manual/Stripe concurrency requires isolated PostgreSQL and pcntl.');
        }
        foreach (['payment_intent', 'checkout'] as $channel) {
            $ids = $this->createManualRaceContext('A5-'.$channel);
            $evidenceRoot = sys_get_temp_dir().'/charter-manual-evidence-'.bin2hex(random_bytes(8));
            mkdir($evidenceRoot, 0700);
            $evidenceFile = $evidenceRoot.'/receipt.pdf';
            file_put_contents($evidenceFile, "%PDF-1.4\nA5 isolated concurrency evidence\n");
            $this->race([
                ['action' => 'manual', 'ids' => $ids, 'admin_id' => $ids['admin_id'], 'evidence_file' => $evidenceFile, 'private_root' => $evidenceRoot.'/private', 'key' => 'manual-race-'.$channel.'-123'],
                ['action' => 'acquire', 'ids' => $ids, 'channel' => $channel, 'marker' => 'stripe-'.$channel],
            ]);
            $operationCount = CharterPaymentOperation::query()->where('reservation_id', $ids['reservation_id'])->count();
            $receipt = \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ids['reservation_id'])->sole();
            if ($operationCount === 0) {
                self::assertSame('confirmed', $receipt->status);
                self::assertSame('manual', Pago::query()->where('reservation_id', $ids['reservation_id'])->sole()->provider);
            } else {
                self::assertSame('review_required', $receipt->status);
                self::assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ids['reservation_id'], 'status' => 'open']);
            }
            self::assertLessThanOrEqual(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->where('status', 'paid')->count());
            $this->deleteReservationContext($ids);
            File::deleteDirectory($evidenceRoot);
        }
    }

    public function test_two_independent_admins_cannot_confirm_the_same_manual_receipt_twice(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('Two-admin concurrency requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createManualRaceContext('A5-TWO-ADMINS');
        $secondAdmin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $secondAdmin->syncRoles(['admin'], 'admin');
        $evidenceRoot = null;
        try {
            $evidenceRoot = sys_get_temp_dir().'/charter-manual-admin-race-'.bin2hex(random_bytes(8));
            mkdir($evidenceRoot, 0700);
            $evidenceFile = $evidenceRoot.'/receipt.pdf';
            file_put_contents($evidenceFile, "%PDF-1.4\nSame transfer receipt\n");
            $this->race([
                ['action' => 'manual', 'ids' => $ids, 'admin_id' => $ids['admin_id'], 'evidence_file' => $evidenceFile, 'private_root' => $evidenceRoot.'/private', 'key' => 'manual-admin-a-123'],
                ['action' => 'manual', 'ids' => $ids, 'admin_id' => $secondAdmin->id, 'evidence_file' => $evidenceFile, 'private_root' => $evidenceRoot.'/private', 'key' => 'manual-admin-b-123'],
            ]);
            self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->where('provider', 'manual')->where('status', 'paid')->count());
            self::assertSame(1, \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ids['reservation_id'])->where('status', 'confirmed')->count());
            self::assertSame(1, \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ids['reservation_id'])->where('status', 'review_required')->count());
            self::assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ids['reservation_id'], 'status' => 'open']);
        } finally {
            $this->deleteReservationContext($ids);
            Usuario::query()->whereKey($secondAdmin->id)->delete();
            if ($evidenceRoot) File::deleteDirectory($evidenceRoot);
        }
    }

    public function test_two_independent_admin_refunds_cannot_reserve_more_than_the_original_capture(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('Concurrent Charter refunds require isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('C-REFUND-RACE');
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        [$operation, $payment] = $this->createPendingPayment($ids, 'pi_charter_refund_race');
        $payment->forceFill(['status' => 'paid'])->save();

        try {
            $results = $this->race([
                ['action' => 'refund', 'ids' => $ids, 'payment_id' => $payment->id, 'admin_id' => $admin->id, 'key' => 'charter-refund-race-a'],
                ['action' => 'refund', 'ids' => $ids, 'payment_id' => $payment->id, 'admin_id' => $admin->id, 'key' => 'charter-refund-race-b'],
            ]);
            self::assertCount(1, array_filter($results, fn ($result) => ($result['status'] ?? null) === 'processing'));
            self::assertCount(1, array_filter($results, fn ($result) => ($result['status'] ?? null) === 409));
            self::assertSame(1, CharterRefund::query()->where('payment_id', $payment->id)->count());
            self::assertSame(1200000, (int) CharterRefund::query()->where('payment_id', $payment->id)->sum('amount_minor'));
        } finally {
            $this->deleteReservationContext($ids);
            Usuario::query()->whereKey($admin->id)->delete();
        }
    }

    public function test_independent_manual_receipt_races_stripe_webhook_without_hiding_late_charge(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('Manual/webhook concurrency requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createManualRaceContext('A5-WEBHOOK');
        [$operation, $payment] = $this->createPendingPayment($ids, 'pi_a5_race');
        $evidenceRoot = sys_get_temp_dir().'/charter-manual-webhook-'.bin2hex(random_bytes(8));
        mkdir($evidenceRoot, 0700);
        $evidenceFile = $evidenceRoot.'/receipt.pdf';
        file_put_contents($evidenceFile, "%PDF-1.4\nA5 webhook race evidence\n");
        $this->raceWebhook([
            ['ids' => $ids, 'action' => 'manual', 'admin_id' => $ids['admin_id'], 'evidence_file' => $evidenceFile, 'private_root' => $evidenceRoot.'/private', 'key' => 'manual-webhook-race-123'],
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a5_manual_race', 'delay_ms' => 150],
        ]);
        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame('review_required', \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ids['reservation_id'])->sole()->status);
        self::assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ids['reservation_id'], 'code' => 'charter_manual_and_stripe_payments_both_received', 'status' => 'open']);
        self::assertSame('payment_review_required', $ids['reservation_id'] ? Reserva::findOrFail($ids['reservation_id'])->status : null);
        $this->deleteReservationContext($ids);
        File::deleteDirectory($evidenceRoot);
    }

    public function test_independent_http_docusign_webhook_deliveries_are_idempotent(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('HTTP DocuSign concurrency requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A4-HTTP-DOCUSIGN');
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing(
            Reserva::query()->findOrFail($ids['reservation_id'])
        );
        $contract = $this->createSignedContractContext($ids, $reservation, 'env-a4-http-race');
        $storageRoot = sys_get_temp_dir().'/a4-docusign-storage-'.bin2hex(random_bytes(8));
        if (! mkdir($storageRoot, 0700, true) && ! is_dir($storageRoot)) {
            throw new \RuntimeException('Could not prepare temporary fake storage root.');
        }
        $this->syntheticTemporaryDirectories[] = $storageRoot;

        $workers = [
            ['ids' => $ids, 'action' => 'http_docusign', 'contract_id' => $contract->id,
                'envelope_id' => 'env-a4-http-race', 'storage_root' => $storageRoot, 'event_id' => 'evt_a4_http_completed'],
            ['ids' => $ids, 'action' => 'http_docusign', 'contract_id' => $contract->id,
                'envelope_id' => 'env-a4-http-race', 'storage_root' => $storageRoot, 'event_id' => 'evt_a4_http_completed'],
        ];
        $results = $this->raceWebhook($workers);

        self::assertCount(2, $results);
        self::assertSame([200, 200], array_column($results, 'http_status'));
        self::assertCount(2, array_unique(array_column($results, 'process_id')));
        self::assertCount(2, array_unique(array_column($results, 'postgres_backend_pid')));
        self::assertGreaterThanOrEqual(1, array_sum(array_column($results, 'signer_verification_calls')));
        self::assertTrue($results[0]['body']['success']);
        self::assertTrue($results[1]['body']['success']);
        self::assertSame('completed', $contract->fresh()->docusign_status);
        self::assertNotNull($contract->fresh()->completed_at);
        self::assertSame(1, ContratoReserva::query()->where('reservation_id', $ids['reservation_id'])->count());
        self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->count());
        self::assertSame(0, CharterPaymentOperation::query()->where('reservation_id', $ids['reservation_id'])->count());
        self::assertNotEmpty($contract->fresh()->signed_pdf_path);
        self::assertFileExists($storageRoot.'/'.$contract->fresh()->signed_pdf_path);
        self::assertSame('%PDF-concurrent-http-completion', file_get_contents($storageRoot.'/'.$contract->fresh()->signed_pdf_path));
        self::assertSame(1, DB::table('audit_logs')->where('entity', 'reservation_contract')
            ->where('entity_id', (string) $contract->id)->where('action', 'docusign_contract_completed')->count());
        self::assertSame(1, DB::table('audit_logs')->where('entity', 'reservation_contract')
            ->where('entity_id', (string) $contract->id)->where('action', 'docusign_completed_duplicate')->count());

        $this->removeSyntheticDirectory($storageRoot);
        $this->forgetSyntheticDirectory($storageRoot);
        $this->deleteReservationContext($ids);
    }

    private function createSignedContractContext(array $ids, Reserva $reservation, string $envelopeId): ContratoReserva
    {
        return ContratoReserva::query()->create([
            'reservation_id' => $reservation->id,
            'contract_code' => 'A4-CONTRACT-'.$reservation->id,
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => $envelopeId,
            'signer_name' => 'Concurrency Client', 'signer_email' => 'client@example.test',
            'client_user_id' => 'client-'.$ids['user_id'],
            'terms_snapshot' => [...$reservation->commercial_snapshot,
                'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash],
        ]);
    }

    public function test_concurrent_webhook_and_late_create_response_preserve_terminal_payment(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('This concurrency test requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A3-LATE-CREATE');
        [$operation, $payment] = $this->createPendingPayment($ids, 'pi_a3_concurrent', false);

        $this->raceWebhook([
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_during_create', 'action' => 'webhook'],
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_late_create_response', 'action' => 'complete'],
        ]);

        self::assertSame('succeeded', $operation->fresh()->state);
        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame('pi_a3_concurrent', $operation->fresh()->stripe_payment_intent_id);
        self::assertSame(1, Pago::query()->where('reservation_id', $ids['reservation_id'])->where('status', 'paid')->count());
        $this->deleteReservationContext($ids);
    }

    public function test_webhook_racing_uncertain_operation_recovery_keeps_one_generation(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('This concurrency test requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A3-RECOVERY-RACE');
        $reservation = Reserva::query()->findOrFail($ids['reservation_id']);
        $flight = SolicitudVuelo::query()->findOrFail($ids['flight_request_id']);
        $acquired = app(CharterPaymentOperationService::class)->acquire(
            $reservation, $flight, $ids['user_id'], 'payment_intent', 1599000, 'USD', []
        );
        self::assertArrayNotHasKey('conflict', $acquired, 'Payment acquisition rejected: '.($acquired['conflict'] ?? ''));
        self::assertArrayHasKey('operation', $acquired, 'Payment acquisition did not return an approved operation.');
        self::assertTrue($acquired['should_call_stripe'] ?? false, 'Payment acquisition was not approved for the synthetic Stripe call.');
        $operation = $acquired['operation'];
        $operation->forceFill(['state' => 'uncertain', 'stripe_payment_intent_id' => 'pi_a3_concurrent',
            'last_attempt_at' => now()->subHour()])->save();
        $payment = Pago::query()->findOrFail($operation->payment_id);
        $payment->update(['stripe_payment_intent_id' => 'pi_a3_concurrent']);

        $this->raceWebhook([
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_recovery_race', 'action' => 'webhook'],
            ['ids' => $ids, 'operation_id' => $operation->id, 'payment_id' => $payment->id,
                'event_id' => 'evt_a3_recover_during_webhook', 'action' => 'acquire', 'channel' => 'payment_intent'],
        ]);

        self::assertSame('succeeded', $operation->fresh()->state);
        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame(1, CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->count());
        self::assertSame(1, Pago::query()->where('reservation_id', $reservation->id)->count());
        $this->deleteReservationContext($ids);
    }

    public function test_old_cancellation_racing_new_generation_evaluation_is_serialized(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('This concurrency test requires isolated PostgreSQL and pcntl.');
        }
        $ids = $this->createReservationContext('A3-GENERATION-RACE');
        $reservation = Reserva::query()->findOrFail($ids['reservation_id']);
        $flight = SolicitudVuelo::query()->findOrFail($ids['flight_request_id']);
        $acquired = app(CharterPaymentOperationService::class)->acquire(
            $reservation, $flight, $ids['user_id'], 'payment_intent', 1599000, 'USD', []
        );
        self::assertArrayNotHasKey('conflict', $acquired, 'Payment acquisition rejected: '.($acquired['conflict'] ?? ''));
        self::assertArrayHasKey('operation', $acquired, 'Payment acquisition did not return an approved operation.');
        self::assertTrue($acquired['should_call_stripe'] ?? false, 'Payment acquisition was not approved for the synthetic Stripe call.');
        $oldOperation = $acquired['operation'];
        $oldOperation->forceFill(['state' => 'confirmed_not_chargeable',
            'stripe_payment_intent_id' => 'pi_a3_concurrent', 'safe_retry_evidence' => 'payment_intent_canceled'])->save();
        $oldPayment = Pago::query()->findOrFail($oldOperation->payment_id);
        $oldPayment->update(['stripe_payment_intent_id' => 'pi_a3_concurrent', 'status' => 'cancelled']);

        $this->raceWebhook([
            ['ids' => $ids, 'operation_id' => $oldOperation->id, 'payment_id' => $oldPayment->id,
                'event_id' => 'evt_a3_old_cancel_generation_race', 'event_type' => 'payment_intent.canceled'],
            ['ids' => $ids, 'operation_id' => $oldOperation->id, 'payment_id' => $oldPayment->id,
                'event_id' => 'evt_a3_new_generation_evaluation', 'action' => 'acquire', 'channel' => 'payment_intent'],
        ]);

        $operations = CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->orderBy('generation')->get();
        self::assertCount(2, $operations);
        self::assertSame('confirmed_not_chargeable', $operations[0]->state);
        self::assertSame(2, (int) $operations[1]->generation);
        self::assertSame('creating', $operations[1]->state);
        self::assertSame(1, $operations->whereIn('state', ['creating', 'uncertain', 'pending'])->count());
        self::assertSame(2, Pago::query()->where('reservation_id', $reservation->id)->count());
        $this->deleteReservationContext($ids);
    }

    private function raceWebhook(array $workers): array
    {
        $directory = sys_get_temp_dir().'/charter-webhook-race-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->syntheticTemporaryDirectories[] = $directory;
        $barrier = $directory.'/go';
        $children = [];
        // Do not fork while the parent owns a live PDO socket. A fork duplicates the
        // client descriptor, so child disconnects can corrupt the parent's protocol.
        DB::disconnect('pgsql');
        foreach ($workers as $index => $worker) {
            $pid = pcntl_fork();
            if ($pid === -1) throw new \RuntimeException('Unable to fork webhook worker.');
            if ($pid === 0) {
                try {
                    putenv('CHARTER_PAYMENT_WRITES_ENABLED=true');
                    DB::disconnect('pgsql'); DB::purge('pgsql');
                    $application = require base_path('bootstrap/app.php');
                    \Illuminate\Support\Facades\Facade::clearResolvedInstances();
                    \Illuminate\Support\Facades\Facade::setFacadeApplication($application);
                    $application->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    $this->attachIndependentPostgresSession();
                    config(['charter_payments.payment_writes_enabled' => true, 'charter_payments.live_payments_enabled' => true]);
                    TestDatabaseIsolationGuard::assertAllowed(app()->environment(), config('database'), getenv('A1_PGSQL_ISOLATED') ?: null,
                        getenv('PHASE_G_PGSQL_ISOLATED') ?: null, getenv('EMPTY_LEG_CONCURRENCY_ISOLATED') ?: null, getenv('KEVIN_PGSQL_ISOLATED') ?: null);
                    app()->instance(\App\Servicios\Pagos\CharterStripeModeResolver::class, new class extends \App\Servicios\Pagos\CharterStripeModeResolver
                    {
                        public function forNewOperation(Reserva $reservation, int $userId): array { return ['mode' => 'live', 'livemode' => true, 'authorization_id' => null]; }
                        public function forStoredOperation(CharterPaymentOperation $operation, bool $requireActiveTestAuthorization = false): array
                        { return ['mode' => (string) $operation->stripe_mode, 'livemode' => (bool) $operation->livemode, 'authorization_id' => null]; }
                    });
                    $identity = DB::connection('pgsql')->selectOne('SELECT current_database() db, current_user usr, host(inet_server_addr()) host, inet_server_port() port, current_setting(\'data_directory\') data_dir, pg_backend_pid() backend_pid');
                    $kevinTarget = getenv('KEVIN_PGSQL_ISOLATED') === '1';
                    $identityAllowed = $kevinTarget
                        ? $identity->db === 'uber_aviones_kevin_test' && $identity->usr === 'kevin_test'
                            && (int) $identity->port === 5432 && $identity->data_dir === '/var/lib/postgresql/data'
                        : $identity->db === 'empty_legs_8a_concurrency' && $identity->usr === 'empty_legs_concurrency_test'
                            && $identity->host === '127.0.0.1' && (int) $identity->port === 55439
                            && str_starts_with($identity->data_dir, '/tmp/skygroup-empty-leg-concurrency.');
                    if (! $identityAllowed) {
                        throw new \RuntimeException('Webhook worker connected to an unexpected database.');
                    }
                    file_put_contents($directory.'/ready-'.$index, 'ready');
                    $deadline = microtime(true) + 10;
                    while (! file_exists($barrier) && microtime(true) < $deadline) usleep(10000);
                    if (! file_exists($barrier)) throw new \RuntimeException('Webhook barrier timed out.');
                    if (($worker['delay_ms'] ?? 0) > 0) usleep((int) $worker['delay_ms'] * 1000);
                    if (($worker['action'] ?? 'webhook') === 'http_docusign') {
                        config()->set('services.docusign.webhook_secret', 'docusign-http-concurrency-secret');
                        $signerVerificationCalls = 0;
                        $docuSign = Mockery::mock(DocuSignServicio::class);
                        $docuSign->shouldReceive('verificarEnvelopeCompletado')->zeroOrMoreTimes()
                            ->andReturnUsing(function () use (&$signerVerificationCalls): bool {
                                $signerVerificationCalls++;
                                return true;
                            });
                        $docuSign->shouldReceive('descargarPdfCombinado')->zeroOrMoreTimes()->andReturn('%PDF-concurrent-http-completion');
                        app()->instance(DocuSignServicio::class, $docuSign);
                        Storage::set('charter_private', Storage::build(['driver' => 'local', 'root' => $worker['storage_root']]));
                        $event = ['eventId' => $worker['event_id'], 'data' => [
                            'envelopeId' => $worker['envelope_id'], 'status' => 'completed',
                            'completedDateTime' => now()->toIso8601String(),
                        ]];
                        $body = json_encode($event, JSON_THROW_ON_ERROR);
                        $signature = base64_encode(hash_hmac('sha256', $body,
                            'docusign-http-concurrency-secret', true));
                        $request = Request::create('/api/v1/public/docusign/webhook', 'POST', [], [], [], [
                            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DOCUSIGN_SIGNATURE_1' => $signature,
                        ], $body);
                        $kernel = app(HttpKernel::class);
                        $httpResponse = $kernel->handle($request);
                        $result = [
                            'http_status' => $httpResponse->getStatusCode(),
                            'body' => json_decode((string) $httpResponse->getContent(), true),
                            'process_id' => getmypid(),
                            'postgres_backend_pid' => (int) $identity->backend_pid,
                            'signer_verification_calls' => $signerVerificationCalls,
                        ];
                        $kernel->terminate($request, $httpResponse);
                    } elseif (($worker['action'] ?? 'webhook') === 'manual') {
                        config(['filesystems.disks.private.root' => $worker['private_root']]);
                        Storage::forgetDisk('private');
                        $manualEvidence = new UploadedFile($worker['evidence_file'], 'receipt.pdf', 'application/pdf', null, true);
                        $availability = Mockery::mock(\App\Servicios\Aeronaves\AircraftAvailabilityService::class);
                        $availability->shouldReceive('blockAircraftForPaidReservation')->zeroOrMoreTimes()
                            ->andReturn(Mockery::mock(\App\Modelos\AircraftAvailabilityBlock::class));
                        app()->instance(\App\Servicios\Aeronaves\AircraftAvailabilityService::class, $availability);
                        $reservation = Reserva::query()->findOrFail($worker['ids']['reservation_id']);
                        $manualResult = app(CharterManualPaymentService::class)->register($reservation, $worker['admin_id'], [
                            'method' => 'bank_transfer', 'institution' => 'Concurrent test bank', 'reference' => 'A5-REF-'.$worker['ids']['reservation_id'],
                            'amount_received' => '15990.00', 'currency' => 'USD', 'received_at' => now()->toIso8601String(),
                        ], $worker['key'], $manualEvidence);
                        $result = ['outcome' => $manualResult['outcome'], 'receipt_status' => $manualResult['receipt']->status];
                    } elseif (($worker['action'] ?? 'webhook') === 'docusign') {
                        $contract = ContratoReserva::query()->findOrFail($worker['contract_id']);
                        $reservation = Reserva::query()->findOrFail($worker['ids']['reservation_id']);
                        app(ContratoReservaServicio::class)->registrarFirma(
                            $reservation, $contract, Usuario::query()->find($worker['ids']['user_id']),
                            [...$contract->terms_snapshot, 'docusign' => [
                                'status' => 'completed', 'completed_at' => now()->toIso8601String(),
                                'event_id' => $worker['event_id'] ?? 'evt_a4_docu',
                            ]], null, 'completed', $worker['envelope_id'],
                        );
                        $result = true;
                    } else {
                        $operation = CharterPaymentOperation::query()->findOrFail($worker['operation_id']);
                        $stripeIntentId = (string) ($operation->stripe_payment_intent_id ?: 'pi_a3_concurrent');
                        $metadata = (array) data_get($operation->request_payload, 'metadata', []);
                        $metadata['charter_payment_id'] = (string) $worker['payment_id'];
                        $object = (object) ['id' => $stripeIntentId, 'status' => 'succeeded', 'amount' => 1599000,
                            'amount_received' => 1599000, 'currency' => 'usd', 'livemode' => true, 'metadata' => (object) $metadata];
                    if (($worker['action'] ?? '') === 'complete') {
                        app(CharterPaymentOperationService::class)->complete(
                            $operation, $stripeIntentId, ['id' => $stripeIntentId, 'status' => 'requires_payment_method']
                        );
                        $result = true;
                    } elseif (($worker['action'] ?? '') === 'acquire') {
                        $reservation = Reserva::query()->findOrFail($worker['ids']['reservation_id']);
                        $flight = SolicitudVuelo::query()->findOrFail($worker['ids']['flight_request_id']);
                        app(CharterPaymentOperationService::class)->acquire(
                            $reservation, $flight, $worker['ids']['user_id'], $worker['channel'] ?? 'payment_intent',
                            1599000, 'USD', ['amount' => 1599000, 'currency' => 'usd'],
                        );
                        $result = true;
                    } else {
                        $eventType = $worker['event_type'] ?? 'payment_intent.succeeded';
                        $object->status = match ($eventType) {
                            'payment_intent.payment_failed' => 'requires_payment_method',
                            'payment_intent.canceled' => 'canceled',
                            default => 'succeeded',
                        };
                        $object->amount_received = $eventType === 'payment_intent.succeeded' ? 1599000 : 0;
                        $result = app(\App\Servicios\Pagos\CharterPaymentWebhookService::class)
                            ->handle($eventType, $object, $worker['event_id'], $worker['mode'] ?? 'live', $worker['livemode'] ?? true);
                    }
                    }
                    file_put_contents($directory.'/result-'.$index.'.json', json_encode(['result' => $result], JSON_THROW_ON_ERROR));
                    exit(0);
                } catch (\Throwable $exception) {
                    file_put_contents($directory.'/result-'.$index.'.json', json_encode(['error' => $exception->getMessage()]));
                    exit(1);
                }
            }
            $children[] = $pid;
        }
        $deadline = microtime(true) + 10;
        while (count(glob($directory.'/ready-*') ?: []) < count($workers) && microtime(true) < $deadline) usleep(10000);
        touch($barrier);
        $workerExitedSuccessfully = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $workerExitedSuccessfully[] = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
        }
        $workerDiagnostics = [];
        foreach (array_keys($workers) as $index) {
            $resultPath = $directory.'/result-'.$index.'.json';
            if (is_file($resultPath)) $workerDiagnostics[] = (string) file_get_contents($resultPath);
        }
        self::assertSame(
            array_fill(0, count($children), true),
            $workerExitedSuccessfully,
            'Webhook worker failed: '.implode('; ', $workerDiagnostics),
        );
        $results = [];
        foreach (array_keys($workers) as $index) {
            $decoded = json_decode((string) file_get_contents($directory.'/result-'.$index.'.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('error', $decoded, (string) ($decoded['error'] ?? ''));
            $results[] = $decoded['result'];
        }
        foreach (glob($directory.'/*') ?: [] as $path) unlink($path);
        rmdir($directory);
        $this->forgetSyntheticDirectory($directory);
        return $results;
    }

    private function race(array $workers): array
    {
        $token = bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir().'/charter-payment-race-'.$token;
        mkdir($directory, 0700);
        $this->syntheticTemporaryDirectories[] = $directory;
        $barrier = $directory.'/go';
        $children = [];

        // Each child must establish its own PostgreSQL session after fork.
        DB::disconnect('pgsql');
        foreach ($workers as $index => $worker) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('Unable to fork concurrency worker.');
            }
            if ($pid === 0) {
                try {
                    putenv('CHARTER_PAYMENT_WRITES_ENABLED=true');
                    DB::disconnect('pgsql');
                    DB::purge('pgsql');
                    $application = require base_path('bootstrap/app.php');
                    \Illuminate\Support\Facades\Facade::clearResolvedInstances();
                    \Illuminate\Support\Facades\Facade::setFacadeApplication($application);
                    $application->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    $this->attachIndependentPostgresSession();
                    config(['charter_payments.payment_writes_enabled' => true, 'charter_payments.live_payments_enabled' => true]);
                    TestDatabaseIsolationGuard::assertAllowed(app()->environment(), config('database'), getenv('A1_PGSQL_ISOLATED') ?: null,
                        getenv('PHASE_G_PGSQL_ISOLATED') ?: null, getenv('EMPTY_LEG_CONCURRENCY_ISOLATED') ?: null, getenv('KEVIN_PGSQL_ISOLATED') ?: null);
                    app()->instance(\App\Servicios\Pagos\CharterStripeModeResolver::class, new class extends \App\Servicios\Pagos\CharterStripeModeResolver
                    {
                        public function forNewOperation(Reserva $reservation, int $userId): array { return ['mode' => 'live', 'livemode' => true, 'authorization_id' => null]; }
                        public function forStoredOperation(CharterPaymentOperation $operation, bool $requireActiveTestAuthorization = false): array
                        { return ['mode' => (string) $operation->stripe_mode, 'livemode' => (bool) $operation->livemode, 'authorization_id' => null]; }
                    });
                    $identity = DB::connection('pgsql')->selectOne(
                        'SELECT current_database() AS db, current_user AS usr, host(inet_server_addr()) AS host, inet_server_port() AS port, current_setting(\'data_directory\') AS data_dir'
                    );
                    $kevinTarget = getenv('KEVIN_PGSQL_ISOLATED') === '1';
                    $identityAllowed = $kevinTarget
                        ? $identity->db === 'uber_aviones_kevin_test' && $identity->usr === 'kevin_test'
                            && (int) $identity->port === 5432 && $identity->data_dir === '/var/lib/postgresql/data'
                        : $identity->db === 'empty_legs_8a_concurrency' && $identity->usr === 'empty_legs_concurrency_test'
                            && $identity->host === '127.0.0.1' && (int) $identity->port === 55439
                            && str_starts_with($identity->data_dir, '/tmp/skygroup-empty-leg-concurrency.');
                    if (! $identityAllowed) {
                        throw new \RuntimeException('Worker connected to an unexpected database.');
                    }
                    file_put_contents($directory.'/ready-'.$index, 'ready');
                    $deadline = microtime(true) + 10;
                    while (! file_exists($barrier) && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    if (! file_exists($barrier)) {
                        throw new \RuntimeException('Concurrency barrier timed out.');
                    }

                    if (($worker['action'] ?? '') === 'refund') {
                        config(['charter_payments.refunds_enabled' => true, 'services.stripe.secret' => 'sk_test_isolated']);
                        $gateway = Mockery::mock(CharterStripeRefundGateway::class);
                        $gateway->shouldReceive('createRefund')->once()->andReturn((object) [
                            'id' => 're_concurrent_'.$index, 'status' => 'pending', 'amount' => 1200000, 'currency' => 'usd',
                        ]);
                        app()->instance(CharterStripeRefundGateway::class, $gateway);
                        try {
                            $refund = app(CharterRefundService::class)->request(
                                Pago::query()->findOrFail($worker['payment_id']), $worker['admin_id'], 1200000,
                                'Concurrent administrator refund request', $worker['key'],
                            );
                            $serializable = ['status' => $refund->status, 'refund_id' => $refund->id];
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
                            $serializable = ['status' => $exception->getStatusCode()];
                        }
                    } elseif (($worker['action'] ?? '') === 'manual') {
                        config(['filesystems.disks.private.root' => $worker['private_root']]);
                        Storage::forgetDisk('private');
                        $manualEvidence = new UploadedFile($worker['evidence_file'], 'receipt.pdf', 'application/pdf', null, true);
                        $availability = Mockery::mock(\App\Servicios\Aeronaves\AircraftAvailabilityService::class);
                        $availability->shouldReceive('blockAircraftForPaidReservation')->zeroOrMoreTimes()
                            ->andReturn(Mockery::mock(\App\Modelos\AircraftAvailabilityBlock::class));
                        app()->instance(\App\Servicios\Aeronaves\AircraftAvailabilityService::class, $availability);
                        $reservation = Reserva::query()->findOrFail($worker['ids']['reservation_id']);
                        $manualResult = app(CharterManualPaymentService::class)->register($reservation, $worker['admin_id'], [
                            'method' => 'bank_transfer', 'institution' => 'Concurrent test bank', 'reference' => 'A5-REF-'.$worker['ids']['reservation_id'],
                            'amount_received' => '15990.00', 'currency' => 'USD', 'received_at' => now()->toIso8601String(),
                        ], $worker['key'], $manualEvidence);
                        $serializable = ['outcome' => $manualResult['outcome'], 'receipt_status' => $manualResult['receipt']->status];
                    } else {
                        $reservation = Reserva::query()->findOrFail($worker['ids']['reservation_id']);
                        $flightRequest = SolicitudVuelo::query()->findOrFail($worker['ids']['flight_request_id']);
                        $result = app(CharterPaymentOperationService::class)->acquire(
                            $reservation, $flightRequest, $worker['ids']['user_id'], $worker['channel'], 1599000,
                            'USD', ['amount' => 1599000, 'currency' => 'usd', 'marker' => $worker['marker']],
                        );
                        if (isset($result['conflict'])) {
                            $serializable = ['conflict' => $result['conflict']];
                        } elseif (! array_key_exists('should_call_stripe', $result) || ! isset($result['operation'])) {
                            throw new \RuntimeException('Operation acquisition returned no approval or conflict reason.');
                        } else {
                            $serializable = ['should_call_stripe' => $result['should_call_stripe'], 'operation_id' => $result['operation']->id,
                                'idempotency_key' => $result['operation']->stripe_idempotency_key, 'request_payload' => $result['operation']->request_payload];
                        }
                    }
                    file_put_contents($directory.'/result-'.$index.'.json', json_encode($serializable, JSON_THROW_ON_ERROR));
                    exit(0);
                } catch (\Throwable $exception) {
                    file_put_contents($directory.'/result-'.$index.'.json', json_encode(['error' => $exception->getMessage()]));
                    exit(1);
                }
            }
            $children[] = $pid;
        }

        $deadline = microtime(true) + 10;
        while (count(glob($directory.'/ready-*') ?: []) < count($workers) && microtime(true) < $deadline) {
            usleep(10000);
        }
        touch($barrier);
        $workerExitedSuccessfully = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $workerExitedSuccessfully[] = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
        }
        $workerDiagnostics = [];
        foreach (array_keys($workers) as $index) {
            $resultPath = $directory.'/result-'.$index.'.json';
            if (is_file($resultPath)) $workerDiagnostics[] = (string) file_get_contents($resultPath);
        }
        self::assertSame(
            array_fill(0, count($children), true),
            $workerExitedSuccessfully,
            'Concurrency worker failed: '.implode('; ', $workerDiagnostics),
        );

        $results = [];
        foreach (array_keys($workers) as $index) {
            $path = $directory.'/result-'.$index.'.json';
            $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('error', $decoded, (string) ($decoded['error'] ?? ''));
            $results[] = $decoded;
        }
        foreach (glob($directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($directory);
        $this->forgetSyntheticDirectory($directory);

        return $results;
    }

    private function attachIndependentPostgresSession(): void
    {
        $database = config('database.connections.pgsql');
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
            $database['host'], $database['port'], $database['database'], $database['sslmode'] ?? 'disable');
        $pdo = new \PDO($dsn, $database['username'], $database['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        DB::purge('pgsql');
        DB::connection('pgsql')->setPdo($pdo);
    }

    private function createReservationContext(string $code): array
    {
        $code .= '-'.strtolower(\Illuminate\Support\Str::random(8));
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $providerUser = Usuario::factory()->create(['role' => Usuario::ROLE_PROVIDER, 'status' => 'active']);
        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id, 'company_name' => 'A2 '.$code,
            'commercial_name' => 'A2 '.$code, 'approval_status' => 'approved',
        ]);
        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id, 'model' => 'A2 aircraft', 'category' => 'Light Jet',
            'registration' => 'A2-'.$code, 'capacity' => 6, 'base_airport' => 'MMMX',
            'range_km' => 2500, 'speed_kmh' => 700, 'hourly_rate' => 5000,
            'climb_descent_minutes' => 30, 'status' => 'active', 'currency' => 'USD',
        ]);
        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id, 'origin' => 'MMMX', 'destination' => 'MMUN',
            'departure_datetime' => now()->addDays(5), 'departure_date' => now()->addDays(5)->toDateString(),
            'departure_time' => '10:00', 'passengers' => 2, 'trip_type' => 'one_way',
            'assigned_provider_id' => $provider->id, 'assigned_aircraft_id' => $aircraft->id,
            'final_price' => 15990, 'currency' => 'USD', 'status' => 'reserved', 'payment_status' => 'pending',
        ]);
        $quote = Cotizacion::query()->create([
            'flight_request_id' => $flightRequest->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'subtotal' => 15000, 'taxes' => 0, 'fees' => 990, 'total' => 15990,
            'currency' => 'USD', 'status' => 'accepted', 'expires_at' => now()->addDays(2),
        ]);
        $reservation = Reserva::query()->create([
            'client_id' => $client->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flightRequest->id, 'quote_id' => $quote->id,
            'reservation_code' => 'A2-'.$code, 'status' => 'pending_payment',
            'total_amount' => 15990, 'currency' => 'USD',
            'commercial_snapshot_hash' => hash('sha256', 'snapshot-'.$code),
        ]);
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing($reservation);

        $context = [
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flightRequest->id,
            'user_id' => $client->id,
            'provider_id' => $provider->id,
            'provider_user_id' => $providerUser->id,
            'aircraft_id' => $aircraft->id,
            'quote_id' => $quote->id,
        ];
        $this->syntheticReservationContexts[] = $context;

        return $context;
    }

    /** @return array{0:CharterPaymentOperation,1:Pago} */
    private function createPendingPayment(array $ids, string $intentId, bool $complete = true): array
    {
        $reservation = Reserva::query()->findOrFail($ids['reservation_id']);
        $flight = SolicitudVuelo::query()->findOrFail($ids['flight_request_id']);
        $acquired = app(CharterPaymentOperationService::class)->acquire(
            $reservation, $flight, $ids['user_id'], 'payment_intent', 1599000, 'USD',
            ['amount' => 1599000, 'currency' => 'usd', 'metadata' => ['source' => 'a1_synthetic_concurrency_test']],
        );
        if (isset($acquired['conflict']) || ! isset($acquired['operation'], $acquired['should_call_stripe'])
            || $acquired['should_call_stripe'] !== true) {
            throw new \RuntimeException('Synthetic payment acquisition was rejected: '.($acquired['conflict'] ?? 'unexpected_result'));
        }
        $operation = $acquired['operation'];
        if ($complete) {
            app(CharterPaymentOperationService::class)->complete($operation, $intentId, [
                'id' => $intentId,
                'status' => 'requires_action',
                'amount' => 1599000,
                'currency' => 'usd',
                'metadata' => (array) data_get($operation->request_payload, 'metadata', []),
            ]);
            $operation = $operation->fresh();
        }

        return [$operation, Pago::query()->findOrFail($operation->payment_id)];
    }

    private function bindSyntheticLiveModeResolver(): void
    {
        $this->app->instance(\App\Servicios\Pagos\CharterStripeModeResolver::class, new class(app(\App\Servicios\Pagos\StripePaymentGateway::class)) extends \App\Servicios\Pagos\CharterStripeModeResolver
        {
            public function forNewOperation(Reserva $reservation, int $userId): array
            {
                return ['mode' => 'live', 'livemode' => true, 'authorization_id' => null];
            }

            public function forStoredOperation(CharterPaymentOperation $operation, bool $requireActiveTestAuthorization = false): array
            {
                return ['mode' => (string) $operation->stripe_mode, 'livemode' => (bool) $operation->livemode,
                    'authorization_id' => $operation->test_authorization_id ? (int) $operation->test_authorization_id : null];
            }
        });
    }

    private function createManualRaceContext(string $code): array
    {
        $ids = $this->createReservationContext($code);
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing(Reserva::query()->findOrFail($ids['reservation_id']));
        ContratoReserva::query()->create([
            'reservation_id' => $reservation->id, 'contract_code' => 'A5-'.$reservation->id,
            'status' => 'completed', 'docusign_status' => 'completed', 'completed_at' => now(), 'signed_at' => now(),
            'terms_snapshot' => [...$reservation->commercial_snapshot, 'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash],
        ]);
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        $ids['admin_id'] = $admin->id;
        $this->syntheticReservationContexts[array_key_last($this->syntheticReservationContexts)] = $ids;
        return $ids;
    }

    private function deleteReservationContext(array $ids): void
    {
        $contractIds = ContratoReserva::query()->where('reservation_id', $ids['reservation_id'])->pluck('id');
        $paymentIds = Pago::query()->where('reservation_id', $ids['reservation_id'])->pluck('id');
        $refundIds = CharterRefund::query()->where('reservation_id', $ids['reservation_id'])->pluck('id');
        $receiptIds = \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ids['reservation_id'])->pluck('id');
        foreach ([
            'reservation_contract' => $contractIds,
            // Webhook audit records are keyed to reservation_id first, not payment_id.
            'charter_payment_webhook' => collect([$ids['reservation_id']])->merge($paymentIds),
            'charter_manual_payment_receipts' => $receiptIds,
            'charter_refund' => $refundIds,
        ] as $entity => $entityIds) {
            if ($entityIds->isNotEmpty()) {
                DB::table('audit_logs')->where('entity', $entity)->whereIn('entity_id', $entityIds->map(fn ($id) => (string) $id))->delete();
            }
        }
        DB::table('charter_manual_payment_identity_claims')->whereIn('receipt_id', $receiptIds)->delete();
        \App\Modelos\CharterManualPaymentReceipt::query()->whereIn('id', $receiptIds)->update(['payment_id' => null]);
        \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ids['reservation_id'])->delete();
        DB::table('charter_payment_exceptions')->where('reservation_id', $ids['reservation_id'])->delete();
        ContratoReserva::query()->where('reservation_id', $ids['reservation_id'])->delete();
        CharterPaymentOperation::query()->where('reservation_id', $ids['reservation_id'])->delete();
        CharterRefund::query()->where('reservation_id', $ids['reservation_id'])->delete();
        Pago::query()->where('reservation_id', $ids['reservation_id'])->delete();
        Reserva::query()->whereKey($ids['reservation_id'])->delete();
        Cotizacion::query()->whereKey($ids['quote_id'])->delete();
        SolicitudVuelo::query()->whereKey($ids['flight_request_id'])->delete();
        Aeronave::query()->whereKey($ids['aircraft_id'])->delete();
        Proveedor::query()->whereKey($ids['provider_id'])->delete();
        Usuario::query()->whereKey($ids['user_id'])->delete();
        Usuario::query()->whereKey($ids['provider_user_id'])->delete();
        if (isset($ids['admin_id'])) Usuario::query()->whereKey($ids['admin_id'])->delete();
    }

    private function removeSyntheticDirectory(string $directory): void
    {
        if (! is_dir($directory)) return;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }

    private function forgetSyntheticDirectory(string $directory): void
    {
        $this->syntheticTemporaryDirectories = array_values(array_filter(
            $this->syntheticTemporaryDirectories,
            static fn (string $path): bool => $path !== $directory,
        ));
    }
}
