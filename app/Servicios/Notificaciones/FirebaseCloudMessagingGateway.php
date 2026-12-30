<?php

namespace App\Servicios\Notificaciones;

use App\Modelos\DispositivoUsuario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FirebaseCloudMessagingGateway
{
    /** Validate the HTTP v1 message locally without requesting an OAuth token or sending it. */
    public function validateMessage(DispositivoUsuario $device, array $notification, array $data): array
    {
        $isCharter = ($data['domain'] ?? null) === 'charter';
        $message = $this->buildMessage($device, $notification, $data, $isCharter);
        $encoded = json_encode(['message' => $message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return [
            'valid' => true,
            'platform' => (string) $device->platform,
            'data_fields' => array_keys($message['data']),
            'payload_bytes' => strlen($encoded),
        ];
    }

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

        $message = $this->buildMessage($device, $notification, $data, $isCharter);

        $credentials = $this->serviceAccountCredentials();
        if (($credentials['project_id'] ?? null) !== $projectId) {
            throw new RuntimeException('firebase_credentials_project_mismatch');
        }

        $cacheKey = 'firebase_fcm_access_token:'.hash('sha256', $projectId.'|'.$credentials['client_email']);

        $response = Http::withToken($this->accessToken($credentials, $cacheKey))
            ->asJson()
            ->connectTimeout((int) config('services.firebase.connect_timeout', 4))
            ->timeout((int) config('services.firebase.timeout', 8))
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", ['message' => $message]);

        if ($response->successful()) {
            return;
        }

        $diagnostics = $this->firebaseErrorDiagnostics($response->json());
        if (in_array('UNREGISTERED', $diagnostics['fcm_error_codes'], true)) {
            $device->forceFill(['push_token' => null])->save();
            throw new RuntimeException('fcm_token_invalid');
        }

        // Keep only Firebase's machine-readable labels. The response message and
        // request body can contain token or credential material and are omitted.
        Log::warning('firebase.fcm_request_rejected', [
            'http_status' => $response->status(),
            'firebase_status' => $diagnostics['status'],
            'firebase_details' => $diagnostics['details'],
            'platform' => (string) $device->platform,
            'event' => $isCharter ? (string) ($data['event'] ?? 'charter') : 'other',
        ]);

        throw new RuntimeException(implode('_', array_filter([
            'fcm_delivery_failed',
            (string) $response->status(),
            strtolower($diagnostics['status']),
            strtolower($diagnostics['fcm_error_codes'][0] ?? ''),
        ])));
    }

    /** Construct and validate the exact HTTP v1 message before any network request. */
    private function buildMessage(DispositivoUsuario $device, array $notification, array $data, bool $isCharter): array
    {
        // Preserve the existing non-Charter payload byte-for-byte. The new
        // shape checks are limited to Charter and the isolated Debug diagnostic.
        if (! $isCharter && ($data['domain'] ?? null) !== 'diagnostic') {
            $eventUuid = substr((string) ($data['event_uuid'] ?? ''), 0, 64);

            return [
                'token' => (string) $device->push_token,
                'notification' => [
                    'title' => (string) ($notification['title'] ?? ''),
                    'body' => (string) ($notification['message'] ?? ''),
                ],
                'data' => array_map(static fn ($value) => (string) $value, $data),
                'android' => ['collapse_key' => $eventUuid],
                'apns' => ['headers' => ['apns-collapse-id' => $eventUuid]],
            ];
        }

        $token = trim((string) $device->push_token);
        if ($token === '') {
            throw new RuntimeException('fcm_token_missing');
        }
        // APNs device tokens are hex strings. HTTP v1's message.token requires
        // the FCM registration token returned by FirebaseMessaging.getToken().
        if (strtolower((string) $device->platform) === 'ios' && preg_match('/^[a-f0-9]{64}$/i', $token) === 1) {
            throw new RuntimeException('fcm_token_is_apns_token');
        }

        $stringData = [];
        foreach ($data as $key => $value) {
            $key = (string) $key;
            $normalizedKey = strtolower($key);
            if ($key === '' || $normalizedKey === 'from' || $normalizedKey === 'message_type'
                || str_starts_with($normalizedKey, 'google') || str_starts_with($normalizedKey, 'gcm')) {
                throw new RuntimeException('fcm_data_key_invalid');
            }
            if (! is_scalar($value)) {
                throw new RuntimeException('fcm_data_value_invalid');
            }
            $stringData[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        $eventUuid = substr((string) ($stringData['event_uuid'] ?? ''), 0, 64);
        $message = [
            'token' => $token,
            'notification' => [
                'title' => (string) ($notification['title'] ?? ''),
                'body' => (string) ($notification['message'] ?? ''),
            ],
            'data' => $stringData,
            'android' => $isCharter
                ? ['notification' => ['tag' => $eventUuid]]
                : ['collapse_key' => $eventUuid],
            'apns' => $isCharter
                ? [
                    'headers' => ['apns-collapse-id' => $eventUuid],
                    // FCM's notification block supplies aps.alert. Keep APNs types native.
                    'payload' => ['aps' => ['sound' => 'default']],
                ]
                : ['headers' => ['apns-collapse-id' => $eventUuid]],
        ];

        if (strlen(json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 4096) {
            throw new RuntimeException('fcm_message_too_large');
        }

        return $message;
    }

    /** Extract machine-readable error data only; descriptions are deliberately discarded. */
    private function firebaseErrorDiagnostics(mixed $body): array
    {
        $status = $this->safeFirebaseErrorField(data_get($body, 'error.status'));
        $details = [];
        $fcmErrorCodes = [];
        foreach ((array) data_get($body, 'error.details', []) as $detail) {
            $type = $this->safeFirebaseType(data_get($detail, '@type'));
            $errorCode = $this->safeFirebaseErrorField(data_get($detail, 'errorCode'));
            $violations = [];
            foreach ((array) data_get($detail, 'fieldViolations', []) as $violation) {
                $field = data_get($violation, 'field');
                if (is_string($field)) {
                    $field = substr($field, 0, 160);
                    if (preg_match('/^[A-Za-z0-9_.\[\]-]+$/', $field) === 1) {
                        $violations[] = $field;
                    }
                }
            }
            if (str_contains(strtolower((string) data_get($detail, '@type')), 'fcmerror') && $errorCode !== '') {
                $fcmErrorCodes[] = strtoupper($errorCode);
            }
            if ($type !== '' || $errorCode !== '' || $violations !== []) {
                $details[] = array_filter([
                    'type' => $type,
                    'error_code' => $errorCode,
                    'field_violations' => array_values(array_unique($violations)),
                ], static fn ($value): bool => $value !== [] && $value !== '');
            }
        }

        $topLevelCode = $this->safeFirebaseErrorField(data_get($body, 'error.errorCode'));
        if ($topLevelCode !== '') {
            $fcmErrorCodes[] = strtoupper($topLevelCode);
        }

        return [
            'status' => strtoupper($status),
            'details' => $details,
            'fcm_error_codes' => array_values(array_unique($fcmErrorCodes)),
        ];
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

    private function safeFirebaseType(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $value = trim($value);

        return preg_match('/^type\.googleapis\.com\/[A-Za-z0-9_.]{1,120}$/i', $value) === 1 ? $value : '';
    }
}
