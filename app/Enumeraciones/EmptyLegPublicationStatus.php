<?php

namespace App\Enumeraciones;

enum EmptyLegPublicationStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Paused = 'paused';
    case Cancelled = 'cancelled';

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Draft => in_array($target, [self::Published, self::Cancelled], true),
            self::Published => in_array($target, [self::Paused, self::Cancelled], true),
            self::Paused => in_array($target, [self::Published, self::Cancelled], true),
            self::Cancelled => false,
        };
    }

    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Paused], true);
    }
}
