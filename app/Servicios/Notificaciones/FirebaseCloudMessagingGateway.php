<?php

namespace App\Servicios\Notificaciones;

use App\Modelos\DispositivoUsuario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FirebaseCloudMessagingGateway
{
    public function send(DispositivoUsuario $device, array $notification, array $data): void
    {
        if (config('financial_environment.environment') === 'demo') {
            throw new RuntimeException('firebase_delivery_disabled_in_financial_demo');
        }
        $projectId = (string) config('services.firebase.project_id');
        $expectedProjectId = (string) config('services.firebase.expected_project_id', 'sky-group-aviation-d8324');
        $isCharter = ($data['domain'] ?? null) === 'charter';
        if ($projectId === '') {
            throw new RuntimeException('firebase_not_configured');
        }
        if ($isCharter && $projectId !== $expectedProjectId) {
            throw new RuntimeException('firebase_project_mismatch');
        }

        $credentials = $this->serviceAccountCredentials();
        if (($credentials['project_id'] ?? null) !== $projectId) {
            throw new RuntimeException('firebase_credentials_project_mismatch');
        }

        $cacheKey = 'firebase_fcm_access_token:'.hash('sha256', $projectId.'|'.$credentials['client_email']);

        $response = Http::withToken($this->accessToken($credentials, $cacheKey))
            ->asJson()
            ->connectTimeout((int) config('services.firebase.connect_timeout', 4))
            ->timeout((int) config('services.firebase.timeout', 8))
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'message' => [
                    'token' => (string) $device->push_token,
                    'notification' => [
                        'title' => (string) ($notification['title'] ?? ''),
                        'body' => (string) ($notification['message'] ?? ''),
                    ],
                    'data' => array_map(static fn ($value) => (string) $value, $data),
                    'android' => $isCharter
                        ? [
                            'priority' => 'HIGH',
                            'notification' => [
                                'tag' => substr((string) ($data['event_uuid'] ?? ''), 0, 64),
                                'channel_id' => 'redsky_general_notifications',
                                'priority' => 'PRIORITY_HIGH',
                            ],
                        ]
                        : ['collapse_key' => substr((string) ($data['event_uuid'] ?? ''), 0, 64)],
                    'apns' => $isCharter
                        ? [
                            'headers' => [
                                'apns-push-type' => 'alert',
                                'apns-priority' => '10',
                                'apns-collapse-id' => substr((string) ($data['event_uuid'] ?? ''), 0, 64),
                            ],
                            // FCM's notification block supplies aps.alert.
                            'payload' => ['aps' => ['sound' => 'default']],
                        ]
                        : ['headers' => ['apns-collapse-id' => substr((string) ($data['event_uuid'] ?? ''), 0, 64)]],
                ],
            ]);

        if ($response->successful()) {
            return;
        }

        $errorStatus = $this->safeFirebaseErrorField(data_get($response->json(), 'error.status'));
        $errorCode = $this->safeFirebaseErrorField(data_get($response->json(), 'error.details.0.errorCode'));
        if (in_array($errorStatus, ['UNREGISTERED'], true)) {
            $device->forceFill(['push_token' => null])->save();
            throw new RuntimeException('fcm_token_invalid');
        }

        // Keep only Firebase's machine-readable labels. The response message and
        // request body can contain token or credential material and are omitted.
        Log::warning('firebase.fcm_request_rejected', [
            'http_status' => $response->status(),
            'firebase_status' => $errorStatus,
            'firebase_error_code' => $errorCode,
            'platform' => (string) $device->platform,
            'event' => $isCharter ? (string) ($data['event'] ?? 'charter') : 'other',
        ]);

        throw new RuntimeException(implode('_', array_filter([
            'fcm_delivery_failed',
            (string) $response->status(),
            strtolower($errorStatus),
            strtolower($errorCode),
        ])));
    }

    private function serviceAccountCredentials(): array
    {
        $location = (string) config('services.firebase.credentials');
        $json = $location !== '' && is_file($location) ? @file_get_contents($location) : $location;
        $credentials = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($credentials)
            || ($credentials['type'] ?? null) !== 'service_account'
            || empty($credentials['client_email'])
            || empty($credentials['private_key'])
            || empty($credentials['project_id'])) {
            throw new RuntimeException('firebase_credentials_unavailable');
        }

        return $credentials;
    }

    private function accessToken(array $credentials, string $cacheKey): string
    {
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $now = time();
        $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64Url(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $unsigned = $header.'.'.$claims;
        $privateKey = openssl_pkey_get_private($credentials['private_key']);
        if (! $privateKey || ! openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('firebase_credentials_invalid');
        }

        $response = Http::asForm()
            ->connectTimeout(4)
            ->timeout(8)
            ->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$this->base64Url($signature),
            ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw new RuntimeException('firebase_oauth_failed');
        }

        $token = (string) $response->json('access_token');
        Cache::put($cacheKey, $token, now()->addSeconds(max(60, (int) $response->json('expires_in', 3600) - 60)));

        return $token;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function safeFirebaseErrorField(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = strtolower(trim($value));
        return preg_match('/^[a-z0-9_-]{1,64}$/', $value) === 1 ? $value : '';
    }
}
