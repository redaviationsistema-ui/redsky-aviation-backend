<?php

namespace Tests\Feature;

use App\Modelos\DispositivoUsuario;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class UserDeviceApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_register_update_and_revoke_device(): void
    {
        config()->set('app.debug', true);
        Log::spy();
        $user = Usuario::factory()->create(['status' => 'active']);
        $token = TokenApi::issue($user, 'device-test');

        $this->withToken($token)->postJson('/api/v1/auth/devices', [
            'device_uuid' => 'device-a',
            'push_token' => 'token-a',
            'platform' => 'android',
            'app_version' => '1.0.0',
        ])->assertCreated()->assertJsonPath('device.device_uuid', 'device-a');
        Log::shouldHaveReceived('debug')->with(
            'push.device_registered_debug',
            Mockery::on(fn (array $context): bool => $context['device_uuid'] === 'device-a'
                && $context['platform'] === 'android'
                && $context['has_push_token'] === true
                && ! array_key_exists('push_token', $context)
                && ! array_key_exists('user_id', $context)
            ),
        )->once();

        $this->withToken($token)->putJson('/api/v1/auth/devices/device-a', [
            'push_token' => 'token-b',
            'platform' => 'android',
        ])->assertOk();

        $this->assertDatabaseHas('user_devices', [
            'user_id' => $user->id,
            'device_uuid' => 'device-a',
            'push_token' => 'token-b',
        ]);

        $this->withToken($token)->deleteJson('/api/v1/auth/devices/device-a')->assertOk();
        $this->assertDatabaseMissing('user_devices', ['device_uuid' => 'device-a']);
    }

    public function test_device_registration_does_not_emit_debug_diagnostics_when_app_debug_is_disabled(): void
    {
        config()->set('app.debug', false);
        Log::spy();
        $user = Usuario::factory()->create(['status' => 'active']);

        $this->withToken(TokenApi::issue($user))->postJson('/api/v1/auth/devices', [
            'device_uuid' => 'device-debug-disabled',
            'push_token' => 'never-log-this-token',
            'platform' => 'ios',
        ])->assertCreated();

        Log::shouldNotHaveReceived('debug');
    }

    public function test_registering_same_physical_device_moves_it_to_current_account(): void
    {
        $first = Usuario::factory()->create(['status' => 'active']);
        $second = Usuario::factory()->create(['status' => 'active']);

        $this->withToken(TokenApi::issue($first))->postJson('/api/v1/auth/devices', [
            'device_uuid' => 'shared-device',
            'push_token' => 'first-token',
            'platform' => 'ios',
        ])->assertCreated();

        $this->withToken(TokenApi::issue($second))->postJson('/api/v1/auth/devices', [
            'device_uuid' => 'shared-device',
            'push_token' => 'second-token',
            'platform' => 'ios',
        ])->assertOk();

        $this->assertDatabaseCount('user_devices', 1);
        $this->assertDatabaseHas('user_devices', [
            'user_id' => $second->id,
            'device_uuid' => 'shared-device',
            'push_token' => 'second-token',
        ]);
    }

    public function test_user_cannot_update_another_users_device(): void
    {
        $owner = Usuario::factory()->create(['status' => 'active']);
        $attacker = Usuario::factory()->create(['status' => 'active']);
        $this->withToken(TokenApi::issue($owner))->postJson('/api/v1/auth/devices', [
            'device_uuid' => 'owned-device',
            'push_token' => 'owner-token',
            'platform' => 'android',
        ])->assertCreated();

        $this->withToken(TokenApi::issue($attacker))->putJson('/api/v1/auth/devices/owned-device', [
            'push_token' => 'stolen-token',
        ])->assertNotFound();

        $this->assertDatabaseHas('user_devices', ['push_token' => 'owner-token']);
    }

    public function test_logout_revokes_only_the_current_users_selected_device(): void
    {
        $user = Usuario::factory()->create(['status' => 'active']);
        $otherUser = Usuario::factory()->create(['status' => 'active']);
        $token = TokenApi::issue($user, 'logout-device-test');

        foreach ([
            [$user, 'this-device', 'this-token'],
            [$user, 'other-device', 'other-token'],
            [$otherUser, 'other-account-device', 'other-account-token'],
        ] as [$owner, $uuid, $pushToken]) {
            DispositivoUsuario::query()->create([
                'user_id' => $owner->id,
                'device_uuid' => $uuid,
                'push_token' => $pushToken,
                'platform' => 'android',
            ]);
        }

        $this->withToken($token)->postJson('/api/v1/auth/logout', [
            'device_uuid' => 'this-device',
        ])->assertOk();

        $this->assertDatabaseMissing('user_devices', ['device_uuid' => 'this-device']);
        $this->assertDatabaseHas('user_devices', ['device_uuid' => 'other-device']);
        $this->assertDatabaseHas('user_devices', ['device_uuid' => 'other-account-device']);
        $this->assertDatabaseMissing('api_tokens', ['token' => hash('sha256', $token)]);
    }
}
