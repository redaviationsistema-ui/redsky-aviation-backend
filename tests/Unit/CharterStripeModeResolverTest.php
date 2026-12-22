<?php

namespace Tests\Unit;

use App\Modelos\CharterPaymentOperation;
use App\Servicios\Pagos\CharterStripeModeResolver;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CharterStripeModeResolverTest extends TestCase
{
    public function test_test_credentials_must_be_explicit_test_keys(): void
    {
        config(['services.stripe.test_secret' => 'sk_test_synthetickey123',
            'services.stripe.test_publishable' => 'pk_test_synthetickey123']);
        $resolver = app(CharterStripeModeResolver::class);
        self::assertSame('sk_test_synthetickey123', $resolver->secretKey('test'));
        self::assertSame('pk_test_synthetickey123', $resolver->publishableKey('test'));
        config(['services.stripe.test_secret' => 'sk_live_wrong_scope_123']);
        try {
            $resolver->secretKey('test');
            self::fail('A LIVE secret must not be accepted for TEST.');
        } catch (HttpException $exception) {
            self::assertSame('CHARTER_STRIPE_SECRET_KEY_MODE_MISMATCH', $exception->getMessage());
        }
    }

    public function test_legacy_operation_without_persisted_scope_is_rejected(): void
    {
        $operation = new CharterPaymentOperation(['state' => 'pending', 'stripe_mode' => null, 'livemode' => null]);
        $this->expectException(HttpException::class);
        app(CharterStripeModeResolver::class)->forStoredOperation($operation);
    }
}
