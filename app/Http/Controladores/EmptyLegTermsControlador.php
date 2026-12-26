<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegBooking;
use App\Servicios\EmptyLegs\EmptyLegTermsService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class EmptyLegTermsControlador extends ControladorBase
{
    public function show(Request $request, int $booking, EmptyLegTermsService $terms)
    {
        $record = EmptyLegBooking::query()->whereKey($booking)
            ->where('client_id', $request->user()->id)->firstOrFail();
        $version = $terms->active();
        $accepted = $version ? $terms->acceptanceFor($record) : null;

        return $this->ok([
            'booking_id' => (int) $record->id,
            'available' => $version !== null,
            'accepted' => $accepted !== null,
            'terms' => $version ? [
                'version' => $version->version,
                'content' => $version->content,
                'content_sha256' => $version->content_sha256,
                'approved_at' => $version->approved_at?->toIso8601String(),
            ] : null,
            'amounts' => [
                'currency' => strtoupper((string) $record->currency),
                'total_minor' => (int) $record->total_minor,
                'deposit_percent' => (int) $record->deposit_percent,
                'deposit_minor' => (int) $record->deposit_minor,
                'balance_minor' => max(0, (int) $record->total_minor - (int) $record->deposit_minor),
            ],
        ]);
    }

    public function accept(Request $request, int $booking, EmptyLegTermsService $terms)
    {
        $data = $request->validate([
            'accepted' => ['required', 'accepted'],
            'version' => ['required', 'string', 'max:80'],
            'content_sha256' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if (strlen($key) < 8 || strlen($key) > 255) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'Se requiere una clave de idempotencia válida.']);
        }

        $acceptance = $terms->accept((int) $request->user()->id, $booking, $data['version'], $data['content_sha256'], $key);

        return $this->ok([
            'booking_id' => (int) $acceptance->booking_id,
            'accepted' => true,
            'version' => $data['version'],
            'content_sha256' => $acceptance->terms_sha256,
            'accepted_at' => $acceptance->accepted_at?->toIso8601String(),
        ], 201);
    }
}
