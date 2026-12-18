<?php

namespace App\Servicios\Reservas;

use App\Modelos\Cotizacion;
use App\Modelos\ContratoReserva;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use RuntimeException;

class CommercialSnapshotService
{
    public function build(
        Reserva $reservation,
        ?SolicitudVuelo $flightRequest = null,
        ?Cotizacion $quote = null,
    ): array {
        $flightRequest ??= $reservation->flightRequest;
        $quote ??= $reservation->quote;

        return [
            'version' => 1,
            'captured_at' => now()->toIso8601String(),
            'reservation_id' => $reservation->id,
            'flight_request_id' => $reservation->flight_request_id,
            'quote_id' => $reservation->quote_id,
            'client_id' => $reservation->client_id,
            'provider_id' => $reservation->provider_id,
            'aircraft_id' => $reservation->aircraft_id,
            'total_amount' => (string) $reservation->total_amount,
            'currency' => strtoupper((string) ($reservation->currency ?: 'USD')),
            'quote' => $quote ? [
                'id' => $quote->id,
                'total' => (string) $quote->total,
                'currency' => strtoupper((string) ($quote->currency ?: $reservation->currency ?: 'USD')),
            ] : null,
            'itinerary' => [
                'origin' => $flightRequest?->origin,
                'destination' => $flightRequest?->destination,
                'departure_date' => $flightRequest?->departure_date,
                'return_date' => $flightRequest?->return_date,
                'passengers' => $flightRequest?->passengers,
            ],
        ];
    }

    public function persistIfMissing(Reserva $reservation): Reserva
    {
        if (is_array($reservation->commercial_snapshot) && $reservation->commercial_snapshot !== []) {
            $this->assertIntegrity($reservation);

            return $reservation;
        }

        $snapshot = $this->build(
            $reservation->loadMissing(['flightRequest', 'quote']),
            $reservation->flightRequest,
            $reservation->quote,
        );
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $reservation->forceFill([
            'commercial_snapshot' => $snapshot,
            'commercial_snapshot_hash' => hash('sha256', $encoded),
        ])->save();

        return $reservation->refresh();
    }

    public function assertIntegrity(Reserva $reservation): void
    {
        $snapshot = $reservation->commercial_snapshot;
        $storedHash = trim((string) $reservation->commercial_snapshot_hash);
        if (! is_array($snapshot) || $snapshot === [] || $storedHash === '') {
            throw new RuntimeException('La reserva no tiene un snapshot comercial íntegro.');
        }

        $actualHash = hash('sha256', json_encode(
            $snapshot,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
        if (! hash_equals($storedHash, $actualHash)) {
            throw new RuntimeException('El hash del snapshot comercial no coincide.');
        }
    }

    public function assertContractMatchesReservation(Reserva $reservation, ContratoReserva $contract): void
    {
        $this->assertIntegrity($reservation);
        $snapshot = $reservation->commercial_snapshot;
        $terms = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
        $storedHash = trim((string) ($terms['commercial_snapshot_hash'] ?? ''));
        $expectedHash = trim((string) $reservation->commercial_snapshot_hash);
        $expectedAmount = $this->moneyToMinorUnits(data_get($snapshot, 'total_amount'));
        $contractAmount = $this->moneyToMinorUnits(data_get($terms, 'total_amount'));
        $snapshotCurrency = strtoupper((string) data_get($snapshot, 'currency', ''));
        $contractCurrency = strtoupper((string) data_get($terms, 'currency', ''));

        $identityKeys = ['reservation_id', 'flight_request_id', 'client_id', 'provider_id', 'aircraft_id', 'quote_id'];
        $identityMatches = true;
        foreach ($identityKeys as $key) {
            if ((string) ($terms[$key] ?? '') !== (string) ($snapshot[$key] ?? '')) {
                $identityMatches = false;
                break;
            }
        }

        if ($storedHash === '' || ! hash_equals($expectedHash, $storedHash)
            || ! $identityMatches
            || $expectedAmount === null || $contractAmount === null || $expectedAmount !== $contractAmount
            || $snapshotCurrency === '' || $contractCurrency !== $snapshotCurrency) {
            throw new RuntimeException('Las condiciones contractuales no coinciden con el snapshot comercial íntegro de la reserva.');
        }

        foreach (['quote', 'itinerary'] as $key) {
            if (json_encode($terms[$key] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
                !== json_encode($snapshot[$key] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) {
                throw new RuntimeException('El itinerario o la cotización del contrato no coincide con el Commercial Snapshot.');
            }
        }

        $clientAmount = data_get($terms, 'client_contract_snapshot.final_price');
        if ($clientAmount !== null && $this->moneyToMinorUnits($clientAmount) !== $expectedAmount) {
            throw new RuntimeException('El importe del documento contractual no coincide con el snapshot comercial.');
        }
    }

    private function moneyToMinorUnits(mixed $amount): ?int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            return null;
        }

        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }
}
