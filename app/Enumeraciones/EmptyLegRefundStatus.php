<?php

namespace App\Enumeraciones;

enum EmptyLegRefundStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
