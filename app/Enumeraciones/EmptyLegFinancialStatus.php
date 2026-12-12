<?php

namespace App\Enumeraciones;

enum EmptyLegFinancialStatus: string
{
    case Unpaid = 'unpaid';
    case Processing = 'processing';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case RefundPending = 'refund_pending';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case ReviewRequired = 'review_required';
}
