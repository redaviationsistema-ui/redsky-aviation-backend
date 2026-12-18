<?php

namespace App\Servicios\Pagos;

use Illuminate\Http\JsonResponse;

final class CharterPaymentWriteSwitch
{
    public static function enabled(): bool
    {
        return (bool) config('charter_payments.payment_writes_enabled', false);
    }

    public static function blockedResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'PAYMENT_WRITES_DISABLED',
            'message' => 'Los nuevos pagos Charter están deshabilitados por configuración del servidor.',
        ], 423);
    }
}
