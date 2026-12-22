<?php

namespace Tests\Unit;

use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\LocalFileEmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\StripeEmptyLegPaymentGateway;
use RuntimeException;
use Tests\TestCase;

class EmptyLegPaymentGatewayBindingTest extends TestCase
{
    public function test_application_resolves_the_configured_stripe_gateway_for_empty_leg_payments(): void
    {
        $this->assertInstanceOf(StripeEmptyLegPaymentGateway::class, app(EmptyLegPaymentGateway::class));
    }

    public function test_local_simulator_refuses_a_non_allowlisted_database_target(): void
    {
        $path = sys_get_temp_dir().'/empty-leg-gateway-negative-'.bin2hex(random_bytes(8)).'.json';
        putenv('EMPTY_LEG_LOCAL_PAYMENT_GATEWAY=file');
        config([
            'app.env' => 'testing',
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => 'db.example.invalid',
                'port' => '5432',
                'database' => 'production_like_database',
                'username' => 'remote_user',
                'url' => null,
            ],
        ]);

        try {
            $this->assertFalse(LocalFileEmptyLegPaymentGateway::enabledForCurrentTarget());
            try {
                (new LocalFileEmptyLegPaymentGateway($path))->createPaymentIntent(
                    ['amount' => 100, 'currency' => 'mxn', 'metadata' => []],
                    'negative-test',
                    'test',
                );
                $this->fail('The local simulator must reject non-local targets.');
            } catch (RuntimeException $exception) {
                $this->assertSame('local_payment_simulator_disabled', $exception->getMessage());
            }
            $this->assertFileDoesNotExist($path);
        } finally {
            putenv('EMPTY_LEG_LOCAL_PAYMENT_GATEWAY');
        }
    }
}
