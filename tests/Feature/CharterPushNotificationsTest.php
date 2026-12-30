<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterNotificationDelivery;
use App\Modelos\CharterNotificationOutboxEvent;
use App\Modelos\DispositivoUsuario;
use App\Modelos\Proveedor;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Notificaciones\CharterPushNotificationDispatcher;
use App\Servicios\Notificaciones\FirebaseCloudMessagingGateway;
use App\Servicios\Reservas\ProviderAcceptanceService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CharterPushNotificationsTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function (): void {
            DB::disconnect();
            RefreshDatabaseState::$migrated = false;
        });
    }

    private function context(): array
    {
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $provider = Proveedor::factory()->create([
            'approval_status' => 'approved',
            'admin_validation_status' => 'approved',
            'access_enabled' => true,
        ]);
        $providerUser = Usuario::findOrFail($provider->user_id);
        $providerUser->update(['provider_id' => $provider->id, 'status' => 'active']);
        $aircraft = Aeronave::factory()->create(['provider_id' => $provider->id, 'capacity' => 8]);
        $flight = SolicitudVuelo::factory()->create([
            'client_id' => $client->id,
            'assigned_provider_id' => null,
            'assigned_aircraft_id' => null,
            'origin' => 'Toluca',
            'destination' => 'Morelia',
            'payment_status' => 'pending',
        ]);
        $flight->matches()->create([
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'match_score' => 100,
            'status' => 'pending',
        ]);

        return [$flight, $provider, $providerUser, $client, $aircraft];
    }

    public function test_acceptance_records_one_client_outbox_event_and_repeat_does_not_duplicate_it(): void
    {
        Log::spy();
        [$flight, , $providerUser, $client] = $this->context();
        $this->withToken(TokenApi::issue($providerUser, 'test'))
            ->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')
            ->assertOk();
        $this->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')->assertOk();

        $this->assertSame('accepted', $flight->matches()->value('status'));
        $this->assertNotNull($flight->matches()->value('accepted_at'));
        $this->assertSame('aceptada', $flight->fresh()->workflow_status);
        $this->assertDatabaseCount('charter_notification_outbox', 1);
        $event = CharterNotificationOutboxEvent::query()->sole();
        $this->assertSame($client->id, $event->recipient_user_id);
        $this->assertSame($flight->id, $event->flight_request_id);
        $this->assertSame('charter.provider_accepted', $event->event_type);
        $this->assertSame('Proveedor confirmó disponibilidad', $event->payload['title']);
        $this->assertSame('Tu solicitud de vuelo ha sido aceptada. Consulta los siguientes pasos en la aplicación.', $event->payload['body']);
        $this->assertSame((string) $flight->id, $event->payload['flight_request_id']);
        Log::shouldHaveReceived('info')->with(
            'charter.provider_accepted.transition_committed',
            Mockery::on(fn (array $context): bool => $context['flight_request_id'] === $flight->id
                && $context['provider_match_status_before'] === 'pending'
                && $context['provider_match_status_after'] === 'accepted'
                && $context['outbox_created'] === true
                && $context['outbox_event_id'] === $event->id
                && $context['event_uuid'] === $event->event_uuid
                && ! array_key_exists('push_token', $context)
            ),
        )->once();
    }

    public function test_rejected_match_cannot_create_an_acceptance_event_and_detail_endpoint_checks_owner(): void
    {
        [$flight, , $providerUser, $client] = $this->context();
        $otherClient = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $flight->matches()->update(['status' => 'rejected']);

        $this->withToken(TokenApi::issue($providerUser, 'test'))
            ->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')
            ->assertStatus(409);
        $this->assertDatabaseCount('charter_notification_outbox', 0);

        $this->withToken(TokenApi::issue($client, 'test'))
            ->getJson('/api/v1/client/flight-requests/'.$flight->id)
            ->assertOk()
            ->assertJsonPath('flight_request.id', $flight->id);
        $this->withToken(TokenApi::issue($otherClient, 'test'))
            ->getJson('/api/v1/client/flight-requests/'.$flight->id)
            ->assertForbidden();
    }

    public function test_fcm_is_sent_only_to_current_devices_owned_by_the_request_client(): void
    {
        Log::spy();
        config()->set('charter_notifications.enabled', true);
        config()->set('charter_notifications.push_enabled', true);
        [$flight, , $providerUser, $client] = $this->context();
        $otherClient = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);

        foreach ([
            [$client, 'client-ios-active', 'ios'],
            [$client, 'client-android', 'android'],
            [$client, 'client-revoked', 'ios'],
            [$otherClient, 'other', 'ios'],
            [$providerUser, 'provider', 'android'],
        ] as [$owner, $uuid, $platform]) {
            DispositivoUsuario::query()->create([
                'user_id' => $owner->id,
                'device_uuid' => $uuid,
                'push_token' => 'fake-'.$uuid,
                'platform' => $platform,
                'last_seen_at' => now(),
            ]);
        }
        DispositivoUsuario::query()->where('device_uuid', 'client-revoked')->delete(); // revoked before dispatch

        $this->withToken(TokenApi::issue($providerUser, 'test'))
            ->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')->assertOk();

        $sentTo = [];
        $gateway = Mockery::mock(FirebaseCloudMessagingGateway::class);
        $gateway->shouldReceive('send')->twice()->andReturnUsing(function (DispositivoUsuario $device, array $notification, array $data) use (&$sentTo): void {
            $sentTo[] = [$device->user_id, $device->device_uuid, $notification, $data];
        });
        $this->app->instance(FirebaseCloudMessagingGateway::class, $gateway);

        $result = app(CharterPushNotificationDispatcher::class)->processBatch();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(
            [[$client->id, 'client-ios-active'], [$client->id, 'client-android']],
            array_map(fn ($row) => [$row[0], $row[1]], $sentTo),
        );
        $this->assertSame('charter', $sentTo[0][3]['domain']);
        $this->assertSame('charter.provider_accepted', $sentTo[0][3]['event']);
        $this->assertSame((string) $flight->id, $sentTo[0][3]['flight_request_id']);
        $this->assertSame('sent', CharterNotificationOutboxEvent::query()->sole()->status);
        $this->assertDatabaseCount('charter_notification_deliveries', 2);
        Log::shouldHaveReceived('info')->with(
            'charter.push.dispatch_started',
            Mockery::on(fn (array $context): bool => $context['flight_request_id'] === $flight->id
                && $context['eligible_device_count'] === 2
            ),
        )->once();
        Log::shouldHaveReceived('info')->with(
            'charter.push.delivery_sent',
            Mockery::on(fn (array $context): bool => $context['flight_request_id'] === $flight->id
                && $context['result'] === 'accepted_by_fcm'
                && ! array_key_exists('push_token', $context)
            ),
        )->twice();
    }

    public function test_rollback_removes_the_event_and_disabled_flags_never_call_fcm(): void
    {
        [$flight, , $providerUser] = $this->context();
        $flight->update(['assigned_provider_id' => null]);
        DB::beginTransaction();
        app(ProviderAcceptanceService::class)
            ->accept($flight->id, (int) $flight->matches()->value('provider_id'), $providerUser->id, false);
        $this->assertDatabaseCount('charter_notification_outbox', 1);
        DB::rollBack();
        $this->assertDatabaseCount('charter_notification_outbox', 0);

        config()->set('charter_notifications.enabled', false);
        config()->set('charter_notifications.push_enabled', true);
        $gateway = Mockery::mock(FirebaseCloudMessagingGateway::class);
        $gateway->shouldNotReceive('send');
        $this->app->instance(FirebaseCloudMessagingGateway::class, $gateway);

        $this->withToken(TokenApi::issue($providerUser, 'test'))
            ->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')->assertOk();
        app(CharterPushNotificationDispatcher::class)->processBatch();

        $this->assertSame('aceptada', $flight->fresh()->workflow_status);
        $this->assertSame('skipped', CharterNotificationOutboxEvent::query()->sole()->status);
        $this->assertSame('charter_notifications_disabled', CharterNotificationOutboxEvent::query()->sole()->last_error_code);
    }

    public function test_transient_fcm_failure_is_bounded_and_does_not_change_acceptance(): void
    {
        Log::spy();
        config()->set('charter_notifications.enabled', true);
        config()->set('charter_notifications.push_enabled', true);
        [$flight, , $providerUser, $client] = $this->context();
        DispositivoUsuario::query()->create([
            'user_id' => $client->id,
            'device_uuid' => 'retry-device',
            'push_token' => 'fake-retry-token',
            'platform' => 'android',
        ]);
        $this->withToken(TokenApi::issue($providerUser, 'test'))
            ->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')->assertOk();

        $gateway = Mockery::mock(FirebaseCloudMessagingGateway::class);
        $gateway->shouldReceive('send')->once()->andThrow(new RuntimeException('firebase_oauth_failed'));
        $this->app->instance(FirebaseCloudMessagingGateway::class, $gateway);
        $result = app(CharterPushNotificationDispatcher::class)->processBatch();

        $this->assertSame(1, $result['pending']);
        $this->assertSame('aceptada', $flight->fresh()->workflow_status);
        $delivery = CharterNotificationDelivery::query()->sole();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame('firebase_oauth_failed', $delivery->last_error_code);
        $this->assertStringNotContainsString('fake-retry-token', json_encode($delivery->toArray()));
        Log::shouldHaveReceived('warning')->with(
            'charter.push.delivery_failed',
            Mockery::on(fn (array $context): bool => $context['flight_request_id'] === $flight->id
                && $context['error_code'] === 'firebase_oauth_failed'
                && $context['result'] === 'retry_scheduled'
                && ! array_key_exists('push_token', $context)
            ),
        )->once();
    }

    public function test_transient_delivery_retries_stop_at_the_configured_limit(): void
    {
        config()->set('charter_notifications.enabled', true);
        config()->set('charter_notifications.push_enabled', true);
        config()->set('charter_notifications.max_attempts', 2);
        config()->set('charter_notifications.backoff_seconds', [1]);
        [$flight, , $providerUser, $client] = $this->context();
        DispositivoUsuario::query()->create([
            'user_id' => $client->id,
            'device_uuid' => 'bounded-retry-device',
            'push_token' => 'fake-bounded-token',
            'platform' => 'ios',
        ]);
        $this->withToken(TokenApi::issue($providerUser, 'test'))
            ->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')->assertOk();

        $gateway = Mockery::mock(FirebaseCloudMessagingGateway::class);
        $gateway->shouldReceive('send')->twice()->andThrow(new RuntimeException('firebase_oauth_failed'));
        $this->app->instance(FirebaseCloudMessagingGateway::class, $gateway);
        $dispatcher = app(CharterPushNotificationDispatcher::class);
        $dispatcher->processBatch();
        $event = CharterNotificationOutboxEvent::query()->sole();
        $delivery = CharterNotificationDelivery::query()->sole();
        $event->forceFill(['available_at' => now()->subSecond()])->save();
        $delivery->forceFill(['available_at' => now()->subSecond()])->save();
        $dispatcher->processBatch();

        $this->assertSame('failed', $event->fresh()->status);
        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertSame(2, $delivery->fresh()->attempts);
    }

    public function test_invalid_argument_is_not_retried_and_does_not_clear_the_device_token(): void
    {
        config()->set('charter_notifications.enabled', true);
        config()->set('charter_notifications.push_enabled', true);
        [$flight, , $providerUser, $client] = $this->context();
        $device = DispositivoUsuario::query()->create([
            'user_id' => $client->id,
            'device_uuid' => 'invalid-argument-device',
            'push_token' => 'opaque-fcm-registration-token',
            'platform' => 'ios',
        ]);
        $this->withToken(TokenApi::issue($providerUser, 'test'))
            ->postJson('/api/v1/proveedor/solicitudes/'.$flight->id.'/aceptar')->assertOk();

        $gateway = Mockery::mock(FirebaseCloudMessagingGateway::class);
        $gateway->shouldReceive('send')->once()->andThrow(new RuntimeException('fcm_delivery_failed_400_invalid_argument'));
        $this->app->instance(FirebaseCloudMessagingGateway::class, $gateway);
        $result = app(CharterPushNotificationDispatcher::class)->processBatch();

        $this->assertSame(1, $result['failed']);
        $this->assertSame('failed', CharterNotificationDelivery::query()->sole()->status);
        $this->assertSame('fcm_http_400_invalid_argument', CharterNotificationDelivery::query()->sole()->last_error_code);
        $this->assertSame('opaque-fcm-registration-token', $device->fresh()->push_token);
    }
}
