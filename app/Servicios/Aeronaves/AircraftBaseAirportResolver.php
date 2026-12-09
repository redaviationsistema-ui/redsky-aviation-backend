<?php

namespace App\Servicios\Aeronaves;

use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AircraftBaseAirportResolver
{
    private array $preparedReferences = [];

    public function prepareLegacyReferences(Collection $aircraft): void
    {
        $references = $aircraft->whereNull('base_airport_id')
            ->map(fn (Aeronave $candidate) => $this->normalize($candidate->base_airport))
            ->filter()
            ->unique();

        if ($references->isEmpty()) {
            return;
        }

        $codes = array_fill_keys($references->all(), []);
        $labels = $codes;
        foreach (Aeropuerto::query()->where('status', 'active')->cursor() as $airport) {
            foreach (array_unique([$this->normalize($airport->icao), $this->normalize($airport->iata)]) as $code) {
                if (isset($codes[$code]) && count($codes[$code]) < 2) {
                    $codes[$code][] = $airport;
                }
            }
            foreach (array_unique([$this->normalize($airport->name), $this->normalize($airport->city)]) as $label) {
                if (isset($labels[$label]) && count($labels[$label]) < 2) {
                    $labels[$label][] = $airport;
                }
            }
        }
        foreach ($references as $reference) {
            $this->preparedReferences[$reference] = $this->selectUnique($codes[$reference] ?: $labels[$reference]);
        }
    }

    public function forAircraft(Aeronave $aircraft): array
    {
        if ($aircraft->base_airport_id !== null || ($aircraft->relationLoaded('baseAirport') && $aircraft->baseAirport)) {
            $airport = $aircraft->loadMissing('baseAirport')->baseAirport;

            return $airport?->status === 'active'
                ? [$airport, null]
                : [null, $airport ? 'BASE_AIRPORT_INACTIVE' : 'AIRPORT_NOT_FOUND'];
        }

        return $this->byReference($aircraft->base_airport);
    }

    public function normalizeInput(array $data, ?Aeronave $aircraft): array
    {
        $hasId = array_key_exists('base_airport_id', $data);
        $hasReference = array_key_exists('base_airport', $data);
        if (! $hasId && ! $hasReference) {
            return $data;
        }

        if ($hasId) {
            $airport = Aeropuerto::query()->where('status', 'active')->find($data['base_airport_id']);
            $reason = 'AIRPORT_NOT_FOUND';
        } elseif ($aircraft?->base_airport_id !== null
            && $this->normalize($data['base_airport'] ?? null) === $this->normalize($aircraft->base_airport)) {
            // Older forms send the original display label on unrelated edits.
            return $data;
        } else {
            [$airport, $reason] = $this->byReference($data['base_airport'] ?? null);
        }

        if (! $airport) {
            throw ValidationException::withMessages([
                ($hasId ? 'base_airport_id' : 'base_airport') => match ($reason) {
                    'BASE_AIRPORT_MISSING' => 'Selecciona el aeropuerto base.',
                    'BASE_AIRPORT_AMBIGUOUS' => 'Hay varios aeropuertos para esta referencia. Selecciona el aeropuerto o indica su código ICAO/IATA.',
                    default => 'Selecciona un aeropuerto base activo del catálogo.',
                },
            ]);
        }

        $data['base_airport_id'] = $airport->id;
        $data['base_airport'] = $airport->icao ?: $airport->iata ?: $airport->city;

        return $data;
    }

    private function byReference(?string $reference): array
    {
        $label = $this->normalize($reference);
        if ($label === '') {
            return [null, 'BASE_AIRPORT_MISSING'];
        }

        if (isset($this->preparedReferences[$label])) {
            return $this->preparedReferences[$label];
        }

        $active = Aeropuerto::query()->where('status', 'active');
        $codes = (clone $active)->where(function ($query) use ($label) {
            $query->whereRaw('LOWER(TRIM(icao)) = ?', [$label])
                ->orWhereRaw('LOWER(TRIM(iata)) = ?', [$label]);
        })->limit(2)->get();

        if ($codes->isNotEmpty()) {
            return $this->selectUnique($codes->all());
        }

        // Apply the same accent and whitespace normalization to both sides on PostgreSQL and SQLite.
        $match = null;
        foreach ($active->cursor() as $airport) {
            if ($this->normalize($airport->name) !== $label && $this->normalize($airport->city) !== $label) {
                continue;
            }
            if ($match) {
                return [null, 'BASE_AIRPORT_AMBIGUOUS'];
            }
            $match = $airport;
        }

        return [$match, $match ? null : 'AIRPORT_NOT_FOUND'];
    }

    private function selectUnique(array $airports): array
    {
        return match (count($airports)) {
            0 => [null, 'AIRPORT_NOT_FOUND'],
            1 => [$airports[0], null],
            default => [null, 'BASE_AIRPORT_AMBIGUOUS'],
        };
    }

    private function normalize(?string $value): string
    {
        return Str::of($value ?? '')->ascii()->lower()->squish()->value();
    }
}
