<?php

namespace Tests\Unit;

use App\Servicios\Pagos\StripePaymentGateway;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StripePaymentGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['financial_environment.environment' => 'live']);
    }

    public function test_test_and_live_credentials_resolve_independently_from_one_gateway(): void
    {
        config([
            'services.stripe.secret' => 'sk_live_livekey123',
            'services.stripe.publishable' => 'pk_live_livekey123',
            'services.stripe.webhook_secret' => 'whsec_live_secret',
            'services.stripe.webhook_secret_mode' => 'live',
            'services.stripe.test_secret' => 'sk_test_testkey123',
            'services.stripe.test_publishable' => 'pk_test_testkey123',
            'services.stripe.test_webhook_secret' => 'whsec_test_secret',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);

        $gateway = app(StripePaymentGateway::class);
        $gateway->assertReady('test');
        $gateway->assertReady('live');

        self::assertSame('sk_test_testkey123', $gateway->secretKey('test'));
        self::assertSame('pk_test_testkey123', $gateway->publishableKey('test'));
        self::assertSame('sk_live_livekey123', $gateway->secretKey('live'));
        self::assertSame('pk_live_livekey123', $gateway->publishableKey('live'));
        self::assertSame([
            ['secret' => 'whsec_live_secret', 'mode' => 'live'],
            ['secret' => 'whsec_test_secret', 'mode' => 'test'],
        ], $gateway->configuredWebhookSecrets());
    }

    public function test_mode_mismatch_fails_closed_without_falling_back_to_other_credentials(): void
    {
        config([
            'services.stripe.secret' => 'sk_test_wrongmode123',
            'services.stripe.test_secret' => 'sk_test_testkey123',
        ]);

        try {
            app(StripePaymentGateway::class)->secretKey('live');
            self::fail('A TEST key must not satisfy a LIVE operation.');
        } catch (HttpException $exception) {
            self::assertSame('STRIPE_SECRET_KEY_MODE_MISMATCH', $exception->getMessage());
        }
    }

    public function test_demo_environment_rejects_live_mode_before_creating_a_stripe_client(): void
    {
        config(['financial_environment.environment' => 'demo']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('FINANCIAL_DEMO_LIVE_PAYMENT_FORBIDDEN');
        app(StripePaymentGateway::class)->client('live');
    }
}
