<?php

namespace App\Servicios\Notificaciones;

use App\Modelos\DispositivoUsuario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirebaseCloudMessagingGateway
{
    public function send(DispositivoUsuario $device, array $notification, array $data): void
    {
        if (config('financial_environment.environment') === 'demo') {
            throw new RuntimeException('firebase_delivery_disabled_in_financial_demo');
        }
        $projectId = (string) config('services.firebase.project_id');
        if ($projectId === '') {
            throw new RuntimeException('firebase_not_configured');
        }

        $response = Http::withToken($this->accessToken())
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
                    'android' => ['collapse_key' => substr((string) ($data['event_uuid'] ?? ''), 0, 64)],
                    'apns' => ['headers' => ['apns-collapse-id' => substr((string) ($data['event_uuid'] ?? ''), 0, 64)]],
                ],
            ]);

        if ($response->successful()) {
            return;
        }

        if (in_array((string) data_get($response->json(), 'error.status'), ['UNREGISTERED'], true)) {
            $device->forceFill(['push_token' => null])->save();
            throw new RuntimeException('fcm_token_invalid');
        }

        throw new RuntimeException('fcm_delivery_failed_'.$response->status());
    }

    private function accessToken(): string
    {
        $cached = Cache::get('empty_legs_fcm_access_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $location = (string) config('services.firebase.credentials');
        $json = $location !== '' && is_file($location) ? file_get_contents($location) : $location;
        $credentials = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($credentials) || empty($credentials['client_email']) || empty($credentials['private_key'])) {
            throw new RuntimeException('firebase_credentials_unavailable');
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
        Cache::put('empty_legs_fcm_access_token', $token, now()->addSeconds(max(60, (int) $response->json('expires_in', 3600) - 60)));

        return $token;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
