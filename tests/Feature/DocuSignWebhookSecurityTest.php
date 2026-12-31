<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\Pago;
use App\Modelos\ContratoReserva;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Servicios\Contratos\DocuSignServicio;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Pagos\ReservationPaymentAuthorizationService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class DocuSignWebhookSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_non_completed_signed_events_never_enable_payment(): void
    {
        $contract = $this->createContractContext('env-statuses');

        foreach (['sent', 'delivered', 'declined', 'voided'] as $status) {
            $this->signedWebhook([
                'data' => ['envelopeId' => 'env-statuses', 'status' => $status],
            ])->assertOk();

            $contract->refresh();
            $this->assertSame($status, $contract->docusign_status);
            $this->assertSame('generated', $contract->status);
            $this->assertNull($contract->completed_at);
            $this->assertDatabaseMissing('payments', ['reservation_id' => $contract->reservation_id]);
        }
    }

    public function test_completed_event_is_applied_once_and_unknown_envelope_is_ignored(): void
    {
        $contract = $this->createContractContext('env-completed');
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('verificarEnvelopeCompletado')->once()
            ->with('env-completed', 'client@example.test', 'client-1')->andReturnTrue();
        $docuSign->shouldReceive('descargarPdfCombinado')->once()->with('env-completed')->andReturn('%PDF-test');
        $pdf = Mockery::mock(ContratoPdfServicio::class);
        $pdf->shouldReceive('guardarPdfFirmado')->once()->andReturn('contracts/signed/test.pdf');
        $this->app->instance(DocuSignServicio::class, $docuSign);
        $this->app->instance(ContratoPdfServicio::class, $pdf);

        $payload = ['data' => ['envelopeId' => 'env-completed', 'status' => 'completed']];
        $this->signedWebhook($payload)->assertOk();
        $this->signedWebhook($payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $contract->refresh();
        $this->assertSame('completed', $contract->status);
        $this->assertSame('completed', $contract->docusign_status);
        $this->assertNotNull($contract->completed_at);
        $this->assertDatabaseCount('payments', 1);

        foreach (['sent', 'delivered'] as $lateStatus) {
            $this->signedWebhook([
                'data' => ['envelopeId' => 'env-completed', 'status' => $lateStatus],
            ])->assertOk();
        }

        $contract->refresh();
        $this->assertSame('completed', $contract->status);
        $this->assertSame('completed', $contract->docusign_status);
        $this->assertDatabaseCount('payments', 1);

        $this->signedWebhook([
            'data' => ['envelopeId' => 'env-unknown', 'status' => 'completed'],
        ])->assertOk()->assertJsonPath('received', true);
    }

    public function test_completed_event_for_historical_envelope_never_unlocks_payment_or_mutates_current_contract(): void
    {
        $contract = $this->createContractContext('env-current-after-replacement');
        $contract->update([
            'docusign_envelope_id' => 'env-current-after-replacement',
            'docusign_status' => 'sent',
            'terms_snapshot' => [
                ...((array) $contract->terms_snapshot),
                'docusign' => ['previous_envelope_ids' => ['env-charter-historical'] ],
            ],
        ]);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('verificarEnvelopeCompletado')->never();
        $docuSign->shouldReceive('descargarPdfCombinado')->never();
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->signedWebhook(['data' => ['envelopeId' => 'env-charter-historical', 'status' => 'completed']])
            ->assertOk()->assertJsonPath('stale_envelope', true);

        $contract->refresh();
        $this->assertSame('env-current-after-replacement', $contract->docusign_envelope_id);
        $this->assertSame('sent', $contract->docusign_status);
        $this->assertNull($contract->completed_at);
        $this->assertDatabaseMissing('payments', ['reservation_id' => $contract->reservation_id]);
    }

    public function test_incorrect_docusign_signature_is_rejected(): void
    {
        config()->set('services.docusign.webhook_secret', 'docusign-test-secret');

        $this->call(
            'POST',
            '/api/v1/public/docusign/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_DOCUSIGN_SIGNATURE_1' => 'invalid',
            ],
            json_encode(['data' => ['envelopeId' => 'env-forged', 'status' => 'completed']], JSON_THROW_ON_ERROR),
        )
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');
    }

    public function test_signer_verification_failure_records_block_and_does_not_create_payment(): void
    {
        $contract = $this->createContractContext('env-wrong-signer');
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('verificarEnvelopeCompletado')->once()->andReturnFalse();
        $docuSign->shouldReceive('descargarPdfCombinado')->never();
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->signedWebhook(['data' => ['envelopeId' => 'env-wrong-signer', 'status' => 'completed']])
            ->assertStatus(409)->assertJsonPath('code', 'DOCUSIGN_SIGNER_VERIFICATION_FAILED');

        $this->assertSame('draft', $contract->fresh()->docusign_status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'reservation_id' => $contract->reservation_id,
            'code' => 'contract_docusign_signer_verification_failed', 'status' => 'open',
        ]);
        $this->assertDatabaseMissing('payments', ['reservation_id' => $contract->reservation_id]);
    }

    public function test_pdf_download_failure_keeps_verified_signature_and_retry_stores_pdf(): void
    {
        $contract = $this->createContractContext('env-pdf-retry');
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('verificarEnvelopeCompletado')->twice()->andReturnTrue();
        $downloads = 0;
        $docuSign->shouldReceive('descargarPdfCombinado')->twice()->andReturnUsing(function () use (&$downloads) {
            if (++$downloads === 1) throw new \RuntimeException('simulated DocuSign PDF outage');
            return '%PDF-retried';
        });
        $pdf = Mockery::mock(ContratoPdfServicio::class);
        $pdf->shouldReceive('guardarPdfFirmado')->once()->andReturn('contracts/signed/retried.pdf');
        $this->app->instance(DocuSignServicio::class, $docuSign);
        $this->app->instance(ContratoPdfServicio::class, $pdf);

        $event = ['data' => ['envelopeId' => 'env-pdf-retry', 'status' => 'completed']];
        $this->signedWebhook($event)->assertOk()->assertJsonPath('signed_pdf_available', false);
        $this->assertSame('completed', $contract->fresh()->docusign_status);
        $this->assertSame('pending_retrieval', data_get($contract->fresh()->terms_snapshot, 'docusign.signed_pdf_status'));
        $this->assertDatabaseCount('payments', 1);

        $this->signedWebhook($event)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('signed_pdf_available', true);
        $this->assertSame('contracts/signed/retried.pdf', $contract->fresh()->signed_pdf_path);
        $this->assertSame('available', data_get($contract->fresh()->terms_snapshot, 'docusign.signed_pdf_status'));
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_storage_failure_keeps_signature_and_later_retries_real_fake_disk_write(): void
    {
        $contract = $this->createContractContext('env-storage-retry');
        $realDisk = Storage::fake('charter_private');
        $disk = Mockery::mock($realDisk)->makePartial();
        $writes = 0;
        $disk->shouldReceive('put')->twice()->andReturnUsing(function (string $path, string $content) use (&$writes, $realDisk) {
            if (++$writes === 1) return false;
            return $realDisk->put($path, $content);
        });
        Storage::shouldReceive('disk')->with('charter_private')->twice()->andReturn($disk);

        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('verificarEnvelopeCompletado')->twice()->andReturnTrue();
        $docuSign->shouldReceive('descargarPdfCombinado')->twice()->andReturn('%PDF-stored-after-retry');
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $event = ['data' => ['envelopeId' => 'env-storage-retry', 'status' => 'completed']];
        $this->signedWebhook($event)->assertOk()->assertJsonPath('signed_pdf_available', false);
        $contract->refresh();
        $this->assertSame('completed', $contract->docusign_status);
        $this->assertNull($contract->signed_pdf_path);
        $this->assertSame('pending_retrieval', data_get($contract->terms_snapshot, 'docusign.signed_pdf_status'));
        $this->assertSame('storage_failed', data_get($contract->terms_snapshot, 'docusign.signed_pdf_retrieval_failure_code'));
        $this->assertSame(1, data_get($contract->terms_snapshot, 'docusign.signed_pdf_retrieval_attempts'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'docusign_contract_completed', 'result' => 'payment_authorized',
        ]);

        $this->signedWebhook($event)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('signed_pdf_available', true);
        $contract->refresh();
        $signedPath = $contract->signed_pdf_path;
        $this->assertNotEmpty($signedPath);
        $this->assertTrue($realDisk->exists($signedPath));
        $this->assertSame('%PDF-stored-after-retry', $realDisk->get($signedPath));
        $this->assertSame('available', data_get($contract->terms_snapshot, 'docusign.signed_pdf_status'));
        $this->assertSame(2, data_get($contract->terms_snapshot, 'docusign.signed_pdf_retrieval_attempts'));
        $this->assertSame('storage_failed', data_get($contract->terms_snapshot, 'docusign.signed_pdf_last_failure_code'));
        $this->assertNotNull(data_get($contract->terms_snapshot, 'docusign.signed_pdf_recovered_at'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'docusign_signed_pdf_recovered', 'result' => 'recovered',
        ]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(1, Pago::query()->where('reservation_id', $contract->reservation_id)->count());

        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('evaluateReservationPaymentAvailability')->once()->andReturn([
            'can_pay' => true, 'hold_valid' => true, 'reservation_booked' => false,
            'availability' => ['available' => true], 'invalid_reason' => null,
        ]);
        $authorization = (new ReservationPaymentAuthorizationService($availability, app(CommercialSnapshotService::class)))
            ->evaluate($contract->reservation()->with(['contract', 'payments', 'flightRequest', 'aircraft'])->firstOrFail());
        $this->assertTrue($authorization['can_pay']);
    }

    public function test_storage_failure_preserves_paid_operation_and_cancelled_reservation(): void
    {
        $contract = $this->createContractContext('env-storage-terminal');
        $reservation = $contract->reservation;
        $reservation->update(['status' => 'cancelled']);
        $payment = Pago::query()->create([
            'user_id' => $reservation->client_id, 'reservation_id' => $reservation->id,
            'flight_request_id' => $reservation->flight_request_id, 'payment_type' => 'reservation',
            'amount' => '15000.00', 'currency' => 'USD', 'provider' => 'stripe', 'status' => 'paid',
            'transaction_reference' => 'pi-storage-terminal', 'stripe_payment_intent_id' => 'pi-storage-terminal',
            'paid_at' => now(),
        ]);
        $operation = CharterPaymentOperation::query()->create([
            'reservation_id' => $reservation->id, 'flight_request_id' => $reservation->flight_request_id,
            'user_id' => $reservation->client_id, 'payment_id' => $payment->id,
            'obligation_fingerprint' => hash('sha256', 'storage-terminal-'.$reservation->id),
            'channel' => 'payment_intent', 'state' => 'succeeded', 'generation' => 1,
            'stripe_idempotency_key' => 'storage-terminal-'.$reservation->id,
            'amount_minor' => 1500000, 'currency' => 'USD', 'request_payload' => [],
            'stripe_payment_intent_id' => 'pi-storage-terminal',
        ]);

        $realDisk = Storage::fake('charter_private');
        $disk = Mockery::mock($realDisk)->makePartial();
        $disk->shouldReceive('put')->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('charter_private')->once()->andReturn($disk);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('verificarEnvelopeCompletado')->once()->andReturnTrue();
        $docuSign->shouldReceive('descargarPdfCombinado')->once()->andReturn('%PDF-storage-failure');
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->signedWebhook(['data' => ['envelopeId' => 'env-storage-terminal', 'status' => 'completed']])
            ->assertOk()->assertJsonPath('signed_pdf_available', false);

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame(1, Pago::query()->where('reservation_id', $reservation->id)->count());
        $this->assertSame(1, CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->count());
        $this->assertSame('completed', $contract->fresh()->docusign_status);
        $this->assertNull($contract->fresh()->signed_pdf_path);
        $this->assertSame('pending_retrieval', data_get($contract->fresh()->terms_snapshot, 'docusign.signed_pdf_status'));
    }

    public function test_contradictory_contract_identity_is_blocked(): void
    {
        $contract = $this->createContractContext('env-contradiction');
        $this->signedWebhook(['contractId' => $contract->id + 10,
            'data' => ['envelopeId' => 'env-contradiction', 'status' => 'completed']])
            ->assertStatus(409)->assertJsonPath('code', 'DOCUSIGN_CONTRACT_IDENTITY_MISMATCH');

        $this->assertSame('draft', $contract->fresh()->docusign_status);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'reservation_id' => $contract->reservation_id,
            'code' => 'contract_docusign_payload_identity_mismatch', 'status' => 'open',
        ]);
        $this->assertDatabaseMissing('payments', ['reservation_id' => $contract->reservation_id]);
    }

    private function signedWebhook(array $payload)
    {
        $secret = 'docusign-test-secret';
        config()->set('services.docusign.webhook_secret', $secret);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $json, $secret, true));

        return $this->call(
            'POST',
            '/api/v1/public/docusign/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_DOCUSIGN_SIGNATURE_1' => $signature,
            ],
            $json,
        );
    }

    private function createContractContext(string $envelopeId): ContratoReserva
    {
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $providerUser = Usuario::factory()->create(['role' => Usuario::ROLE_PROVIDER, 'status' => 'active']);
        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id,
            'company_name' => 'DocuSign Test',
            'commercial_name' => 'DocuSign Test',
            'approval_status' => 'approved',
        ]);
        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id,
            'model' => 'Citation DocuSign',
            'registration' => 'XA-DOCS',
            'capacity' => 6,
            'base_airport' => 'MMMX',
            'range_km' => 2500,
            'speed_kmh' => 700,
            'hourly_rate' => 5000,
            'status' => 'active',
            'currency' => 'USD',
        ]);
        $flightRequest = SolicitudVuelo::query()->create([
            'client_id' => $client->id,
            'origin' => 'MMMX',
            'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(3),
            'passengers' => 2,
            'trip_type' => 'one_way',
            'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id,
            'final_price' => 15000,
            'currency' => 'USD',
            'status' => 'reserved',
        ]);
        $reservation = Reserva::query()->create([
            'client_id' => $client->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flightRequest->id,
            'reservation_code' => 'PV-DOCS-'.$flightRequest->id,
            'status' => 'pending_payment',
            'total_amount' => 15000,
            'currency' => 'USD',
        ]);
        $reservation = app(\App\Servicios\Reservas\CommercialSnapshotService::class)->persistIfMissing($reservation);

        return ContratoReserva::query()->create([
            'reservation_id' => $reservation->id,
            'contract_code' => 'CTR-DOCS-'.$flightRequest->id,
            'status' => 'generated',
            'docusign_envelope_id' => $envelopeId,
            'docusign_status' => 'draft',
            'signer_name' => $client->name,
            'signer_email' => 'client@example.test',
            'client_user_id' => 'client-1',
            'terms_snapshot' => [
                ...$reservation->commercial_snapshot,
                'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash,
                'conditions' => ['Payment is required before flight confirmation.'],
            ],
        ]);
    }
}
