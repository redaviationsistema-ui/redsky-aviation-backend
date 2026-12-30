<?php

namespace Tests\Feature;

use App\Modelos\DispositivoUsuario;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Notificaciones\FirebaseCloudMessagingGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class DebugPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function authorizedDevice(): array
    {
        config([
            'app.debug' => true,
            'services.firebase.debug_push_enabled' => true,
        ]);
        $user = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        config(['services.firebase.debug_push_user_ids' => [(int) $user->id]]);
        $device = DispositivoUsuario::query()->create([
            'user_id' => $user->id,
            'device_uuid' => 'debug-push-installation',
            'push_token' => 'opaque-debug-fcm-registration-token',
            'platform' => 'ios',
        ]);

        return [$user, $device];
    }

    public function test_payload_validation_is_local_and_does_not_contact_fcm(): void
    {
        [$user] = $this->authorizedDevice();
        Http::preventStrayRequests();

        $this->withToken(TokenApi::issue($user, 'test'))
            ->postJson('/api/v1/cliente/debug/push/validate', ['device_uuid' => 'debug-push-installation'])
            ->assertOk()
            ->assertJsonPath('diagnostic_mode', 'payload_validation')
            ->assertJsonPath('result.valid', true)
            ->assertJsonPath('result.platform', 'ios')
            ->assertJsonPath('result.data_fields.0', 'domain');

        Http::assertNothingSent();
    }

    public function test_remote_diagnostic_is_limited_to_the_authenticated_allowlisted_device(): void
    {
        [$user, $device] = $this->authorizedDevice();
        $gateway = Mockery::mock(FirebaseCloudMessagingGateway::class);
        $gateway->shouldReceive('send')->once()->withArgs(
            fn (DispositivoUsuario $target, array $notification, array $data): bool => $target->is($device)
                && $notification['title'] === 'Red Sky: prueba de notificaciones'
                && $data['event'] === 'push.debug_test'
                && $data['diagnostic_mode'] === 'remote_test',
        );
        $this->app->instance(FirebaseCloudMessagingGateway::class, $gateway);

        $this->withToken(TokenApi::issue($user, 'test'))
            ->postJson('/api/v1/cliente/debug/push/remote-test', ['device_uuid' => $device->device_uuid])
            ->assertOk()
            ->assertJsonPath('diagnostic_mode', 'remote_test')
            ->assertJsonPath('result', 'accepted_by_fcm');
    }

    public function test_remote_diagnostic_is_unavailable_when_the_server_gate_is_closed(): void
    {
        [$user, $device] = $this->authorizedDevice();
        config(['services.firebase.debug_push_enabled' => false]);
        $gateway = Mockery::mock(FirebaseCloudMessagingGateway::class);
        $gateway->shouldNotReceive('send');
        $this->app->instance(FirebaseCloudMessagingGateway::class, $gateway);

        $this->withToken(TokenApi::issue($user, 'test'))
            ->postJson('/api/v1/cliente/debug/push/remote-test', ['device_uuid' => $device->device_uuid])
            ->assertNotFound();
    }
}
