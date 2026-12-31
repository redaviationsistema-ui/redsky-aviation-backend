<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\ContratoReserva;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Servicios\Contratos\DocuSignServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DocuSignEnvelopeLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const PDF_FIXTURE_CONTENT = "%PDF-1.4\n/Name (SKY GROUP LLC)\n/sig_cliente/\n%%EOF";

    protected function tearDown(): void
    {
        foreach ($this->pdfFixtures as $pdfPath) {
            if (is_file($pdfPath)) @unlink($pdfPath);
        }
        Mockery::close();

        parent::tearDown();
    }

    public static function activeEnvelopeStatusesProvider(): array
    {
        return [
            'created' => ['created', false],
            'created regenerate' => ['created', true],
            'sent' => ['sent', false],
            'sent regenerate' => ['sent', true],
            'delivered' => ['delivered', false],
            'delivered regenerate' => ['delivered', true],
            'signing' => ['signing', false],
            'signing regenerate' => ['signing', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activeEnvelopeStatusesProvider')]
    public function test_active_envelope_state_is_reused_without_creating_a_new_one(string $status, bool $regenerate): void
    {
        $context = $this->createContractContext();
        $context['contract']->update([
            'status' => 'sent',
            'docusign_status' => $status,
            'docusign_envelope_id' => 'env-active-'.$status,
            'completed_at' => null,
        ]);
        $this->markEnvelopeDocumentCurrent($context['contract'], 'contracts/active.pdf');

        $this->bindDocuSignFakes(createTimes: 0, recipientViewTimes: 1);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign', ['regenerate' => $regenerate])
            ->assertOk()
            ->assertJsonPath('envelope_id', 'env-active-'.$status);

        $this->assertSame('env-active-'.$status, $context['contract']->fresh()->docusign_envelope_id);
        $this->assertSame($status, $context['contract']->fresh()->docusign_status);
    }

    public static function completedProvider(): array
    {
        return [[false, 'completed', true], [true, 'completed', true], [true, 'completed', false], [true, 'sent', true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('completedProvider')]
    public function test_completed_contract_never_creates_new_envelope_even_with_regenerate(bool $regenerate, string $status, bool $completedAt): void
    {
        $context = $this->createContractContext();
        $context['contract']->update([
            'status' => 'completed',
            'docusign_status' => $status,
            'docusign_envelope_id' => 'env-completed-001',
            'completed_at' => $completedAt ? now() : null,
            'signed_pdf_path' => 'signed/evidence.pdf',
            'terms_snapshot' => ['evidence' => 'unchanged'],
        ]);

        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('signed/evidence.pdf', '%PDF-signed-evidence');
        $before = $context['contract']->fresh()->getAttributes();
        $this->bindDocuSignFakes(createTimes: 0, recipientViewTimes: 0);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign', [
                'regenerate' => $regenerate,
            ])
            ->assertStatus(422);

        $this->assertSame('env-completed-001', $context['contract']->fresh()->docusign_envelope_id);
        $this->assertSame($status, $context['contract']->fresh()->docusign_status);
        $this->assertSame($before, $context['contract']->fresh()->getAttributes());
        $this->assertSame('%PDF-signed-evidence', \Illuminate\Support\Facades\Storage::disk('local')->get('signed/evidence.pdf'));
    }

    public static function terminalStatusesProvider(): array
    {
        return [
            'expired' => ['expired'],
            'voided' => ['voided'],
            'declined' => ['declined'],
            'error' => ['error'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('terminalStatusesProvider')]
    public function test_terminal_envelope_without_regenerate_does_not_create_new_one(string $status): void
    {
        $context = $this->createContractContext();
        $context['contract']->update([
            'status' => 'sent',
            'docusign_status' => $status,
            'docusign_envelope_id' => 'env-terminal-'.$status,
            'completed_at' => null,
        ]);

        $this->bindDocuSignFakes(createTimes: 0, recipientViewTimes: 0);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertStatus(422);

        $this->assertSame('env-terminal-'.$status, $context['contract']->fresh()->docusign_envelope_id);
        $this->assertSame($status, $context['contract']->fresh()->docusign_status);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('terminalStatusesProvider')]
    public function test_terminal_envelope_with_regenerate_creates_exactly_one_new_envelope(string $status): void
    {
        $context = $this->createContractContext();
        $context['contract']->update([
            'status' => 'sent',
            'docusign_status' => $status,
            'docusign_envelope_id' => 'env-terminal-'.$status,
            'completed_at' => null,
        ]);

        $this->bindDocuSignFakes(createTimes: 1, recipientViewTimes: 2, newEnvelopeId: 'env-regenerated-'.$status, requestTimes: 2);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign', [
                'regenerate' => true,
            ])
            ->assertOk()
            ->assertJsonPath('envelope_id', 'env-regenerated-'.$status);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign', ['regenerate' => true])
            ->assertOk()->assertJsonPath('envelope_id', 'env-regenerated-'.$status);

        $this->assertSame('env-regenerated-'.$status, $context['contract']->fresh()->docusign_envelope_id);
        $this->assertSame('sent', $context['contract']->fresh()->docusign_status);
    }

    public function test_recipient_view_failure_preserves_envelope_for_retry(): void
    {
        $context = $this->createContractContext();
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('estaConfigurado')->twice()->andReturnTrue();
        $docuSign->shouldReceive('construirReturnUrl')->twice()->andReturn('https://example.test/return');
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->with('env-view-retry', true)->andReturn([
            'status' => 'sent', 'recipients' => [['recipient_id' => '1', 'status' => 'delivered']],
            'document' => ['document_id' => '1', 'sha256' => hash('sha256', self::PDF_FIXTURE_CONTENT)],
        ]);
        $docuSign->shouldReceive('configurationDiagnostics')->andReturn([]);
        $docuSign->shouldReceive('runtimeDiagnosticsFromException')->andReturn([]);
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->once()->andReturn('env-view-retry');
        $docuSign->shouldReceive('crearRecipientView')->once()->ordered()->andThrow(new \RuntimeException('Recipient view unavailable'));
        $docuSign->shouldReceive('crearRecipientView')->once()->ordered()->andReturn('https://example.test/sign');
        $this->app->instance(DocuSignServicio::class, $docuSign);
        $pdf = Mockery::mock(ContratoPdfServicio::class);
        $pdf->shouldReceive('guardarContratoReserva')->once()->andReturn('contracts/retry.pdf');
        $pdfPath = $this->makePdfFixture();
        $pdf->shouldReceive('sha256')->andReturn(hash_file('sha256', $pdfPath));
        $pdf->shouldReceive('rutaAbsolutaContratoReserva')->andReturn($pdfPath);
        $pdf->shouldReceive('limpiarRutaAbsoluta')->zeroOrMoreTimes();
        $this->app->instance(ContratoPdfServicio::class, $pdf);

        $path = '/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign';
        $response = $this->withHeader('Authorization', 'Bearer '.$context['token'])->postJson($path)->assertStatus(422);
        $response->assertJsonPath('code', 'CHARTER_DOCUSIGN_SIGNING_FAILED')
            ->assertJsonPath('message', 'No fue posible preparar la firma del contrato. Intenta nuevamente o contacta a soporte.')
            ->assertJsonMissingPath('docusign_debug')
            ->assertDontSee('Recipient view unavailable');
        $this->assertSame('env-view-retry', $context['contract']->fresh()->docusign_envelope_id);
        $this->withHeader('Authorization', 'Bearer '.$context['token'])->postJson($path)
            ->assertOk()->assertJsonPath('envelope_id', 'env-view-retry');
    }

    private function bindDocuSignFakes(int $createTimes, int $recipientViewTimes, string $newEnvelopeId = 'env-new', int $requestTimes = 1): void
    {
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('estaConfigurado')->times($requestTimes)->andReturnTrue();
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->zeroOrMoreTimes()->andReturn([
            'status' => 'sent', 'recipients' => [['recipient_id' => '1', 'status' => 'delivered']],
            'document' => ['document_id' => '1', 'sha256' => hash('sha256', self::PDF_FIXTURE_CONTENT)],
        ]);
        $docuSign->shouldReceive('construirReturnUrl')->andReturn('https://example.test/contract-return');
        $docuSign->shouldReceive('configurationDiagnostics')->andReturn(['ok' => true, 'checks' => [], 'missing' => []]);
        $docuSign->shouldReceive('runtimeDiagnosticsFromException')->andReturn([]);

        $createExpectation = $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida');
        $createTimes > 0 ? $createExpectation->times($createTimes)->andReturn($newEnvelopeId) : $createExpectation->never();

        $recipientExpectation = $docuSign->shouldReceive('crearRecipientView');
        $recipientViewTimes > 0 ? $recipientExpectation->times($recipientViewTimes)->andReturn('https://example.test/sign') : $recipientExpectation->never();

        $this->app->instance(DocuSignServicio::class, $docuSign);

        $pdf = Mockery::mock(ContratoPdfServicio::class);
        $pdf->shouldReceive('guardarContratoReserva')->andReturn('contracts/reservations/fake-lifecycle.pdf');
        $pdfPath = $this->makePdfFixture();
        $pdf->shouldReceive('sha256')->andReturn(hash_file('sha256', $pdfPath));
        $pdf->shouldReceive('rutaAbsolutaContratoReserva')->andReturn($pdfPath);
        $pdf->shouldReceive('limpiarRutaAbsoluta')->zeroOrMoreTimes();
        $this->app->instance(ContratoPdfServicio::class, $pdf);
    }

    public function test_legacy_unsigned_active_envelope_is_archived_and_automatically_upgraded(): void
    {
        \Illuminate\Support\Facades\Storage::fake('charter_private');
        $context = $this->createContractContext();
        $context['contract']->update([
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => 'env-legacy-active',
        ]);
        $this->markEnvelopeDocumentCurrent($context['contract'], 'contracts/current-charter-v2.pdf');
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $oldPdf = "%PDF-1.4\nlegacy charter\n%%EOF";
        $oldHash = hash('sha256', $oldPdf);
        $docuSign->shouldReceive('estaConfigurado')->once()->andReturnTrue();
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->with('env-legacy-active', true)->andReturn(
            ['status' => 'sent', 'recipients' => [['recipient_id' => '1', 'status' => 'delivered']],
                'created_at' => '2026-12-01T10:00:00Z', 'status_changed_at' => '2026-12-02T10:00:00Z',
                'document' => ['document_id' => '1', 'sha256' => $oldHash, 'content' => $oldPdf]],
        );
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->with('env-legacy-active', false, false)->andReturn(
            ['status' => 'voided', 'recipients' => [['recipient_id' => '1', 'status' => 'delivered']],
                'status_changed_at' => '2026-12-31T10:00:00Z',
                'document' => ['document_id' => '1', 'sha256' => $oldHash]],
        );
        $docuSign->shouldReceive('descargarDocumentoEnvelopeCharter')->never();
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->once()->with('env-legacy-active', Mockery::type('string'))->andReturn(['status' => 'voided']);
        $docuSign->shouldReceive('construirReturnUrl')->once()->andReturn('https://example.test/return');
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->once()->andReturn('env-charter-v2');
        $docuSign->shouldReceive('crearRecipientView')->once()->andReturn('https://example.test/sign');
        $this->app->instance(DocuSignServicio::class, $docuSign);
        $newPdfPath = $this->makePdfFixture();
        $currentPdfHash = hash('sha256', self::PDF_FIXTURE_CONTENT);
        $pdf = Mockery::mock(ContratoPdfServicio::class)->makePartial();
        $pdf->shouldReceive('sha256')->with('contracts/current-charter-v2.pdf')->zeroOrMoreTimes()->andReturn($currentPdfHash);
        $pdf->shouldReceive('sha256')->with('contracts/reservations/'.$context['reservation']->id.'/envelope-history/env-legacy-active_x.pdf')
            ->zeroOrMoreTimes()->andReturn($oldHash);
        $pdf->shouldReceive('archivarDocumentoEnvelope')->once()->andReturn([
            'path' => 'contracts/reservations/'.$context['reservation']->id.'/envelope-history/env-legacy-active_x.pdf', 'sha256' => $oldHash]);
        $pdf->shouldReceive('guardarContratoReserva')->never();
        $pdf->shouldReceive('rutaAbsolutaContratoReserva')->andReturn($newPdfPath);
        $pdf->shouldReceive('limpiarRutaAbsoluta')->zeroOrMoreTimes();
        $this->app->instance(ContratoPdfServicio::class, $pdf);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertOk()->assertJsonPath('envelope_id', 'env-charter-v2')
            ->assertJsonPath('signing_url', 'https://example.test/sign');

        $fresh = $context['contract']->fresh();
        self::assertSame('env-charter-v2', $fresh->docusign_envelope_id);
        self::assertSame('env-legacy-active', data_get($fresh->terms_snapshot, 'envelope_history.0.envelope_id'));
        self::assertSame($oldHash, data_get($fresh->terms_snapshot, 'envelope_history.0.remote_document_sha256'));
        self::assertSame('auto_completed', data_get($fresh->terms_snapshot, 'docusign.replacement_operation.stage'));
    }

    public function test_legacy_envelope_with_partial_signature_is_not_automatically_cancelled(): void
    {
        $context = $this->createContractContext();
        $context['contract']->update(['status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => 'env-legacy-partial']);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('estaConfigurado')->once()->andReturnTrue();
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->with('env-legacy-partial', true)->andReturn([
            'status' => 'sent', 'recipients' => [['recipient_id' => '1', 'status' => 'completed']],
            'document' => ['document_id' => '1', 'sha256' => str_repeat('a', 64)],
        ]);
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->never();
        $docuSign->shouldReceive('descargarDocumentoEnvelopeCharter')->never();
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->never();
        $this->app->instance(DocuSignServicio::class, $docuSign);
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertStatus(409)->assertJsonPath('code', 'CONTRACT_ENVELOPE_DOCUMENT_REVIEW_REQUIRED');
        self::assertSame('env-legacy-partial', $context['contract']->fresh()->docusign_envelope_id);
    }

    public function test_automatic_replacement_recovers_when_old_envelope_was_voided_before_local_commit(): void
    {
        $context = $this->createContractContext();
        $oldPdf = "%PDF-1.4\nlegacy charter\n%%EOF";
        $oldHash = hash('sha256', $oldPdf);
        $archivePath = 'contracts/reservations/'.$context['reservation']->id.'/envelope-history/env-auto-recovery.pdf';
        $context['contract']->update([
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => 'env-auto-recovery',
            'terms_snapshot' => ['docusign' => ['replacement_operation' => [
                'automatic' => true, 'key_hash' => hash('sha256', 'charter-auto-v2:'.$context['contract']->id.':env-auto-recovery'),
                'stage' => 'auto_voiding', 'envelope_id' => 'env-auto-recovery',
                'staged_pdf_path' => $archivePath, 'staged_pdf_sha256' => $oldHash,
            ]]],
        ]);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('estaConfigurado')->once()->andReturnTrue();
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->with('env-auto-recovery', false)->andReturn([
            'status' => 'voided', 'status_changed_at' => '2026-12-31T10:00:00Z',
            'recipients' => [['recipient_id' => '1', 'status' => 'delivered']],
            'document' => ['document_id' => '1', 'sha256' => $oldHash],
        ]);
        $docuSign->shouldReceive('descargarDocumentoEnvelopeCharter')->never();
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->never();
        $docuSign->shouldReceive('construirReturnUrl')->once()->andReturn('https://example.test/return');
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->once()->andReturn('env-auto-recovered-v2');
        $docuSign->shouldReceive('crearRecipientView')->once()->andReturn('https://example.test/sign');
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $newPdfPath = $this->makePdfFixture();
        $newHash = hash_file('sha256', $newPdfPath);
        $pdf = Mockery::mock(ContratoPdfServicio::class)->makePartial();
        $pdf->shouldReceive('sha256')->with($archivePath)->once()->andReturn($oldHash);
        $pdf->shouldReceive('sha256')->with('contracts/reservations/fake-lifecycle.pdf')->zeroOrMoreTimes()->andReturn($newHash);
        $pdf->shouldReceive('archivarDocumentoEnvelope')->never();
        $pdf->shouldReceive('guardarContratoReserva')->once()->andReturn('contracts/reservations/fake-lifecycle.pdf');
        $pdf->shouldReceive('rutaAbsolutaContratoReserva')->andReturn($newPdfPath);
        $pdf->shouldReceive('limpiarRutaAbsoluta')->zeroOrMoreTimes();
        $this->app->instance(ContratoPdfServicio::class, $pdf);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertOk()->assertJsonPath('envelope_id', 'env-auto-recovered-v2');
        $fresh = $context['contract']->fresh();
        self::assertSame('env-auto-recovered-v2', $fresh->docusign_envelope_id);
        self::assertSame($archivePath, data_get($fresh->terms_snapshot, 'envelope_history.0.archived_remote_pdf_path'));
        self::assertSame($oldHash, data_get($fresh->terms_snapshot, 'envelope_history.0.remote_document_sha256'));
    }

    public function test_legacy_unsigned_pdf_is_archived_and_replaced_with_versioned_current_pdf(): void
    {
        $context = $this->createContractContext();
        $context['contract']->update([
            'contract_pdf_path' => 'contracts/legacy-charter.pdf',
            'terms_snapshot' => ['legacy_marker' => 'preserve'],
        ]);
        $this->bindDocuSignFakes(createTimes: 1, recipientViewTimes: 1, newEnvelopeId: 'env-current-doc');

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertOk()
            ->assertJsonPath('envelope_id', 'env-current-doc');

        $fresh = $context['contract']->fresh();
        $document = data_get($fresh->terms_snapshot, 'contract_document');
        self::assertSame(ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION, $document['template_version']);
        self::assertSame($fresh->contract_pdf_path, $document['pdf_path']);
        self::assertSame(hash_file('sha256', $this->latestPdfFixture()), $document['pdf_sha256']);
        self::assertSame('contracts/legacy-charter.pdf', data_get($fresh->terms_snapshot, 'document_history.0.path'));
        self::assertSame($document['pdf_sha256'], data_get($fresh->terms_snapshot, 'docusign.pdf_sha256_for_envelope'));
        self::assertSame($document['pdf_path'], data_get($fresh->terms_snapshot, 'docusign.pdf_path_for_envelope'));
        self::assertSame('env-current-doc', $fresh->docusign_envelope_id);
    }

    public function test_real_laravel_pdf_bytes_and_envelope_input_share_the_persisted_sha256(): void
    {
        \Illuminate\Support\Facades\Storage::fake('charter_private');
        $context = $this->createContractContext();
        $sentPdfHash = null;
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('estaConfigurado')->once()->andReturnTrue();
        $docuSign->shouldReceive('construirReturnUrl')->once()->andReturn('https://example.test/return');
        $docuSign->shouldReceive('configurationDiagnostics')->andReturn([]);
        $docuSign->shouldReceive('runtimeDiagnosticsFromException')->andReturn([]);
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->once()->withArgs(
            function (string $absolutePath) use (&$sentPdfHash): bool {
                self::assertFileExists($absolutePath);
                $bytes = file_get_contents($absolutePath);
                self::assertIsString($bytes);
                self::assertStringStartsWith('%PDF-', $bytes);
                $sentPdfHash = hash('sha256', $bytes);

                return true;
            },
        )->andReturn('env-real-laravel-pdf');
        $docuSign->shouldReceive('crearRecipientView')->once()->andReturn('https://example.test/sign');
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertOk()
            ->assertJsonPath('envelope_id', 'env-real-laravel-pdf');

        $fresh = $context['contract']->fresh();
        $documentHash = data_get($fresh->terms_snapshot, 'contract_document.pdf_sha256');
        self::assertSame($documentHash, $sentPdfHash);
        self::assertSame($documentHash, data_get($fresh->terms_snapshot, 'docusign.pdf_sha256_for_envelope'));
        self::assertSame(ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
            data_get($fresh->terms_snapshot, 'docusign.template_version'));
    }

    public function test_admin_replacement_archives_old_pdf_and_creates_one_new_envelope_for_same_reservation(): void
    {
        \Illuminate\Support\Facades\Storage::fake('charter_private');
        $context = $this->createContractContext();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $adminToken = TokenApi::issue($admin, 'charter-envelope-replacement-admin');
        $oldPdf = "%PDF-1.4\nold charter design\n%%EOF";
        $oldHash = hash('sha256', $oldPdf);
        $context['contract']->update([
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => 'env-charter-old',
            'terms_snapshot' => ['commercial_snapshot' => ['price' => 15000, 'currency' => 'USD', 'passengers' => 2]],
        ]);

        $newPdfPath = $this->makePdfFixture();
        $newPdfHash = hash_file('sha256', $newPdfPath);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->with('env-charter-old')->andReturn([
            'envelope_id' => 'env-charter-old', 'status' => 'sent', 'created_at' => '2026-12-01T10:00:00Z',
            'status_changed_at' => '2026-12-02T10:00:00Z', 'recipients' => [['recipient_id' => '1', 'status' => 'created']],
            'document' => ['document_id' => '1', 'name' => 'Contrato.pdf', 'type' => 'content', 'sha256' => $oldHash],
        ]);
        $docuSign->shouldReceive('descargarDocumentoEnvelopeCharter')->once()->with('env-charter-old', '1')->andReturn($oldPdf);
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->once()->with('env-charter-old', Mockery::type('string'))->andReturn(['status' => 'voided']);
        $docuSign->shouldReceive('estaConfigurado')->once()->andReturnTrue();
        $docuSign->shouldReceive('construirReturnUrl')->once()->andReturn('https://example.test/contract-return');
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->once()->andReturn('env-charter-v2');
        $docuSign->shouldReceive('crearRecipientView')->once()->andReturn('https://example.test/sign');
        $docuSign->shouldReceive('configurationDiagnostics')->andReturn([]);
        $docuSign->shouldReceive('runtimeDiagnosticsFromException')->andReturn([]);
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $pdf = Mockery::mock(ContratoPdfServicio::class)->makePartial();
        $pdf->shouldReceive('sha256')->with('contracts/reservations/'.$context['reservation']->id.'/envelope-history/env-charter-old_x.pdf')
            ->zeroOrMoreTimes()->andReturn($oldHash);
        $pdf->shouldReceive('archivarDocumentoEnvelope')->once()->with($context['reservation']->id, 'env-charter-old', $oldPdf)
            ->andReturn(['path' => 'contracts/reservations/'.$context['reservation']->id.'/envelope-history/env-charter-old_x.pdf', 'sha256' => $oldHash]);
        $pdf->shouldReceive('sha256')->with('contracts/charter-v2.pdf')->zeroOrMoreTimes()->andReturn($newPdfHash);
        $pdf->shouldReceive('guardarContratoReserva')->once()->andReturn('contracts/charter-v2.pdf');
        $pdf->shouldReceive('rutaAbsolutaContratoReserva')->zeroOrMoreTimes()->andReturn($newPdfPath);
        $pdf->shouldReceive('limpiarRutaAbsoluta')->zeroOrMoreTimes();
        $this->app->instance(ContratoPdfServicio::class, $pdf);

        $response = $this->withToken($adminToken)->withHeader('Idempotency-Key', 'charter-replacement-request-001')
            ->postJson('/api/v1/admin/reservations/'.$context['reservation']->id.'/contract-envelope-review/replace', [
                'confirmation' => 'REEMPLAZAR_ENVELOPE_CHARTER',
                'reason' => 'Actualizar el documento al diseño contractual vigente aprobado.',
                'expected_envelope_id' => 'env-charter-old', 'expected_document_sha256' => $oldHash,
            ])->assertOk()->assertJsonPath('replacement.completed', true)
            ->assertJsonPath('replacement.new_envelope_id', 'env-charter-v2');
        $this->withToken($adminToken)->withHeader('Idempotency-Key', 'charter-replacement-request-001')
            ->postJson('/api/v1/admin/reservations/'.$context['reservation']->id.'/contract-envelope-review/replace', [
                'confirmation' => 'REEMPLAZAR_ENVELOPE_CHARTER',
                'reason' => 'Actualizar el documento al diseño contractual vigente aprobado.',
                'expected_envelope_id' => 'env-charter-old', 'expected_document_sha256' => $oldHash,
            ])->assertOk()->assertJsonPath('replacement.new_envelope_id', 'env-charter-v2');

        $fresh = $context['contract']->fresh();
        self::assertSame('env-charter-v2', $fresh->docusign_envelope_id);
        self::assertSame($context['reservation']->id, $fresh->reservation_id);
        self::assertSame('env-charter-old', data_get($fresh->terms_snapshot, 'envelope_history.0.envelope_id'));
        self::assertSame($oldHash, data_get($fresh->terms_snapshot, 'envelope_history.0.remote_document_sha256'));
        self::assertSame(ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
            data_get($fresh->terms_snapshot, 'contract_document.template_version'));
        self::assertSame(15000, data_get($fresh->terms_snapshot, 'commercial_snapshot.price'));
        self::assertSame('USD', data_get($fresh->terms_snapshot, 'commercial_snapshot.currency'));
        self::assertNotEmpty(data_get($fresh->terms_snapshot, 'envelope_history.0.archived_remote_pdf_path'));
    }

    public function test_admin_replacement_cannot_mutate_completed_contract(): void
    {
        $context = $this->createContractContext();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $context['contract']->update([
            'status' => 'completed', 'docusign_status' => 'completed', 'docusign_envelope_id' => 'env-charter-signed',
            'completed_at' => now(), 'signed_pdf_path' => 'contracts/signed-charter.pdf',
            'terms_snapshot' => ['signed_terms' => ['price' => 15000, 'currency' => 'USD']],
        ]);
        $before = $context['contract']->fresh()->getAttributes();
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->never();
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->never();
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->never();
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->withToken(TokenApi::issue($admin, 'charter-envelope-signed-contract'))
            ->withHeader('Idempotency-Key', 'charter-signed-contract-replace-1')
            ->postJson('/api/v1/admin/reservations/'.$context['reservation']->id.'/contract-envelope-review/replace', [
                'confirmation' => 'REEMPLAZAR_ENVELOPE_CHARTER',
                'reason' => 'Inspección de contrato firmado para validar inmutabilidad.',
                'expected_envelope_id' => 'env-charter-signed',
                'expected_document_sha256' => hash('sha256', self::PDF_FIXTURE_CONTENT),
            ])->assertStatus(422)->assertJsonPath('code', 'COMPLETED_CONTRACT_IMMUTABLE');

        self::assertSame($before, $context['contract']->fresh()->getAttributes());
    }

    public function test_replacement_resumes_after_old_envelope_was_cancelled_and_new_creation_failed(): void
    {
        $context = $this->createContractContext();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $adminToken = TokenApi::issue($admin, 'charter-envelope-recovery-admin');
        $oldPdf = "%PDF-1.4\nold charter design\n%%EOF";
        $oldHash = hash('sha256', $oldPdf);
        $context['contract']->update([
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => 'env-charter-recovery-old',
            'terms_snapshot' => ['commercial_snapshot' => ['price' => 15000, 'currency' => 'USD', 'passengers' => 2]],
        ]);
        $newPdfPath = $this->makePdfFixture();
        $newPdfHash = hash_file('sha256', $newPdfPath);
        $newPdfRelativePath = 'contracts/reservations/'.$context['reservation']->id.'/recovered-v2.pdf';

        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->andReturn([
            'envelope_id' => 'env-charter-recovery-old', 'status' => 'sent',
            'recipients' => [['recipient_id' => '1', 'status' => 'created']],
            'document' => ['document_id' => '1', 'sha256' => $oldHash],
        ]);
        $docuSign->shouldReceive('descargarDocumentoEnvelopeCharter')->once()->andReturn($oldPdf);
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->once()->andReturn(['status' => 'voided']);
        $docuSign->shouldReceive('estaConfigurado')->twice()->andReturn(false, true);
        $docuSign->shouldReceive('buildConfigurationErrorMessage')->once()->andReturn('DocuSign TEST simulado no disponible');
        $docuSign->shouldReceive('configurationDiagnostics')->once()->andReturn([]);
        $docuSign->shouldReceive('construirReturnUrl')->once()->andReturn('https://example.test/contract-return');
        $docuSign->shouldReceive('crearEnvelopeParaFirmaEmbebida')->once()->andReturn('env-charter-recovery-v2');
        $docuSign->shouldReceive('crearRecipientView')->once()->andReturn('https://example.test/sign');
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $pdf = Mockery::mock(ContratoPdfServicio::class);
        $pdf->shouldReceive('archivarDocumentoEnvelope')->once()->andReturn([
            'path' => 'contracts/reservations/'.$context['reservation']->id.'/envelope-history/recovery.pdf',
            'sha256' => $oldHash,
        ]);
        $pdf->shouldReceive('sha256')->with($newPdfRelativePath)->andReturn($newPdfHash);
        $pdf->shouldReceive('guardarContratoReserva')->once()->andReturn($newPdfRelativePath);
        $pdf->shouldReceive('rutaAbsolutaContratoReserva')->zeroOrMoreTimes()->andReturn($newPdfPath);
        $pdf->shouldReceive('limpiarRutaAbsoluta')->zeroOrMoreTimes();
        $this->app->instance(ContratoPdfServicio::class, $pdf);

        $route = '/api/v1/admin/reservations/'.$context['reservation']->id.'/contract-envelope-review/replace';
        $payload = [
            'confirmation' => 'REEMPLAZAR_ENVELOPE_CHARTER',
            'reason' => 'Actualizar contrato después de una falla temporal de creación.',
            'expected_envelope_id' => 'env-charter-recovery-old', 'expected_document_sha256' => $oldHash,
        ];
        $this->withToken($adminToken)->withHeader('Idempotency-Key', 'charter-recovery-request-0001')
            ->postJson($route, $payload)->assertStatus(503)
            ->assertJsonPath('code', 'CHARTER_REPLACEMENT_RETRY_REQUIRED');
        self::assertNull($context['contract']->fresh()->docusign_envelope_id);
        self::assertSame('new_envelope_failed', data_get($context['contract']->fresh()->terms_snapshot,
            'docusign.replacement_operation.stage'));
        self::assertSame('env-charter-recovery-old', data_get($context['contract']->fresh()->terms_snapshot,
            'envelope_history.0.envelope_id'));
        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertStatus(409)->assertJsonPath('code', 'CONTRACT_ENVELOPE_REPLACEMENT_IN_PROGRESS');

        $this->withToken($adminToken)->withHeader('Idempotency-Key', 'charter-recovery-request-0002')
            ->postJson($route, $payload)->assertOk()
            ->assertJsonPath('replacement.new_envelope_id', 'env-charter-recovery-v2');
        self::assertSame('env-charter-recovery-v2', $context['contract']->fresh()->docusign_envelope_id);
        self::assertCount(1, data_get($context['contract']->fresh()->terms_snapshot, 'envelope_history'));
        self::assertSame(ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
            data_get($context['contract']->fresh()->terms_snapshot, 'contract_document.template_version'));
    }

    public function test_partial_signature_requires_explicit_admin_review_and_blocks_customer_signing(): void
    {
        $context = $this->createContractContext();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $context['contract']->update(['status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => 'env-partial']);
        $remotePdf = "%PDF-1.4\npartial old contract\n%%EOF";
        $remoteHash = hash('sha256', $remotePdf);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->once()->andReturn([
            'envelope_id' => 'env-partial', 'status' => 'sent',
            'recipients' => [['recipient_id' => '1', 'status' => 'completed'], ['recipient_id' => '2', 'status' => 'created']],
            'document' => ['document_id' => '1', 'sha256' => $remoteHash],
        ]);
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->never();
        $docuSign->shouldReceive('estaConfigurado')->never();
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->withToken(TokenApi::issue($admin, 'charter-partial-signature-review'))
            ->withHeader('Idempotency-Key', 'charter-partial-replacement-0001')
            ->postJson('/api/v1/admin/reservations/'.$context['reservation']->id.'/contract-envelope-review/replace', [
                'confirmation' => 'REEMPLAZAR_ENVELOPE_CHARTER',
                'reason' => 'Revisión requerida debido a una firma parcial del envelope.',
                'expected_envelope_id' => 'env-partial', 'expected_document_sha256' => $remoteHash,
            ])->assertStatus(409)->assertJsonPath('code', 'PARTIAL_SIGNATURE_REVIEW_REQUIRED');

        $this->withHeader('Authorization', 'Bearer '.$context['token'])
            ->postJson('/api/v1/cliente/reservas/'.$context['reservation']->id.'/contrato/docusign')
            ->assertStatus(409)->assertJsonPath('code', 'CONTRACT_ENVELOPE_REPLACEMENT_IN_PROGRESS');

        self::assertSame('env-partial', $context['contract']->fresh()->docusign_envelope_id);
        self::assertSame('partial_review_required', data_get($context['contract']->fresh()->terms_snapshot,
            'docusign.replacement_operation.stage'));
    }

    public function test_replacement_route_requires_configured_financial_admin_capability(): void
    {
        $context = $this->createContractContext();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        config(['charter_payments.financial_admin_user_ids' => []]);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->never();
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->never();
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->withToken(TokenApi::issue($admin, 'charter-replacement-no-permission'))
            ->getJson('/api/v1/admin/reservations/'.$context['reservation']->id.'/contract-envelope-review')
            ->assertForbidden();
    }

    public function test_second_admin_request_cannot_enter_an_active_replacement_operation(): void
    {
        $context = $this->createContractContext();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $context['contract']->update([
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => 'env-charter-lock',
            'terms_snapshot' => ['docusign' => ['replacement_operation' => [
                'stage' => 'inspecting', 'key_hash' => hash('sha256', 'first-admin-operation-key'),
            ]]],
        ]);
        $docuSign = Mockery::mock(DocuSignServicio::class);
        $docuSign->shouldReceive('inspeccionarEnvelopeCharter')->never();
        $docuSign->shouldReceive('cancelarEnvelopeCharter')->never();
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->withToken(TokenApi::issue($admin, 'charter-replacement-concurrency'))
            ->withHeader('Idempotency-Key', 'another-admin-operation-key')
            ->postJson('/api/v1/admin/reservations/'.$context['reservation']->id.'/contract-envelope-review/replace', [
                'confirmation' => 'REEMPLAZAR_ENVELOPE_CHARTER',
                'reason' => 'Revisión concurrente simulada del envelope activo.',
                'expected_envelope_id' => 'env-charter-lock',
                'expected_document_sha256' => hash('sha256', self::PDF_FIXTURE_CONTENT),
            ])->assertStatus(409)->assertJsonPath('code', 'CONTRACT_ENVELOPE_REPLACEMENT_IN_PROGRESS');

        self::assertSame('env-charter-lock', $context['contract']->fresh()->docusign_envelope_id);
    }

    private array $pdfFixtures = [];

    private function makePdfFixture(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'charter-doc-');
        file_put_contents($path, self::PDF_FIXTURE_CONTENT);
        $this->pdfFixtures[] = $path;

        return $path;
    }

    private function latestPdfFixture(): string
    {
        return $this->pdfFixtures[array_key_last($this->pdfFixtures)];
    }

    private function markEnvelopeDocumentCurrent(ContratoReserva $contract, string $path): void
    {
        $hash = hash('sha256', self::PDF_FIXTURE_CONTENT);
        $terms = [
            'contract_document' => [
                'template_version' => ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
                'document_version' => 1,
                'pdf_sha256' => $hash,
                'signature_anchor' => '/sig_cliente/',
                'pdf_path' => $path,
            ],
            'docusign' => [
                'template_version' => ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION,
                'document_version' => 1,
                'pdf_sha256_for_envelope' => $hash,
                'pdf_path_for_envelope' => $path,
            ],
        ];
        $contract->update(['contract_pdf_path' => $path, 'terms_snapshot' => $terms]);
        $pdf = Mockery::mock(ContratoPdfServicio::class);
        $pdf->shouldReceive('sha256')->andReturn($hash);
        $this->app->instance(ContratoPdfServicio::class, $pdf);
    }

    /**
     * @return array{user: Usuario, token: string, reservation: Reserva, contract: ContratoReserva}
     */
    private function createContractContext(): array
    {
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $providerUser = Usuario::factory()->create(['role' => Usuario::ROLE_PROVIDER, 'status' => 'active']);
        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id,
            'company_name' => 'DocuSign Lifecycle Provider',
            'commercial_name' => 'DocuSign Lifecycle Provider',
            'approval_status' => 'approved',
        ]);
        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id,
            'model' => 'Citation Lifecycle',
            'registration' => 'XA-'.strtoupper(substr(uniqid(), -7)),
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
            'departure_datetime' => now()->addDays(5),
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
            'reservation_code' => 'PV-LIFECYCLE-'.$flightRequest->id,
            'status' => 'pending_payment',
            'total_amount' => 15000,
            'currency' => 'USD',
        ]);
        $contract = ContratoReserva::query()->create([
            'reservation_id' => $reservation->id,
            'contract_code' => 'CTR-LIFECYCLE-'.$flightRequest->id,
            'status' => 'generated',
            'signer_name' => $client->name,
            'signer_email' => $client->email,
        ]);

        $token = TokenApi::issue($client, 'test-docusign-lifecycle');

        return [
            'user' => $client,
            'token' => $token,
            'reservation' => $reservation->fresh(['contract']),
            'contract' => $contract,
        ];
    }
}
