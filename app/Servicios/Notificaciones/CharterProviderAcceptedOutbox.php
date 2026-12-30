<?php

namespace App\Servicios\Notificaciones;

use App\Modelos\CharterNotificationOutboxEvent;
use App\Modelos\SolicitudVuelo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CharterProviderAcceptedOutbox
{
    public function record(SolicitudVuelo $flight): ?CharterNotificationOutboxEvent
    {
        $client = $flight->client;
        if (! $client || ! in_array(strtolower((string) $client->role), ['client', 'cliente'], true)) {
            Log::warning('Charter acceptance outbox skipped because the request owner is not a client account.', [
                'flight_request_id' => $flight->id,
                'recipient_user_id' => $flight->client_id,
            ]);

            return null;
        }

        $transitionUuid = (string) Str::uuid();
        $requestId = (int) $flight->id;
        $recipientId = (int) $client->id;
        $origin = trim((string) $flight->origin) ?: 'origen por confirmar';
        $destination = trim((string) $flight->destination) ?: 'destino por confirmar';
        $pushEnabled = config('charter_notifications.enabled', false)
            && config('charter_notifications.push_enabled', false);
        $disabledReason = ! config('charter_notifications.enabled', false)
            ? 'charter_notifications_disabled'
            : 'charter_push_disabled';

        return CharterNotificationOutboxEvent::query()->create([
            'event_uuid' => $transitionUuid,
            'transition_uuid' => $transitionUuid,
            'event_type' => 'charter.provider_accepted',
            'flight_request_id' => $requestId,
            'recipient_user_id' => $recipientId,
            'idempotency_key' => "charter:provider_accepted:request:{$requestId}:transition:{$transitionUuid}:user:{$recipientId}",
            'payload' => [
                'title' => '¡Tu solicitud de vuelo ha sido aceptada!',
                'body' => "El proveedor ha aceptado tu vuelo {$origin} - {$destination}. Consulta los detalles para continuar con tu reservación.",
                'domain' => 'charter',
                'event' => 'charter.provider_accepted',
                'event_uuid' => $transitionUuid,
                'flight_request_id' => (string) $requestId,
            ],
            'status' => $pushEnabled ? 'pending' : 'skipped',
            'attempts' => 0,
            'occurred_at' => now(),
            'available_at' => $pushEnabled ? now() : null,
            'processed_at' => $pushEnabled ? null : now(),
            'last_error_code' => $pushEnabled ? null : $disabledReason,
        ]);
    }
}
