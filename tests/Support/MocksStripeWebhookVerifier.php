<?php

namespace Tests\Support;

use App\Servicios\Pagos\StripeWebhookSignatureVerifier;
use Mockery;
use Mockery\MockInterface;

trait MocksStripeWebhookVerifier
{
    protected function mockStripeWebhookVerifier(): MockInterface
    {
        $verifier = Mockery::mock(StripeWebhookSignatureVerifier::class);
        app()->instance(StripeWebhookSignatureVerifier::class, $verifier);

        return $verifier;
    }
}
