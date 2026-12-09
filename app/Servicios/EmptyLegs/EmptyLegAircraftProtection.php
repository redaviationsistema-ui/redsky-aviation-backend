<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as Status;
use App\Modelos\Aeronave;
use App\Modelos\EmptyLeg;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

class EmptyLegAircraftProtection
{
    public const CONFLICT = 'EMPTY_LEG_AIRCRAFT_CONFLICT';

    public static function isConflict(Throwable $exception): bool
    {
        return $exception instanceof QueryException
            && ($exception->errorInfo[0] ?? null) === '23P01'
            && str_contains((string) ($exception->errorInfo[2] ?? ''), self::CONFLICT);
    }

    public function ready(): bool
    {
        if (! config('empty_legs.bookings_enabled') || DB::getDriverName() !== 'pgsql') {
            return false;
        }

        $guard = DB::selectOne(<<<'SQL'
            SELECT count(*) AS guards
            FROM pg_trigger
            WHERE (tgrelid, tgname) IN (
                ('aircraft_availability_blocks'::regclass, 'empty_leg_guard_blocks'),
                ('aircraft_availability'::regclass, 'empty_leg_guard_legacy_availability')
            ) AND tgenabled IN ('O', 'A')
            AND tgargs = convert_to(?, 'UTF8') || decode('00', 'hex')
            AND current_setting('transaction_isolation') = 'read committed'
            SQL, [config('app.timezone')]);

        return (int) $guard->guards === 2;
    }

    public function lockAircraft(EmptyLeg $leg): Aeronave
    {
        return Aeronave::query()->lockForUpdate()->findOrFail($leg->aircraft_id);
    }

    /**
     * Call while holding the Empty Leg and aircraft row locks, after changing
     * the booking states. The existing chart sees one hold for the whole leg.
     */
    public function synchronize(EmptyLeg $leg, CarbonImmutable $now): void
    {
        $bookings = $leg->publication->bookings();
        $latestExpiry = (clone $bookings)->where('status', Status::Held->value)
            ->where('expires_at', '>', $now->format('Y-m-d H:i:sP'))->max('expires_at');
        $confirmed = $bookings->where('status', Status::Confirmed->value)->exists();
        $block = $leg->protection()->first();
        $zone = config('app.timezone');

        if ($latestExpiry === null && ! $confirmed) {
            if ($block && $block->status !== 'released') {
                $block->update([
                    'status' => 'released', 'hold_expires_at' => null,
                    'released_at' => $now->setTimezone($zone),
                ]);
            }

            return;
        }

        $attributes = [
            'aircraft_id' => $leg->aircraft_id,
            'block_type' => 'empty_leg',
            'source' => 'empty_leg_inventory',
            'start_datetime' => $leg->departure_at->setTimezone($zone),
            'end_datetime' => $leg->arrival_at->setTimezone($zone),
            'status' => $confirmed ? 'booked' : 'held',
            'hold_expires_at' => $confirmed ? null : CarbonImmutable::parse($latestExpiry)->setTimezone($zone),
            'released_at' => null,
        ];

        if ($block) {
            $block->update($attributes);
        } else {
            $leg->protection()->create($attributes);
        }
    }
}
