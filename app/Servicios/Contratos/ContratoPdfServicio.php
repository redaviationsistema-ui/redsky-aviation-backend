<?php

namespace App\Servicios\Contratos;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ContratoPdfServicio
{
    public const CURRENT_CHARTER_TEMPLATE_VERSION = 'sky-group-llc-charter-v2';

    /** @var array<string, true> */
    private array $temporaryCopies = [];

    public function guardarContratoReserva(string $contractCode, int $reservationId, array $payload): string
    {
        $relativePath = sprintf(
            'contracts/reservations/%d/%s_%s.pdf',
            $reservationId,
            strtolower($contractCode),
            Str::uuid()
        );

        $pdf = Pdf::loadView('pdf.contract', $payload)->setPaper('letter');

        $this->storeNewPrivatePdf($relativePath, $this->renderCharterContents($pdf));

        return $relativePath;
    }

    /** Render an Empty Legs document into private storage without touching Charter contract paths. */
    public function guardarEmptyLegContract(string $contractUuid, int $version, array $snapshot, bool $demo = false, string $viewName = 'pdf.empty_leg_contract', string $scope = 'live'): array
    {
        $safeUuid = preg_replace('/[^A-Za-z0-9_-]/', '', $contractUuid) ?: throw new \InvalidArgumentException('Invalid Empty Legs contract identifier.');
        if ($version < 1) {
            throw new \InvalidArgumentException('Invalid Empty Legs contract document version.');
        }
        if (! in_array($scope, ['test', 'live'], true)) {
            throw new \InvalidArgumentException('Invalid Empty Legs financial scope.');
        }
        $artifactHash = null;
        if (preg_match('/^pdf\.empty_leg_contract_artifacts\.(?:default|sky_group_executive)\.([a-f0-9]{64})$/D', $viewName, $match)) {
            $artifactHash = $match[1];
            $artifactPath = resource_path('views/'.str_replace('.', '/', $viewName).'.blade.php');
            if (! is_file($artifactPath) || ! hash_equals($artifactHash, hash_file('sha256', $artifactPath))) {
                throw new \RuntimeException('Empty Legs immutable PDF artifact integrity check failed.');
            }
        }
        abort_unless($artifactHash !== null || in_array($viewName, ['pdf.empty_leg_contract', 'pdf.empty_leg_contract_sky_group_draft'], true), 409, 'empty_leg_contract_view_not_allowed');
        $pdf = Pdf::setOption([
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
            'dpi' => 96,
        ])->loadView($viewName, ['snapshot' => $snapshot, 'documentVersion' => $version, 'demo' => $demo])->setPaper('a4');
        $contents = $pdf->output();
        $relativePath = sprintf('contracts/empty-legs/%s/%s/v%d_%s.pdf', $scope, $safeUuid, $version, Str::uuid());
        $disk = Storage::disk('charter_private');
        if ($disk->exists($relativePath) || $disk->put($relativePath, $contents) !== true) {
            throw new \RuntimeException('No fue posible guardar el PDF Empty Legs en almacenamiento privado.');
        }

        return ['path' => $relativePath, 'sha256' => hash('sha256', $contents)];
    }

    public function guardarContratoReservaDesdeHtml(string $contractCode, int $reservationId, string $html): string
    {
        $relativePath = sprintf(
            'contracts/reservations/%d/%s_%s.pdf',
            $reservationId,
            strtolower($contractCode),
            Str::uuid()
        );

        $pdf = Pdf::setOption([
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
            'dpi' => 96,
        ])->loadHTML($this->normalizeHtmlDocument($html))->setPaper('letter');

        $this->storeNewPrivatePdf($relativePath, $this->renderCharterContents($pdf));

        return $relativePath;
    }

    public function guardarContratoFirmadoManual(string $contractCode, int $reservationId, array $payload): string
    {
        $relativePath = sprintf(
            'contracts/reservations/%d/signed_manual_%s_%s.pdf',
            $reservationId,
            strtolower($contractCode),
            Str::uuid()
        );

        $pdf = Pdf::loadView('pdf.contract', $payload)->setPaper('letter');

        $this->storeNewPrivatePdf($relativePath, $this->renderCharterContents($pdf));

        return $relativePath;
    }

    public function guardarPdfFirmado(int $reservationId, string $envelopeId, string $pdfContent): string
    {
        $relativePath = sprintf(
            'contracts/reservations/%d/signed_%s_%s.pdf',
            $reservationId,
            preg_replace('/[^A-Za-z0-9_-]/', '', $envelopeId),
            Str::uuid()
        );

        $this->storeNewPrivatePdf($relativePath, $pdfContent);

        return $relativePath;
    }

    /** Store an immutable copy of a remote envelope document for Charter history. */
    public function archivarDocumentoEnvelope(
        int $reservationId,
        string $envelopeId,
        string $pdfContent,
        ?string $correlationId = null,
        ?int $flightRequestId = null,
    ): array
    {
        if ($reservationId < 1 || ! $this->isValidPdfPayload($pdfContent)) {
            throw new \InvalidArgumentException('Invalid historical Charter envelope document.');
        }
        $safeEnvelopeId = preg_replace('/[^A-Za-z0-9_-]/', '', $envelopeId) ?: throw new \InvalidArgumentException('Invalid envelope identifier.');
        $sha256 = hash('sha256', $pdfContent);
        $relativePath = sprintf('contracts/reservations/%d/envelope-history/%s_%s.pdf', $reservationId, $safeEnvelopeId, $sha256);
        $writeResult = null;
        $lastFailure = null;
        $failurePhase = 'open_persistent_disk';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $disk = Storage::disk('charter_private');
                $failurePhase = 'check_existing_object';
                $alreadyExists = $disk->exists($relativePath);
                if (! $alreadyExists) {
                    $failurePhase = 'write_object';
                    if ($disk->put($relativePath, $pdfContent) !== true) {
                        throw new \RuntimeException('Private storage did not confirm the historical PDF write.');
                    }
                }
                $failurePhase = 'verify_object_exists';
                if (! $disk->exists($relativePath)) {
                    throw new \RuntimeException('Historical PDF is not visible after the storage write.');
                }
                $failurePhase = 'read_back_and_verify_integrity';
                $storedContent = $disk->get($relativePath);
                if (! is_string($storedContent) || strlen($storedContent) !== strlen($pdfContent)
                    || ! $this->isValidPdfPayload($storedContent) || ! hash_equals($sha256, hash('sha256', $storedContent))) {
                    throw new \RuntimeException('Historical Charter PDF failed storage readback integrity verification.');
                }
                $writeResult = $alreadyExists ? 'existing_object_verified' : 'written_and_verified';
                $lastFailure = null;
                break;
            } catch (\Throwable $exception) {
                $lastFailure = $exception;
                if ($attempt < 2) usleep(50_000);
            }
        }
        if ($lastFailure !== null) {
            $exceptionCode = (int) $lastFailure->getCode();
            Log::error('Charter historical envelope PDF persistence failed after controlled retry.', [
                'correlation_id' => $correlationId,
                'flight_request_id' => $flightRequestId,
                'reservation_id' => $reservationId,
                'envelope_id' => $safeEnvelopeId,
                'operation' => 'archive_envelope_pdf',
                'phase' => $failurePhase,
                'storage_disk' => 'charter_private',
                'write_result' => 'failed_or_readback_unverified',
                'attempts' => 2,
                'pdf_size_bytes' => strlen($pdfContent),
                'pdf_sha256' => $sha256,
                'exception_type' => get_class($lastFailure),
                'storage_http_status' => $exceptionCode >= 100 && $exceptionCode <= 599 ? $exceptionCode : null,
            ]);
            throw $lastFailure;
        }

        Log::info('Charter historical envelope PDF archived and verified.', [
            'correlation_id' => $correlationId,
            'flight_request_id' => $flightRequestId,
            'reservation_id' => $reservationId,
            'envelope_id' => $safeEnvelopeId,
            'operation' => 'archive_envelope_pdf',
            'storage_disk' => 'charter_private',
            'write_result' => $writeResult,
            'pdf_size_bytes' => strlen($pdfContent),
            'pdf_sha256' => $sha256,
        ]);

        return ['path' => $relativePath, 'sha256' => $sha256, 'size_bytes' => strlen($pdfContent), 'disk' => 'charter_private'];
    }

    public function rutaAbsoluta(string $relativePath): string
    {
        $diskName = $this->diskForExistingPath($relativePath);
        $disk = Storage::disk($diskName);
        if (method_exists($disk, 'path')) {
            try {
                return $disk->path($relativePath);
            } catch (\Throwable) {
                // Remote disks need a short lived local copy for the SDK.
            }
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'charter-contract-');
        if ($temporaryPath === false || file_put_contents($temporaryPath, $disk->get($relativePath), LOCK_EX) === false) {
            if ($temporaryPath !== false) @unlink($temporaryPath);
            throw new \RuntimeException('No fue posible preparar temporalmente el PDF privado para DocuSign.');
        }
        $this->temporaryCopies[$temporaryPath] = true;
        return $temporaryPath;
    }

    /** Charter must materialize S3 objects because the DocuSign SDK reads a local filename. */
    public function rutaAbsolutaContratoReserva(string $relativePath): string
    {
        $diskName = $this->diskForExistingPath($relativePath);
        $disk = Storage::disk($diskName);
        $diskConfig = config('filesystems.disks.'.$diskName, []);
        $isRemoteDisk = ($diskConfig['storage_driver'] ?? $diskConfig['driver'] ?? null) === 's3';

        // S3 adapters expose path(), but that path is only a key-shaped string,
        // not a local file that DocuSign's SDK can read.
        if (! $isRemoteDisk && method_exists($disk, 'path')) {
            try {
                $localPath = $disk->path($relativePath);
                if (is_file($localPath) && is_readable($localPath)) {
                    $contents = file_get_contents($localPath);
                    if (is_string($contents) && str_starts_with($contents, '%PDF-')) {
                        return $localPath;
                    }
                }
                throw new \RuntimeException('El documento Charter no es un PDF local legible.');
            } catch (\Throwable) {
                throw new \RuntimeException('El documento Charter no está disponible como PDF local legible.');
            }
        }

        $contents = $disk->get($relativePath);
        if (! is_string($contents) || $contents === '' || ! str_starts_with($contents, '%PDF-')) {
            throw new \RuntimeException('El documento Charter no contiene un PDF válido.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'charter-contract-');
        if ($temporaryPath === false || file_put_contents($temporaryPath, $contents, LOCK_EX) !== strlen($contents)
            || ! is_file($temporaryPath) || ! is_readable($temporaryPath)) {
            if ($temporaryPath !== false) @unlink($temporaryPath);
            throw new \RuntimeException('No fue posible preparar temporalmente el PDF privado para DocuSign.');
        }
        $this->temporaryCopies[$temporaryPath] = true;
        return $temporaryPath;
    }

    public function existe(string $relativePath): bool
    {
        foreach (['charter_private', 'local', 'private'] as $diskName) {
            if (Storage::disk($diskName)->exists($relativePath)) return true;
        }
        return false;
    }

    public function sha256(string $relativePath): ?string
    {
        if (! $this->existe($relativePath)) {
            return null;
        }

        try {
            return hash('sha256', Storage::disk($this->diskForExistingPath($relativePath))->get($relativePath));
        } catch (\Throwable) {
            return null;
        }
    }

    public function diskForExistingPath(string $relativePath): string
    {
        foreach (['charter_private', 'local', 'private'] as $diskName) {
            if (Storage::disk($diskName)->exists($relativePath)) return $diskName;
        }
        throw new \RuntimeException('El documento Charter no está disponible en el almacenamiento configurado.');
    }

    public function limpiarRutaAbsoluta(string $path): void
    {
        if (isset($this->temporaryCopies[$path])) {
            @unlink($path);
            unset($this->temporaryCopies[$path]);
        }
    }

    private function storeNewPrivatePdf(string $path, string $contents): void
    {
        $disk = Storage::disk('charter_private');
        if ($disk->exists($path) || $disk->put($path, $contents) !== true) {
            throw new \RuntimeException('No fue posible persistir el PDF Charter en almacenamiento privado.');
        }
    }

    private function isValidPdfPayload(string $contents): bool
    {
        if (strlen($contents) < 16 || ! str_starts_with($contents, '%PDF-')) return false;
        $tail = substr($contents, -2048);
        return str_contains($tail, '%%EOF');
    }

    private function renderCharterContents(\Barryvdh\DomPDF\PDF $pdf): string
    {
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $fontMetrics = $dompdf->getFontMetrics();
        $regular = $fontMetrics->getFont('DejaVu Sans', 'normal');
        $bold = $fontMetrics->getFont('DejaVu Sans', 'bold');
        $navy = [0.063, 0.114, 0.173];
        $muted = [0.40, 0.44, 0.50];
        $gold = [0.714, 0.604, 0.376];

        $canvas->page_script(static function (int $pageNumber, int $pageCount, $pageCanvas) use ($bold, $regular, $navy, $muted, $gold): void {
            if ($pageNumber === 1) {
                return;
            }

            $pageCanvas->line(42, 43, 570, 43, $gold, 0.8);
            $pageCanvas->text(42, 27, 'SKY GROUP LLC', $bold, 8, $navy);
            $pageCanvas->text(355, 27, 'CONTRATO CHARTER', $regular, 7, $muted);
        });
        $canvas->line(42, 748, 570, 748, $gold, 0.5);
        $canvas->page_text(42, 764, 'SKY GROUP LLC · DOCUMENTO CONFIDENCIAL', $regular, 7, $muted);
        $canvas->page_text(484, 764, 'Página {PAGE_NUM} de {PAGE_COUNT}', $regular, 7, $navy);

        return $pdf->output();
    }

    private function normalizeHtmlDocument(string $html): string
    {
        $normalized = trim($html);

        if ($normalized === '') {
            return '<html><body></body></html>';
        }

        if (! str_contains(strtolower($normalized), '<html')) {
            $normalized = '<html><body>'.$normalized.'</body></html>';
        }

        $normalized = $this->inlineKnownPublicAssets($normalized);

        if (! str_contains($normalized, '/sig_cliente/')) {
            $normalized = preg_replace(
                '/<\/body>/i',
                '<span style="color: transparent; font-size: 1px; line-height: 1px;">/sig_cliente/</span></body>',
                $normalized,
                1,
            ) ?: $normalized.'<span style="color: transparent; font-size: 1px; line-height: 1px;">/sig_cliente/</span>';
        }

        return $normalized;
    }

    private function inlineKnownPublicAssets(string $html): string
    {
        $assets = [
            'MARGEN/image.png' => public_path('MARGEN/image.png'),
            'logo.png' => public_path('logo.png'),
        ];

        foreach ($assets as $needle => $absolutePath) {
            $dataUri = $this->fileToDataUri($absolutePath);
            if (! $dataUri) {
                continue;
            }

            $pattern = '/(<img[^>]+src=["\'])([^"\']*'.preg_quote($needle, '/').'[^"\']*)(["\'][^>]*>)/i';
            $html = preg_replace($pattern, '$1'.$dataUri.'$3', $html) ?: $html;
        }

        return $html;
    }

    private function fileToDataUri(string $absolutePath): ?string
    {
        if (! is_file($absolutePath)) {
            return null;
        }

        $contents = file_get_contents($absolutePath);
        if ($contents === false || $contents === '') {
            return null;
        }

        $mimeType = mime_content_type($absolutePath) ?: 'image/png';

        return 'data:'.$mimeType.';base64,'.base64_encode($contents);
    }
}
