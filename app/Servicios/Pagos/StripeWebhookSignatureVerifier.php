<?php

namespace App\Servicios\Pagos;

use Stripe\Webhook;

/** Injectable boundary for Stripe's signature and payload verification. */
class StripeWebhookSignatureVerifier
{
    public function constructEvent(string $payload, string $signature, string $secret): object
    {
        return Webhook::constructEvent($payload, $signature, $secret);
    }
}
