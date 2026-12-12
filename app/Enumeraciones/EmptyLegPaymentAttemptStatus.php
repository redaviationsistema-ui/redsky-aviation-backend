<?php

namespace App\Enumeraciones;

enum EmptyLegPaymentAttemptStatus: string
{
    case Creating = 'creating';
    case Pending = 'pending';
    case RequiresAction = 'requires_action';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return in_array($this, [self::Creating, self::Pending, self::RequiresAction, self::Processing], true);
    }
}
