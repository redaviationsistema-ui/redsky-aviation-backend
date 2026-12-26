<?php

namespace App\Servicios\EmptyLegs;

use App\Mail\EmptyLegOperationalNotification;
use App\Modelos\DispositivoUsuario;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegNotificationDelivery as Delivery;
use App\Modelos\EmptyLegOutboxEvent as OutboxRecord;
use App\Modelos\EmptyLegPublication;
use App\Modelos\Notificacion;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use App\Servicios\Notificaciones\FirebaseCloudMessagingGateway;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class EmptyLegNotificationDispatcher
{
    public function __construct(
        private readonly EmptyLegNotificationPresenter $presenter,
        private readonly FirebaseCloudMessagingGateway $firebase,
    ) {}

    /** Returns processed, no_recipients, or deferred without discarding an event. */
    public function dispatch(OutboxRecord $event): string
    {
        if (config('financial_environment.environment') === 'demo') {
            return 'demo_external_notifications_suppressed';
        }
        [$booking, $publication, $providerId] = $this->aggregate($event);
        // Keep the event durable/idempotent for audit, but never route synthetic
        // records into real client/provider in-app, email, or push channels.
        if ($this->syntheticAggregate($booking, $publication)) {
            return 'test_suppressed';
        }
        $recipients = $this->recipients($event, $booking, $publication, $providerId);
        if ($recipients === []) {
            return 'no_recipients';
        }
        // Keep events with actual recipients pending until in-app notifications are enabled.
        // Email and push remain independent optional delivery channels below.
        if (! config('empty_legs.notifications_enabled', false)) {
            return 'deferred';
        }

        foreach ($recipients as $target) {
            /** @var Usuario $user */
            $user = $target['user'];
            $presentation = $this->presenter->present($event->event_type, $user);
            $payload = $this->navigationPayload($event, $target['audience'], $booking, $publication);
            $this->writeInApp($event, $user, $target, $presentation, $payload);

            if (config('empty_legs.email_enabled', false) && $this->emailAllowed($user, $target, $event)) {
                $this->deliverEmail($event, $user, $presentation);
            }

            if (config('empty_legs.push_enabled', false)) {
                $this->deliverPush($event, $user, $presentation, $payload);
            }
        }

        return 'processed';
    }

    public function syntheticAggregate(?EmptyLegBooking $booking, ?EmptyLegPublication $publication): bool
    {
        return (bool) ($booking?->is_test ?? false) || (bool) ($publication?->is_test ?? false);
    }

    private function aggregate(OutboxRecord $event): array
    {
        if ($event->aggregate_type === 'booking') {
            $booking = EmptyLegBooking::query()->with('publication.emptyLeg')->find($event->aggregate_id);
            $publication = $booking?->publication;

            return [$booking, $publication, (int) ($publication?->emptyLeg?->provider_id ?? 0) ?: null];
        }
        if ($event->aggregate_type === 'publication') {
            $publication = EmptyLegPublication::query()->with('emptyLeg')->find($event->aggregate_id);

            return [null, $publication, (int) ($publication?->emptyLeg?->provider_id ?? 0) ?: null];
        }

        return [null, null, null];
    }

    private function recipients(OutboxRecord $event, ?EmptyLegBooking $booking, ?EmptyLegPublication $publication, ?int $providerId): array
    {
        $recipients = [];
        $type = $event->event_type;
        $bookingOnlyClient = in_array($type, [
            'empty_legs.booking.expiry_reminder',
            'empty_legs.booking.balance_reminder',
            'empty_legs.flight.reminder',
        ], true);

        if ($booking && ! $bookingOnlyClient && $booking->client_id) {
            $client = Usuario::query()->find($booking->client_id);
            if ($client) {
                $recipients[(string) $client->id] = ['user' => $client, 'audience' => 'client', 'provider_id' => $providerId];
            }
        }
        if ($bookingOnlyClient && $booking?->client_id) {
            $client = Usuario::query()->find($booking->client_id);
            if ($client) {
                $recipients[(string) $client->id] = ['user' => $client, 'audience' => 'client', 'provider_id' => $providerId];
            }
        }

        if ($providerId && ! $bookingOnlyClient) {
            $ownerId = Proveedor::query()->whereKey($providerId)->value('user_id')
                ?: Usuario::query()->where('provider_id', $providerId)->value('id');
            $providerUser = $ownerId ? Usuario::query()->find($ownerId) : null;
            if ($providerUser) {
                $recipients[(string) $providerUser->id] = ['user' => $providerUser, 'audience' => 'provider', 'provider_id' => $providerId];
            }
        }

        if (in_array($type, [
            'empty_legs.refund.review_required',
            'empty_legs.cancellation.requested',
            'empty_legs.financial.exception',
            'empty_legs.publication.cancelled',
            'empty_legs.flight.completed',
            'empty_legs.reschedule.proposed',
            'empty_legs.reschedule.accepted',
            'empty_legs.reschedule.rejected',
        ], true)) {
            $admins = Usuario::query()->where(function ($query) {
                $query->where('role', 'admin')->orWhere('operational_role', 'admin')
                    ->orWhereHas('roles', fn ($roles) => $roles->where('code', 'admin'));
            })->get();
            foreach ($admins as $admin) {
                $recipients[(string) $admin->id] = ['user' => $admin, 'audience' => 'admin', 'provider_id' => $providerId];
            }
        }

        return array_values($recipients);
    }

    private function navigationPayload(OutboxRecord $event, string $audience, ?EmptyLegBooking $booking, ?EmptyLegPublication $publication): array
    {
        $type = $event->event_type;
        $financial = str_contains($type, '.payment.') || str_contains($type, '.refund.') || str_contains($type, '.financial.') || str_contains($type, '.balance_');
        $destination = match ($audience) {
            'client' => 'client.empty_leg_booking',
            'provider' => $booking ? 'provider.empty_leg_booking' : 'provider.empty_leg_publication',
            default => $financial ? 'admin.empty_leg_financial' : 'admin.empty_legs',
        };

        return array_filter([
            'domain' => 'empty_legs',
            'event_uuid' => $event->event_uuid,
            'type' => $type,
            'booking_id' => $booking?->id,
            'publication_id' => $publication?->id,
            'empty_leg_id' => $publication?->empty_leg_id,
            'reschedule_proposal_uuid' => $event->payload['reschedule_proposal_uuid'] ?? null,
            'destination' => $destination,
            'occurred_at' => $event->occurred_at?->toIso8601String(),
        ], static fn ($value) => $value !== null);
    }

    private function writeInApp(OutboxRecord $event, Usuario $user, array $target, array $presentation, array $payload): void
    {
        $key = "empty-leg:{$event->event_uuid}:user:{$user->id}:in_app";
        DB::transaction(function () use ($event, $user, $target, $presentation, $payload, $key): void {
            $delivery = Delivery::query()->createOrFirst(['delivery_key' => $key], [
                'event_uuid' => $event->event_uuid,
                'recipient_user_id' => $user->id,
                'channel' => 'in_app',
                'status' => 'pending',
            ]);
            if ($delivery->status === 'sent') {
                return;
            }

            Notificacion::query()->createOrFirst(['idempotency_key' => $key], [
                'user_id' => $user->id,
                'provider_id' => $target['audience'] === 'provider' ? $target['provider_id'] : null,
                'type' => $event->event_type,
                'title' => $presentation['title'],
                'message' => $presentation['message'],
                'payload' => $payload + ['locale' => $presentation['locale']],
                'data' => $payload + ['locale' => $presentation['locale']],
            ]);
            $delivery->forceFill(['status' => 'sent', 'sent_at' => now('UTC'), 'last_error_code' => null])->save();
        }, 3);
    }

    private function emailAllowed(Usuario $user, array $target, OutboxRecord $event): bool
    {
        if (! is_string($user->email) || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if ($target['audience'] !== 'provider' || ! $target['provider_id']) {
            return true;
        }

        $profile = $user->loadMissing('profile')->profile;
        $taxData = is_array($profile?->tax_data) ? $profile->tax_data : [];
        $settings = is_array($taxData['provider_settings'] ?? null) ? $taxData['provider_settings'] : [];
        if (($settings['email_notifications'] ?? true) !== true) {
            return false;
        }
        $financial = str_contains($event->event_type, '.payment.') || str_contains($event->event_type, '.refund.') || str_contains($event->event_type, '.financial.') || str_contains($event->event_type, '.balance_');

        return ($financial ? ($settings['payment_alerts'] ?? true) : ($settings['ops_alerts'] ?? true)) === true;
    }

    private function deliverEmail(OutboxRecord $event, Usuario $user, array $presentation): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('empty_leg_external_delivery_inside_transaction');
        }
        $key = "empty-leg:{$event->event_uuid}:user:{$user->id}:email";
        $delivery = $this->claimDelivery($event, $user, 'email', null, $key);
        if (! $delivery) {
            return;
        }
        $previousLocale = App::currentLocale();
        try {
            App::setLocale($presentation['locale']);
            Mail::to($user->email)->send(new EmptyLegOperationalNotification($presentation['title'], $presentation['message']));
            $this->finishDelivery($delivery, 'sent');
        } catch (Throwable $error) {
            $this->failDelivery($delivery, $error);
            throw $error;
        } finally {
            App::setLocale($previousLocale);
        }
    }

    private function deliverPush(OutboxRecord $event, Usuario $user, array $presentation, array $payload): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('empty_leg_external_delivery_inside_transaction');
        }
        $devices = DispositivoUsuario::query()->where('user_id', $user->id)->whereNotNull('push_token')->get();
        foreach ($devices as $device) {
            $key = "empty-leg:{$event->event_uuid}:user:{$user->id}:device:".hash('sha256', $device->device_uuid).':push';
            $delivery = $this->claimDelivery($event, $user, 'push', $device->device_uuid, $key);
            if (! $delivery) {
                continue;
            }
            try {
                $this->firebase->send($device, $presentation, [
                    'domain' => 'empty_legs', 'event_uuid' => $event->event_uuid, 'type' => $event->event_type,
                    'destination' => $payload['destination'],
                    'booking_id' => (string) ($payload['booking_id'] ?? ''),
                    'publication_id' => (string) ($payload['publication_id'] ?? ''),
                    'empty_leg_id' => (string) ($payload['empty_leg_id'] ?? ''),
                ]);
                $this->finishDelivery($delivery, 'sent');
            } catch (Throwable $error) {
                if ($error->getMessage() === 'fcm_token_invalid') {
                    $this->finishDelivery($delivery, 'skipped', 'invalid_token');

                    continue;
                }
                $this->failDelivery($delivery, $error);
                throw $error;
            }
        }
    }

    private function claimDelivery(OutboxRecord $event, Usuario $user, string $channel, ?string $deviceUuid, string $key): ?Delivery
    {
        return DB::transaction(function () use ($event, $user, $channel, $deviceUuid, $key): ?Delivery {
            $delivery = Delivery::query()->createOrFirst(['delivery_key' => $key], [
                'event_uuid' => $event->event_uuid,
                'recipient_user_id' => $user->id,
                'channel' => $channel,
                'device_uuid' => $deviceUuid,
                'status' => 'pending',
                'available_at' => now('UTC'),
            ]);
            $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if (in_array($delivery->status, ['sent', 'skipped'], true)
                || (int) $delivery->attempts >= max(1, (int) config('empty_legs.notification_max_attempts', 6))
                || ($delivery->available_at && EmptyLegUtcTimestamp::isAfter(
                    'empty_leg_notification_deliveries', (int) $delivery->id, 'available_at', now('UTC'),
                ))
                || ($delivery->status === 'processing' && EmptyLegUtcTimestamp::isAfter(
                    'empty_leg_notification_deliveries', (int) $delivery->id, 'updated_at', now('UTC')->subMinutes(10),
                ))) {
                return null;
            }
            $delivery->status = 'processing';
            $delivery->attempts = (int) $delivery->attempts + 1;
            $delivery->available_at = null;
            $delivery->last_error_code = null;
            $delivery->save();

            return $delivery;
        }, 3);
    }

    private function finishDelivery(Delivery $delivery, string $status, ?string $code = null): void
    {
        $delivery->forceFill(['status' => $status, 'sent_at' => $status === 'sent' ? now('UTC') : null, 'last_error_code' => $code])->save();
    }

    private function failDelivery(Delivery $delivery, Throwable $error): void
    {
        $max = max(1, (int) config('empty_legs.notification_max_attempts', 6));
        $attempts = (int) $delivery->attempts;
        $delay = min(3600, 30 * (2 ** min(10, max(0, $attempts - 1))));
        $delivery->forceFill([
            'status' => $attempts >= $max ? 'failed' : 'pending',
            'available_at' => $attempts >= $max ? null : now('UTC')->addSeconds($delay),
            'last_error_code' => Str::limit(preg_replace('/[^a-zA-Z0-9_.-]/', '_', $error->getMessage()) ?: 'delivery_error', 100, ''),
        ])->save();
    }
}
