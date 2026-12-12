<?php

namespace App\Enumeraciones;

enum EmptyLegPaymentPurpose: string
{
    case Deposit = 'deposit';
    case Balance = 'balance';
    case Full = 'full';
}
