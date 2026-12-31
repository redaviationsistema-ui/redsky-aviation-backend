<?php

namespace App\Servicios\Pagos;

use Stripe\StripeClient;
use Stripe\Stripe;
use Stripe\Checkout\Session;
use Stripe\PaymentIntent;
use Stripe\Refund;

/** Shared Stripe transport and credential selection for server-scoped payments. */
final class StripePaymentGateway
{
    public function __construct(private readonly FinancialEnvironmentIdentityResolver $identityResolver) {}

    public function secretKey(string $mode): string
    {
        $this->assertModeAllowed($mode);
        $key = trim((string) config($mode === 'test' ? 'services.stripe.test_secret' : 'services.stripe.secret'));
        $prefixes = $mode === 'test' ? ['sk'] : ['sk', 'rk'];
        $pattern = implode('|', array_map(static fn (string $prefix): string => preg_quote($prefix, '/'), $prefixes));
        abort_unless(preg_match('/^(?:'.$pattern.')_'.preg_quote($mode, '/').'_[A-Za-z0-9_]+$/', $key) === 1,
            503, 'STRIPE_SECRET_KEY_MODE_MISMATCH');

        return $key;
    }

    public function publishableKey(string $mode): string
    {
        $this->assertModeAllowed($mode);
        $key = trim((string) config($mode === 'test' ? 'services.stripe.test_publishable' : 'services.stripe.publishable'));
        abort_unless(preg_match('/^pk_'.preg_quote($mode, '/').'_[A-Za-z0-9]+$/', $key) === 1,
            503, 'STRIPE_PUBLISHABLE_KEY_MODE_MISMATCH');

        return $key;
    }

    public function webhookSecret(string $mode): string
    {
        $this->assertModeAllowed($mode);
        $this->secretKey($mode);
        $secret = trim((string) config($mode === 'test'
            ? 'services.stripe.test_webhook_secret'
            : 'services.stripe.webhook_secret'));
        $configuredMode = strtolower(trim((string) config($mode === 'test'
            ? 'services.stripe.test_webhook_secret_mode'
            : 'services.stripe.webhook_secret_mode')));
        abort_unless($secret !== '' && $configuredMode === $mode, 503, 'STRIPE_WEBHOOK_SECRET_MODE_MISMATCH');

        return $secret;
    }

    public function assertReady(string $mode): void
    {
        $this->secretKey($mode);
        $this->publishableKey($mode);
        $this->webhookSecret($mode);
    }

    /** @return list<array{secret:string,mode:string}> */
    public function configuredWebhookSecrets(): array
    {
        $configured = [];
        foreach (['live', 'test'] as $mode) {
            try {
                $configured[] = ['secret' => $this->webhookSecret($mode), 'mode' => $mode];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                // A webhook mode is optional for the other independent Stripe mode.
            }
        }

        return $configured;
    }

    public function client(string $mode): StripeClient
    {
        return new StripeClient($this->secretKey($mode));
    }

    public function createCheckoutSession(array $parameters, string $idempotencyKey, string $mode): object
    {
        Stripe::setApiKey($this->secretKey($mode));
        return Session::create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrieveCheckoutSession(string $id, string $mode, array $parameters = []): object
    {
        Stripe::setApiKey($this->secretKey($mode));
        return Session::retrieve(['id' => $id, ...$parameters]);
    }

    public function createPaymentIntent(array $parameters, string $idempotencyKey, string $mode): object
    {
        Stripe::setApiKey($this->secretKey($mode));
        return PaymentIntent::create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrievePaymentIntent(string $id, string $mode): object
    {
        Stripe::setApiKey($this->secretKey($mode));
        return PaymentIntent::retrieve($id);
    }

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object
    {
        Stripe::setApiKey($this->secretKey($mode));
        return \Stripe\Refund::create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrieveRefund(string $id, string $mode): object
    {
        Stripe::setApiKey($this->secretKey($mode));
        return Refund::retrieve($id);
    }

    public function assertModeAllowed(string $mode): void
    {
        abort_unless(in_array($mode, ['test', 'live'], true), 503, 'STRIPE_PAYMENT_MODE_INVALID');
        abort_unless(config('financial_environment.environment') !== 'demo' || $mode === 'test',
            503, 'FINANCIAL_DEMO_LIVE_PAYMENT_FORBIDDEN');
        if (config('financial_environment.environment') === 'demo'
            && ! ($mode === 'test' && config('charter_payments.mode') === 'test')) {
            $this->identityResolver->assertDemoIdentity();
        }
    }
}
