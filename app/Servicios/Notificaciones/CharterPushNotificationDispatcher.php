<?php

namespace App\Servicios\Notificaciones;

use App\Modelos\CharterNotificationDelivery;
use App\Modelos\CharterNotificationOutboxEvent;
use App\Modelos\DispositivoUsuario;
use App\Modelos\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CharterPushNotificationDispatcher
{
    private const EVENT_TYPE = 'charter.provider_accepted';

    public function __construct(private readonly FirebaseCloudMessagingGateway $firebase) {}

    public function processBatch(int $limit = 100): array
    {
        $staleBefore = now()->subMinutes((int) config('charter_notifications.processing_timeout_minutes', 10));
        $ids = CharterNotificationOutboxEvent::query()
            ->where(function ($query) use ($staleBefore): void {
                $query->where(function ($pending): void {
                    $pending->where('status', 'pending')->where(function ($due): void {
                        $due->whereNull('available_at')->orWhere('available_at', '<=', now());
                    });
                })->orWhere(function ($processing) use ($staleBefore): void {
                    $processing->where('status', 'processing')->where('updated_at', '<=', $staleBefore);
                });
            })
            ->where('event_type', self::EVENT_TYPE)
            ->orderBy('id')
            ->limit(max(1, min($limit, 500)))
            ->pluck('id');

        $counts = ['processed' => 0, 'sent' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($ids as $id) {
            $outcome = $this->processOne((int) $id);
            if (isset($counts[$outcome])) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    private function processOne(int $id): string
    {
        $event = DB::transaction(function () use ($id): ?CharterNotificationOutboxEvent {
            $event = CharterNotificationOutboxEvent::query()->lockForUpdate()->find($id);
            if (! $event || $event->event_type !== self::EVENT_TYPE || in_array($event->status, ['sent', 'failed', 'skipped'], true)) {
                return null;
            }

            $staleBefore = now()->subMinutes((int) config('charter_notifications.processing_timeout_minutes', 10));
            if ($event->status === 'processing' && $event->updated_at?->gt($staleBefore)) {
                return null;
            }
            if ($event->status === 'pending' && $event->available_at?->gt(now())) {
                return null;
            }
            $maxAttempts = max(1, (int) config('charter_notifications.max_attempts', 6));
            if ((int) $event->attempts >= $maxAttempts) {
                $event->forceFill([
                    'status' => 'failed',
                    'available_at' => null,
                    'processed_at' => now(),
                    'last_error_code' => 'max_attempts_reached',
                ])->save();
                Log::warning('charter.push.event_failed', [
                    'flight_request_id' => (int) $event->flight_request_id,
                    'outbox_event_id' => (int) $event->id,
                    'event_uuid' => (string) $event->event_uuid,
                    'error_code' => 'max_attempts_reached',
                    'attempts' => (int) $event->attempts,
                ]);

                return null;
            }

            $event->forceFill([
                'status' => 'processing',
                'attempts' => (int) $event->attempts + 1,
                'last_error_code' => null,
            ])->save();

            return $event->fresh();
        }, 3);

        if (! $event) {
            return 'skipped';
        }

        if (! config('charter_notifications.enabled', false) || ! config('charter_notifications.push_enabled', false)) {
            $reason = ! config('charter_notifications.enabled', false)
                ? 'charter_notifications_disabled'
                : 'charter_push_disabled';
            $this->finishEvent($event, 'skipped', $reason);
            Log::notice('charter.push.event_skipped', [
                'flight_request_id' => (int) $event->flight_request_id,
                'outbox_event_id' => (int) $event->id,
                'event_uuid' => (string) $event->event_uuid,
                'reason' => $reason,
            ]);

            return 'skipped';
        }
        if (! $event->recipient_user_id || $event->recipient_user_id < 1) {
            $this->finishEvent($event, 'failed', 'recipient_unavailable');
            Log::warning('charter.push.event_failed', [
                'flight_request_id' => (int) $event->flight_request_id,
                'outbox_event_id' => (int) $event->id,
                'event_uuid' => (string) $event->event_uuid,
                'error_code' => 'recipient_unavailable',
            ]);

            return 'failed';
        }
        $recipient = Usuario::query()->select(['id', 'role'])->find($event->recipient_user_id);
        if (! $recipient || ! in_array(strtolower((string) $recipient->role), ['client', 'cliente'], true)) {
            $this->finishEvent($event, 'failed', 'recipient_not_client');
            Log::warning('charter.push.event_failed', [
                'flight_request_id' => (int) $event->flight_request_id,
                'outbox_event_id' => (int) $event->id,
                'event_uuid' => (string) $event->event_uuid,
                'error_code' => 'recipient_not_client',
            ]);

            return 'failed';
        }

        $devices = DispositivoUsuario::query()
            ->where('user_id', $event->recipient_user_id)
            ->whereIn('platform', ['ios', 'android'])
            ->whereNotNull('push_token')
            ->where('push_token', '<>', '')
            ->orderBy('id')
            ->get();

        Log::info('charter.push.dispatch_started', [
            'flight_request_id' => (int) $event->flight_request_id,
            'outbox_event_id' => (int) $event->id,
            'event_uuid' => (string) $event->event_uuid,
            'eligible_device_count' => $devices->count(),
        ]);

        if ($devices->isEmpty()) {
            $this->retryEventOrFail($event, 'no_active_devices');
            Log::warning('charter.push.dispatch_deferred', [
                'flight_request_id' => (int) $event->flight_request_id,
                'outbox_event_id' => (int) $event->id,
                'event_uuid' => (string) $event->event_uuid,
                'reason' => 'no_active_devices',
                'eligible_device_count' => 0,
                'result' => (string) $event->fresh()->status,
            ]);

            return $event->fresh()->status;
        }

        foreach ($devices as $device) {
            $delivery = CharterNotificationDelivery::query()->createOrFirst(
                ['outbox_event_id' => $event->id, 'device_uuid' => $device->device_uuid],
                ['status' => 'pending', 'attempts' => 0, 'available_at' => now()],
            );
            $this->deliverToCurrentDevice($event, $delivery);
        }

        return $this->reconcileEvent($event);
    }

    private function deliverToCurrentDevice(CharterNotificationOutboxEvent $event, CharterNotificationDelivery $delivery): void
    {
        $claimed = DB::transaction(function () use ($delivery): ?CharterNotificationDelivery {
            $row = CharterNotificationDelivery::query()->lockForUpdate()->find($delivery->id);
            if (! $row || in_array($row->status, ['sent', 'skipped'], true)) {
                return null;
            }
            $staleBefore = now()->subMinutes((int) config('charter_notifications.processing_timeout_minutes', 10));
            if ($row->status === 'processing' && $row->updated_at?->gt($staleBefore)) {
                return null;
            }
            if ($row->available_at?->gt(now())) {
                return null;
            }

            $maxAttempts = max(1, (int) config('charter_notifications.max_attempts', 6));
            if ((int) $row->attempts >= $maxAttempts) {
                $row->forceFill(['status' => 'failed', 'available_at' => null])->save();

                return null;
            }

            $row->forceFill([
                'status' => 'processing',
                'attempts' => (int) $row->attempts + 1,
                'last_error_code' => null,
            ])->save();

            return $row->fresh();
        }, 3);

        if (! $claimed) {
            return;
        }

        // Re-read ownership and token immediately before sending so a revoked or
        // account-reassigned device cannot receive a queued Charter notification.
        $device = DispositivoUsuario::query()
            ->where('user_id', $event->recipient_user_id)
            ->where('device_uuid', $claimed->device_uuid)
            ->whereIn('platform', ['ios', 'android'])
            ->whereNotNull('push_token')
            ->where('push_token', '<>', '')
            ->first();

        if (! $device) {
            $claimed->forceFill([
                'status' => 'skipped',
                'available_at' => null,
                'last_error_code' => 'device_revoked_or_reassigned',
            ])->save();
            Log::notice('charter.push.delivery_skipped', [
                'flight_request_id' => (int) $event->flight_request_id,
                'outbox_event_id' => (int) $event->id,
                'event_uuid' => (string) $event->event_uuid,
                'delivery_id' => (int) $claimed->id,
                'reason' => 'device_revoked_or_reassigned',
            ]);

            return;
        }

        try {
            $payload = $event->payload ?? [];
            $this->firebase->send($device, [
                'title' => (string) ($payload['title'] ?? ''),
                'message' => (string) ($payload['body'] ?? ''),
            ], [
                'domain' => 'charter',
                'event' => self::EVENT_TYPE,
                'event_uuid' => (string) $event->event_uuid,
                'flight_request_id' => (string) $event->flight_request_id,
            ]);
            $claimed->forceFill([
                'status' => 'sent',
                'sent_at' => now(),
                'available_at' => null,
                'last_error_code' => null,
            ])->save();
            Log::info('charter.push.delivery_sent', [
                'flight_request_id' => (int) $event->flight_request_id,
                'outbox_event_id' => (int) $event->id,
                'event_uuid' => (string) $event->event_uuid,
                'delivery_id' => (int) $claimed->id,
                'device_uuid' => (string) $claimed->device_uuid,
                'platform' => (string) $device->platform,
                'result' => 'accepted_by_fcm',
            ]);
        } catch (Throwable $error) {
            $this->recordDeliveryFailure($event, $claimed, $error);
        }
    }

    private function recordDeliveryFailure(
        CharterNotificationOutboxEvent $event,
        CharterNotificationDelivery $delivery,
        Throwable $error
    ): void {
        $message = $error->getMessage();
        if ($message === 'fcm_token_invalid') {
            $delivery->forceFill([
                'status' => 'skipped',
                'available_at' => null,
                'last_error_code' => 'invalid_token',
            ])->save();
            Log::warning('charter.push.delivery_skipped', [
                'flight_request_id' => (int) $event->flight_request_id,
                'outbox_event_id' => (int) $event->id,
                'event_uuid' => (string) $event->event_uuid,
                'delivery_id' => (int) $delivery->id,
                'error_code' => 'invalid_token',
                'result' => 'token_revoked',
            ]);

            return;
        }

        $maxAttempts = max(1, (int) config('charter_notifications.max_attempts', 6));
        $statusCode = null;
        if (preg_match('/^fcm_delivery_failed_(\d{3})(?:_[a-z0-9_-]+)*$/', $message, $matches)) {
            $statusCode = (int) $matches[1];
        }
        $permanent = in_array($message, [
            'firebase_delivery_disabled_in_financial_demo',
            'firebase_not_configured',
            'firebase_credentials_unavailable',
            'firebase_credentials_invalid',
            'firebase_credentials_project_mismatch',
            'firebase_project_mismatch',
            'fcm_token_missing',
            'fcm_token_is_apns_token',
            'fcm_data_key_invalid',
            'fcm_data_value_invalid',
            'fcm_message_too_large',
        ], true) || ($statusCode !== null && $statusCode >= 400 && $statusCode < 500 && ! in_array($statusCode, [408, 425, 429], true));
        $attempt = (int) $delivery->attempts;
        $retry = ! $permanent && $attempt < $maxAttempts;
        $backoff = config('charter_notifications.backoff_seconds', [60, 120, 300, 900, 1800]);
        $delay = (int) ($backoff[min(max(0, $attempt - 1), max(0, count($backoff) - 1))] ?? 1800);

        $delivery->forceFill([
            'status' => $retry ? 'pending' : 'failed',
            'available_at' => $retry ? now()->addSeconds($delay) : null,
            'last_error_code' => $this->safeErrorCode($message),
        ])->save();
        Log::warning('charter.push.delivery_failed', [
            'flight_request_id' => (int) $event->flight_request_id,
            'outbox_event_id' => (int) $event->id,
            'event_uuid' => (string) $event->event_uuid,
            'delivery_id' => (int) $delivery->id,
            'error_code' => $this->safeErrorCode($message),
            'exception_class' => get_class($error),
            'attempt' => $attempt,
            'result' => $retry ? 'retry_scheduled' : 'failed',
        ]);
    }

    private function reconcileEvent(CharterNotificationOutboxEvent $event): string
    {
        $deliveries = $event->deliveries()->get();
        // Retryable failures are persisted as pending by recordDeliveryFailure.
        // A failed row is final for that device and must never be reopened merely
        // because it has attempts left (for example, FCM INVALID_ARGUMENT).
        $retryable = $deliveries->filter(fn ($row): bool => in_array($row->status, ['pending', 'processing'], true));

        if ($retryable->isNotEmpty()) {
            $next = $retryable->pluck('available_at')->filter()->sort()->first();
            $event->forceFill([
                'status' => 'pending',
                'available_at' => $next ?: now()->addMinute(),
                'last_error_code' => 'delivery_retry_pending',
            ])->save();

            return 'pending';
        }

        $sent = $deliveries->contains(fn ($row): bool => $row->status === 'sent');
        $failed = $deliveries->contains(fn ($row): bool => $row->status === 'failed');
        $status = $sent ? 'sent' : 'failed';
        $errorCode = $failed ? 'one_or_more_device_deliveries_failed' : ($sent ? null : 'no_active_delivery');
        $this->finishEvent($event, $status, $errorCode);

        return $status;
    }

    private function retryEventOrFail(CharterNotificationOutboxEvent $event, string $errorCode): void
    {
        $maxAttempts = max(1, (int) config('charter_notifications.max_attempts', 6));
        if ((int) $event->attempts >= $maxAttempts) {
            $this->finishEvent($event, 'failed', $errorCode);

            return;
        }
        $backoff = config('charter_notifications.backoff_seconds', [60, 120, 300, 900, 1800]);
        $index = min(max(0, (int) $event->attempts - 1), max(0, count($backoff) - 1));
        $event->forceFill([
            'status' => 'pending',
            'available_at' => now()->addSeconds((int) ($backoff[$index] ?? 1800)),
            'last_error_code' => $errorCode,
        ])->save();
    }

    private function finishEvent(CharterNotificationOutboxEvent $event, string $status, ?string $errorCode): void
    {
        $event->forceFill([
            'status' => $status,
            'available_at' => null,
            'processed_at' => now(),
            'last_error_code' => $errorCode,
        ])->save();
    }

    private function safeErrorCode(string $message): string
    {
        if (preg_match('/^fcm_delivery_failed_(\d{3})(?:_([a-z0-9_-]+))?(?:_([a-z0-9_-]+))?$/', $message, $matches)) {
            return implode('_', array_filter(['fcm_http_'.$matches[1], $matches[2] ?? '', $matches[3] ?? '']));
        }

        return match ($message) {
            'firebase_oauth_failed' => 'firebase_oauth_failed',
            'firebase_delivery_disabled_in_financial_demo' => 'firebase_delivery_disabled_in_financial_demo',
            'firebase_credentials_unavailable' => 'firebase_credentials_unavailable',
            'firebase_credentials_invalid' => 'firebase_credentials_invalid',
            'firebase_credentials_project_mismatch' => 'firebase_credentials_project_mismatch',
            'firebase_project_mismatch' => 'firebase_project_mismatch',
            'firebase_not_configured' => 'firebase_not_configured',
            'fcm_token_missing' => 'fcm_token_missing',
            'fcm_token_is_apns_token' => 'fcm_token_is_apns_token',
            'fcm_data_key_invalid' => 'fcm_data_key_invalid',
            'fcm_data_value_invalid' => 'fcm_data_value_invalid',
            'fcm_message_too_large' => 'fcm_message_too_large',
            'fcm_token_invalid' => 'invalid_token',
            default => 'firebase_delivery_error',
        };
    }
}
