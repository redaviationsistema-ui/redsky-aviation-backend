<?php

namespace Tests\Feature;

use App\Servicios\Contratos\ContratoPdfServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CharterPrivateStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_contract_is_written_privately_and_readable_after_service_recovery(): void
    {
        Storage::fake('charter_private');
        $service = app(ContratoPdfServicio::class);
        $path = $service->guardarPdfFirmado(41, 'env-safe-test', '%PDF-charter-private');
        $secondPath = $service->guardarPdfFirmado(41, 'env-safe-test', '%PDF-new-version');

        Storage::disk('charter_private')->assertExists($path);
        Storage::disk('charter_private')->assertExists($secondPath);
        self::assertNotSame($path, $secondPath);
        self::assertSame('%PDF-charter-private', Storage::disk('charter_private')->get($path));
        self::assertSame('%PDF-charter-private', file_get_contents(app(ContratoPdfServicio::class)->rutaAbsolutaContratoReserva($path)));
        self::assertStringNotContainsString('public', $path);
    }

    public function test_historical_local_contract_is_readable_without_moving_or_deleting_it(): void
    {
        Storage::fake('charter_private');
        Storage::fake('local');
        Storage::disk('local')->put('contracts/reservations/44/legacy.pdf', '%PDF-legacy-local');
        $service = app(ContratoPdfServicio::class);

        self::assertSame('local', $service->diskForExistingPath('contracts/reservations/44/legacy.pdf'));
        self::assertSame('%PDF-legacy-local', file_get_contents($service->rutaAbsolutaContratoReserva('contracts/reservations/44/legacy.pdf')));
        Storage::disk('local')->assertExists('contracts/reservations/44/legacy.pdf');
    }

    public function test_historical_envelope_pdf_is_durably_archived_read_back_verified_and_idempotent(): void
    {
        Storage::fake('charter_private');
        $service = app(ContratoPdfServicio::class);
        $pdf = "%PDF-1.7\nSKY GROUP LLC historical envelope\n%%EOF";
        $hash = hash('sha256', $pdf);

        $first = $service->archivarDocumentoEnvelope(46, 'env/archive-safe', $pdf, 'corr-archive-test', 327);
        $second = $service->archivarDocumentoEnvelope(46, 'env/archive-safe', $pdf, 'corr-archive-test', 327);

        Storage::disk('charter_private')->assertExists($first['path']);
        self::assertSame($first['path'], $second['path']);
        self::assertSame($hash, $first['sha256']);
        self::assertSame($hash, $second['sha256']);
        self::assertSame(strlen($pdf), $first['size_bytes']);
        self::assertSame('charter_private', $first['disk']);
        self::assertSame($pdf, Storage::disk('charter_private')->get($first['path']));
        self::assertSame($hash, hash('sha256', Storage::disk('charter_private')->get($first['path'])));
        self::assertCount(1, Storage::disk('charter_private')->allFiles('contracts/reservations/46/envelope-history'));
    }

    public function test_incomplete_historical_pdf_is_rejected_before_storage(): void
    {
        Storage::fake('charter_private');
        $this->expectException(\InvalidArgumentException::class);
        app(ContratoPdfServicio::class)->archivarDocumentoEnvelope(47, 'env-truncated', "%PDF-1.7\nno trailer");
    }

    public function test_historical_envelope_archive_retries_a_transient_storage_write_failure(): void
    {
        $pdf = "%PDF-1.7\ntransient storage test\n%%EOF";
        $disk = \Mockery::mock();
        $disk->shouldReceive('exists')->times(3)->andReturn(false, false, true);
        $disk->shouldReceive('put')->once()->andThrow(new RuntimeException('transient object store failure'));
        $disk->shouldReceive('put')->once()->andReturnTrue();
        $disk->shouldReceive('get')->once()->andReturn($pdf);
        Storage::shouldReceive('disk')->with('charter_private')->twice()->andReturn($disk);

        $archive = app(ContratoPdfServicio::class)->archivarDocumentoEnvelope(48, 'env-transient', $pdf);

        self::assertSame(hash('sha256', $pdf), $archive['sha256']);
        self::assertSame(strlen($pdf), $archive['size_bytes']);
    }

    public function test_private_storage_failure_is_reported_and_does_not_return_a_document_path(): void
    {
        $disk = \Mockery::mock();
        $disk->shouldReceive('exists')->once()->andReturnFalse();
        $disk->shouldReceive('put')->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('charter_private')->once()->andReturn($disk);

        $this->expectException(RuntimeException::class);
        app(ContratoPdfServicio::class)->guardarPdfFirmado(42, 'env-storage-fail', '%PDF-unpersisted');
    }

    public function test_remote_private_pdf_is_materialized_temporarily_for_docusign_and_removed(): void
    {
        config(['filesystems.disks.charter_private.storage_driver' => 's3']);
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('exists')->once()->with('contracts/reservations/43/signed.pdf')->andReturnTrue();
        $disk->shouldReceive('path')->never();
        $disk->shouldReceive('get')->once()->with('contracts/reservations/43/signed.pdf')->andReturn('%PDF-from-private-object-store');
        Storage::shouldReceive('disk')->with('charter_private')->andReturn($disk);

        $service = app(ContratoPdfServicio::class);
        $temporaryPath = $service->rutaAbsolutaContratoReserva('contracts/reservations/43/signed.pdf');
        self::assertSame('%PDF-from-private-object-store', file_get_contents($temporaryPath));
        $service->limpiarRutaAbsoluta($temporaryPath);
        self::assertFileDoesNotExist($temporaryPath);
    }

    public function test_remote_private_document_must_contain_a_pdf_before_creating_temporary_copy(): void
    {
        config(['filesystems.disks.charter_private.storage_driver' => 's3']);
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('exists')->once()->with('contracts/reservations/45/invalid.pdf')->andReturnTrue();
        $disk->shouldReceive('path')->never();
        $disk->shouldReceive('get')->once()->with('contracts/reservations/45/invalid.pdf')->andReturn('not a PDF');
        Storage::shouldReceive('disk')->with('charter_private')->andReturn($disk);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('El documento Charter no contiene un PDF válido.');
        app(ContratoPdfServicio::class)->rutaAbsolutaContratoReserva('contracts/reservations/45/invalid.pdf');
    }
}
