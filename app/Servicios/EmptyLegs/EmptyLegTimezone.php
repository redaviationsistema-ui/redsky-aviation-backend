<?php

namespace App\Servicios\EmptyLegs;

use DateTimeZone;

final class EmptyLegTimezone
{
    /** @var list<string>|null */
    private static ?array $identifiers = null;

    public static function valid(?string $timezone): bool
    {
        return $timezone !== null && in_array($timezone, self::identifiers(), true);
    }

    public static function effective(?string $selected, ?string $airport): ?string
    {
        if (self::valid($selected)) {
            return $selected;
        }

        return self::valid($airport) ? $airport : null;
    }

    /** @return list<string> */
    private static function identifiers(): array
    {
        return self::$identifiers ??= array_values(array_unique([
            ...DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),
            'UTC',
        ]));
    }
}
