<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegBooking;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use App\Servicios\Reservas\IdempotencyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class EmptyLegContractControlador extends ControladorBase
{
    public function __construct(
        private readonly EmptyLegContractService $contracts,
        private readonly IdempotencyService $idempotency,
        private readonly EmptyLegTestAuthorization $testAuthorization,
    ) {}

    public function show(Request $request, int $booking)
    {
        $record = $this->ownedBooking($request, $booking);

        return $this->ok(['contract_state' => $this->contracts->state($record)]);
    }

    public function providerShow(Request $request, int $booking)
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $classifiedTestProvider = $this->testAuthorization->providerHasTestClassification((int) $providerId);
        abort_if($classifiedTestProvider && ! $this->testAuthorization->providerAuthorized((int) $providerId), 404);
        $record = EmptyLegBooking::query()->with('publication.emptyLeg.aircraft')
            ->whereKey($booking)
            ->where('is_test', $classifiedTestProvider)
            ->whereHas('publication.emptyLeg', fn ($query) => $query->where('provider_id', $providerId)->where('is_test', $classifiedTestProvider))
            ->firstOrFail();
        if ($classifiedTestProvider) abort_unless($this->testAuthorization->bookingIsSynthetic($record), 404);

        return $this->ok(['contract_state' => $this->contracts->providerState($record)]);
    }

    public function generate(Request $request, int $booking)
    {
        $this->ownedBooking($request, $booking);

        return $this->idempotency->replayOrRun(
            $request,
            'empty_leg_contract_generate',
            'empty-leg-contract-generate-'.$booking.'-'.now('UTC')->format('YmdHi'),
            ['booking_id' => $booking, 'action' => 'generate'],
            function (string $key) use ($request, $booking) {
                $result = $this->contracts->requestGeneration($booking, (int) $request->user()->id, (int) $request->user()->id, $key);
                $status = (int) $result['status_code'];

                return response()->json([
                    'success' => $status < 400,
                    'code' => $status === 201 || $status === 200 ? null : ($status === 503 ? 'EMPTY_LEG_CONTRACT_GENERATION_FAILED' : 'EMPTY_LEG_CONTRACT_UNAVAILABLE'),
                    'message' => match ($status) {
                        201 => 'El documento del contrato Empty Legs fue generado.',
                        200 => 'El documento contractual ya está disponible.',
                        503 => 'No fue posible generar el documento contractual.',
                        default => 'El contrato definitivo no está disponible para generarse.',
                    },
                    'contract_state' => $result['state'],
                ], $status);
            },
        );
    }

    public function pdf(Request $request, int $booking)
    {
        return $this->download($request, $booking, false);
    }

    public function signedPdf(Request $request, int $booking)
    {
        return $this->download($request, $booking, true);
    }

    private function download(Request $request, int $booking, bool $signed)
    {
        $record = $this->ownedBooking($request, $booking);
        $path = $this->contracts->documentPath($record, $signed);
        abort_unless($path, 404, 'El documento contractual no está disponible.');
        $disk = $this->privateDisk($path);
        abort_unless($disk, 404, 'El documento contractual no está disponible.');

        return Storage::disk($disk)->download($path, 'empty-leg-contract-'.$record->folio.($signed ? '-signed' : '').'.pdf', [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function ownedBooking(Request $request, int $booking): EmptyLegBooking
    {
        $record = EmptyLegBooking::query()->with('publication.emptyLeg.aircraft')
            ->whereKey($booking)->where('client_id', $request->user()->id)->firstOrFail();
        $this->testAuthorization->assertBookingScope($record, (int) $request->user()->id, (bool) $record->is_test);

        return $record;
    }

    private function privateDisk(string $path): ?string
    {
        foreach (['charter_private', 'private'] as $disk) {
            try {
                if (Storage::disk($disk)->exists($path)) {
                    return $disk;
                }
            } catch (\Throwable) { /* fail closed */
            }
        }

        return null;
    }
}
