<?php

namespace App\Servicios\EmptyLegs;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class EmptyLegUtcTimestamp
{
    /**
     * Empty Legs timestamps are created from UTC Carbon values. Interpret the
     * stored timestamp's session-local wall clock as UTC when comparing it,
     * which also handles existing rows written while PostgreSQL used a non-UTC
     * session timezone.
     */
    public static function expression(string $column): string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $column;
        }

        return "({$column} AT TIME ZONE current_setting('TimeZone') AT TIME ZONE 'UTC')";
    }

    public static function isAfter(string $table, int $id, string $column, CarbonInterface $instant): bool
    {
        return DB::table($table)->where('id', $id)
            ->whereRaw(self::expression($column).' > ?', [$instant->utc()->format('Y-m-d H:i:sP')])
            ->exists();
    }
}
