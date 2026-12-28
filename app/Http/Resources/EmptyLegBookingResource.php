<?php

namespace App\Http\Resources;

use App\Enumeraciones\EmptyLegBookingStatus as Status;
use App\Modelos\Aeropuerto;
use App\Modelos\EmptyLegBooking;
use App\Servicios\EmptyLegs\EmptyLegTimezone;
use DateTimeInterface;

class EmptyLegBookingResource
{
    public static function make(EmptyLegBooking $booking, DateTimeInterface $now, bool $owner = false): array
    {
        $booking->loadMissing(['publication.emptyLeg.provider']);
        $leg = $booking->publication->emptyLeg;
        $status = $booking->effectiveStatus($now);

        return [
            'id' => $booking->id,
            'folio' => $booking->folio,
            'publication_id' => $booking->publication_id,
            'is_test' => (bool) $booking->is_test,
            'financial_scope' => $booking->is_test ? 'test' : 'live',
            'status' => $status->value,
            'quantity' => $booking->quantity,
            'unit_price_minor' => $booking->unit_price_minor,
            'currency' => $booking->currency,
            'total_minor' => $booking->total_minor,
            'deposit_percent' => $booking->deposit_percent,
            'deposit_minor' => $booking->deposit_minor,
            'balance_minor' => $booking->balance_minor,
            'financial' => [
                'status' => $booking->financial_status->value,
                'paid_minor' => (int) $booking->paid_minor,
                'refunded_minor' => (int) $booking->refunded_minor,
                'net_paid_minor' => max(0, (int) $booking->paid_minor - (int) $booking->refunded_minor),
                'outstanding_minor' => max(0, (int) $booking->total_minor - (int) $booking->paid_minor),
                'balance_due_at' => $booking->balance_due_at?->toISOString(),
            ],
            'held_at' => $booking->created_at->toISOString(),
            'expires_at' => $booking->expires_at->toISOString(),
            'cancelled_at' => $booking->cancelled_at?->toISOString(),
            'cancellation_reason' => $owner ? $booking->cancellation_reason : null,
            'passengers' => $owner
                ? $booking->passengers->map->only(['position', 'full_name'])->values()
                : [],
            'actions' => $owner && $status === Status::Held ? ['replace_passengers', 'cancel'] : [],
            'empty_leg' => [
                'id' => $leg->id,
                ...($owner ? [] : ['provider_id' => $leg->provider_id]),
                'aircraft' => $leg->aircraft->only(['id', 'model', 'registration', 'category', 'capacity']),
                'provider' => [
                    'name' => $leg->provider?->legal_name ?: $leg->provider?->commercial_name ?: $leg->provider?->company_name,
                ],
                'origin_airport' => self::airport($leg->originAirport, EmptyLegTimezone::effective(
                    $leg->origin_timezone, $leg->originAirport->timezone,
                )),
                'destination_airport' => self::airport($leg->destinationAirport, EmptyLegTimezone::effective(
                    $leg->destination_timezone, $leg->destinationAirport->timezone,
                )),
                'origin_timezone' => EmptyLegTimezone::effective($leg->origin_timezone, $leg->originAirport->timezone),
                'destination_timezone' => EmptyLegTimezone::effective($leg->destination_timezone, $leg->destinationAirport->timezone),
                'departure_at' => $leg->departure_at->toISOString(),
                'arrival_at' => $leg->arrival_at->toISOString(),
                'departure_local' => self::localTime($leg->departure_at, EmptyLegTimezone::effective(
                    $leg->origin_timezone, $leg->originAirport->timezone,
                )),
                'arrival_local' => self::localTime($leg->arrival_at, EmptyLegTimezone::effective(
                    $leg->destination_timezone, $leg->destinationAirport->timezone,
                )),
            ],
        ];
    }

    private static function airport(Aeropuerto $airport, ?string $effectiveTimezone = null): array
    {
        $data = $airport->only(['id', 'iata', 'icao', 'name', 'city', 'country', 'timezone']);

        return array_replace($data, [
            'catalog_timezone' => $airport->timezone,
            'timezone' => $effectiveTimezone ?? EmptyLegTimezone::effective(null, $airport->timezone),
        ]);
    }

    private static function localTime(DateTimeInterface $time, ?string $timezone): string
    {
        try {
            $zone = new \DateTimeZone($timezone ?: 'UTC');

            return \Carbon\CarbonImmutable::instance($time)->setTimezone($zone)->format('Y-m-d\\TH:i:sP');
        } catch (\Throwable) {
            return \Carbon\CarbonImmutable::instance($time)->utc()->format('Y-m-d\\TH:i:sP');
        }
    }
}
