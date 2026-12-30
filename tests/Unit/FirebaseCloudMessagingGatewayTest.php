<?php

namespace Tests\Unit;

use App\Modelos\DispositivoUsuario;
use App\Servicios\Notificaciones\FirebaseCloudMessagingGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class FirebaseCloudMessagingGatewayTest extends TestCase
{
    public function test_charter_uses_only_the_configured_firebase_project(): void
    {
        config()->set('services.firebase.project_id', 'other-project');
        config()->set('services.firebase.expected_project_id', 'sky-group-aviation-d8324');
        Http::preventStrayRequests();

        try {
            app(FirebaseCloudMessagingGateway::class)->send(
                new DispositivoUsuario(['push_token' => 'never-log-this-token']),
                ['title' => 'Test', 'message' => 'Test'],
                ['domain' => 'charter'],
            );
            self::fail('Expected the Charter project id to be enforced.');
        } catch (RuntimeException $error) {
            self::assertSame('firebase_project_mismatch', $error->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_credentials_for_a_different_project_are_rejected_without_network_calls(): void
    {
        config()->set('services.firebase.project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.expected_project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.credentials', json_encode([
            'type' => 'service_account',
            'project_id' => 'different-project',
            'client_email' => 'fcm-test@example.test',
            'private_key' => 'test-private-key',
        ], JSON_THROW_ON_ERROR));
        Http::preventStrayRequests();

        try {
            app(FirebaseCloudMessagingGateway::class)->send(
                new DispositivoUsuario(['push_token' => 'never-log-this-token']),
                ['title' => 'Test', 'message' => 'Test'],
                ['domain' => 'charter'],
            );
            self::fail('Expected a project mismatch to be rejected.');
        } catch (RuntimeException $error) {
            self::assertSame('firebase_credentials_project_mismatch', $error->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_charter_event_uuid_is_used_as_android_notification_tag(): void
    {
        $privateKey = $this->privateKey();
        $credentials = json_encode([
            'type' => 'service_account',
            'project_id' => 'sky-group-aviation-d8324',
            'client_email' => 'fcm-test@example.test',
            'private_key' => $privateKey,
        ], JSON_THROW_ON_ERROR);
        config()->set('services.firebase.project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.expected_project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.credentials', $credentials);
        Cache::flush();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token',
                'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/v1/projects/*/messages:send' => Http::response([
                'name' => 'projects/sky-group-aviation-d8324/messages/fake-message-id',
            ]),
        ]);

        app(FirebaseCloudMessagingGateway::class)->send(
            new DispositivoUsuario(['push_token' => 'never-log-this-token']),
            [
                'title' => 'Proveedor confirmó disponibilidad',
                'message' => 'Tu solicitud de vuelo ha sido aceptada. Consulta los siguientes pasos en la aplicación.',
            ],
            [
                'domain' => 'charter',
                'event' => 'charter.provider_accepted',
                'event_uuid' => 'charter-event-uuid',
                'flight_request_id' => '42',
            ],
        );

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/projects/sky-group-aviation-d8324/messages:send')
            && data_get($request->data(), 'message.android.notification.tag') === 'charter-event-uuid'
            && data_get($request->data(), 'message.android.priority') === 'HIGH'
            && data_get($request->data(), 'message.android.notification.channel_id') === 'redsky_general_notifications'
            && data_get($request->data(), 'message.android.notification.priority') === 'PRIORITY_HIGH'
            && data_get($request->data(), 'message.notification.title') === 'Proveedor confirmó disponibilidad'
            && data_get($request->data(), 'message.notification.body') === 'Tu solicitud de vuelo ha sido aceptada. Consulta los siguientes pasos en la aplicación.'
            && data_get($request->data(), 'message.android.collapse_key') === null
            && data_get($request->data(), 'message.apns.headers.apns-collapse-id') === 'charter-event-uuid'
            && data_get($request->data(), 'message.apns.headers.apns-push-type') === 'alert'
            && data_get($request->data(), 'message.apns.headers.apns-priority') === '10'
            && data_get($request->data(), 'message.apns.payload.aps.alert') === null
            && data_get($request->data(), 'message.apns.payload.aps.sound') === 'default'
            && data_get($request->data(), 'message.data.domain') === 'charter'
            && data_get($request->data(), 'message.data.event') === 'charter.provider_accepted'
            && data_get($request->data(), 'message.data.event_uuid') === 'charter-event-uuid'
            && data_get($request->data(), 'message.data.flight_request_id') === '42'
            && collect(data_get($request->data(), 'message.data'))->every(fn ($value): bool => is_string($value))
        );
    }

    public function test_ios_apns_device_token_is_rejected_before_any_network_request(): void
    {
        config()->set('services.firebase.project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.expected_project_id', 'sky-group-aviation-d8324');
        Http::preventStrayRequests();

        try {
            app(FirebaseCloudMessagingGateway::class)->send(
                new DispositivoUsuario(['push_token' => str_repeat('a', 64), 'platform' => 'ios']),
                ['title' => 'Test', 'message' => 'Test'],
                ['domain' => 'charter', 'event' => 'charter.provider_accepted'],
            );
            self::fail('An APNs device token must not be sent as an FCM registration token.');
        } catch (RuntimeException $error) {
            self::assertSame('fcm_token_is_apns_token', $error->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_existing_empty_legs_payload_does_not_receive_charter_notification_tag(): void
    {
        config()->set('services.firebase.project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.expected_project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.credentials', json_encode([
            'type' => 'service_account',
            'project_id' => 'sky-group-aviation-d8324',
            'client_email' => 'fcm-test@example.test',
            'private_key' => $this->privateKey(),
        ], JSON_THROW_ON_ERROR));
        Cache::flush();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token',
                'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/v1/projects/*/messages:send' => Http::response(['name' => 'test']),
        ]);

        app(FirebaseCloudMessagingGateway::class)->send(
            new DispositivoUsuario(['push_token' => 'never-log-this-token']),
            ['title' => 'Test Empty Legs', 'message' => 'Existing event'],
            ['domain' => 'empty_legs', 'event_uuid' => 'empty-legs-event-uuid'],
        );

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/messages:send')
            && data_get($request->data(), 'message.android.collapse_key') === 'empty-legs-event-uuid'
            && data_get($request->data(), 'message.android.notification.tag') === null
            && data_get($request->data(), 'message.android.priority') === null
            && data_get($request->data(), 'message.apns.headers.apns-push-type') === null
        );
    }

    public function test_fcm_rejection_logs_bad_request_fields_and_fcm_error_without_sensitive_descriptions(): void
    {
        config()->set('services.firebase.project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.expected_project_id', 'sky-group-aviation-d8324');
        config()->set('services.firebase.credentials', json_encode([
            'type' => 'service_account',
            'project_id' => 'sky-group-aviation-d8324',
            'client_email' => 'fcm-test@example.test',
            'private_key' => $this->privateKey(),
        ], JSON_THROW_ON_ERROR));
        Cache::flush();
        Log::spy();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token', 'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/v1/projects/*/messages:send' => Http::response([
                'error' => [
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'Sensitive detail containing a device token',
                    'details' => [
                        [
                            '@type' => 'type.googleapis.com/google.rpc.BadRequest',
                            'fieldViolations' => [[
                                'field' => 'message.data.flight_request_id',
                                'description' => 'Sensitive detail containing a device token',
                            ]],
                        ],
                        [
                            '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                            'errorCode' => 'INVALID_ARGUMENT',
                        ],
                    ],
                ],
            ], 400),
        ]);

        try {
            app(FirebaseCloudMessagingGateway::class)->send(
                new DispositivoUsuario(['push_token' => 'never-log-this-token', 'platform' => 'ios']),
                ['title' => 'Test', 'message' => 'Test'],
                ['domain' => 'charter', 'event' => 'charter.provider_accepted'],
            );
            self::fail('Expected FCM to reject the request.');
        } catch (RuntimeException $error) {
            self::assertSame('fcm_delivery_failed_400_invalid_argument_invalid_argument', $error->getMessage());
            self::assertStringNotContainsString('never-log-this-token', $error->getMessage());
            self::assertStringNotContainsString('Sensitive detail', $error->getMessage());
        }
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'firebase.fcm_request_rejected'
            && $context['firebase_status'] === 'INVALID_ARGUMENT'
            && $context['firebase_details'][0]['type'] === 'type.googleapis.com/google.rpc.BadRequest'
            && $context['firebase_details'][0]['field_violations'] === ['message.data.flight_request_id']
            && $context['firebase_details'][1]['type'] === 'type.googleapis.com/google.firebase.fcm.v1.FcmError'
            && $context['firebase_details'][1]['error_code'] === 'invalid_argument'
        )->once();
    }

    private function privateKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privateKey));

        return $privateKey;
    }
}
