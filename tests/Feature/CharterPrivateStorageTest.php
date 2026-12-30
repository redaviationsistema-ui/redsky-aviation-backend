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
