<?php

namespace Tests\Feature;

use App\Jobs\EmptyLegs\ProcessEmptyLegOutboxEvent;
use App\Modelos\EmptyLegOutboxEvent;
use App\Modelos\Notificacion;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegEventOutbox;
use App\Servicios\EmptyLegs\EmptyLegNotificationDispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegOutboxNotificationsTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    public function test_outbox_records_are_idempotent_and_persist_in_the_caller_transaction(): void
    {
        $events = app(EmptyLegEventOutbox::class);
        $first = $events->record('empty_legs.booking.held', 'booking', 987654,
            'test:empty-leg-outbox:987654', ['booking_id' => 987654]);
        $second = $events->record('empty_legs.booking.held', 'booking', 987654,
            'test:empty-leg-outbox:987654', ['booking_id' => 987654]);

        $this->assertSame($first->event_uuid, $second->event_uuid);
        $this->assertSame(1, EmptyLegOutboxEvent::query()
            ->where('idempotency_key', 'test:empty-leg-outbox:987654')->count());
    }

    public function test_notification_api_filters_empty_legs_and_keeps_user_ownership(): void
    {
        $owner = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $other = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $emptyLeg = Notificacion::query()->create([
            'user_id' => $owner->id, 'type' => 'empty_legs.booking.confirmed',
            'title' => 'Confirmada', 'message' => 'Reservación confirmada',
            'payload' => ['domain' => 'empty_legs'], 'data' => ['domain' => 'empty_legs'],
            'idempotency_key' => 'test:notification:empty-leg:'.$owner->id,
        ]);
        Notificacion::query()->create([
            'user_id' => $owner->id, 'type' => 'charter.payment_received',
            'title' => 'Pago', 'message' => 'Pago recibido', 'data' => [],
        ]);

        $this->withToken(TokenApi::issue($owner))
            ->getJson('/api/v1/client/empty-leg-notifications')
            ->assertOk()->assertJsonCount(1, 'notifications.data')
            ->assertJsonPath('notifications.data.0.id', $emptyLeg->id)
            ->assertJsonMissingPath('notifications.data.0.idempotency_key');

        $this->withToken(TokenApi::issue($other))
            ->postJson('/api/v1/client/empty-leg-notifications/'.$emptyLeg->id.'/read')
            ->assertForbidden();
        $this->assertNull($emptyLeg->fresh()->read_at);
    }

    public function test_event_without_recipients_reaches_auditable_terminal_state_with_delivery_disabled(): void
    {
        config()->set('empty_legs.notifications_enabled', false);
        $event = app(EmptyLegEventOutbox::class)->record('empty_legs.publication.published', 'publication', 987655,
            'test:empty-leg-disabled-delivery:987655');

        $this->artisan('skygroup:process-empty-leg-notifications', ['--event-id' => $event->id])->assertSuccessful();
        $this->assertSame('no_recipients', $event->fresh()->status);
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame('no_recipients', $event->fresh()->last_error);

        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->withToken(TokenApi::issue($admin))->getJson('/api/v1/admin/empty-legs/financial-capabilities')
            ->assertOk()->assertJsonPath('capabilities.can_view_financials', false)
            ->assertJsonPath('capabilities.can_request_refunds', false)
            ->assertJsonPath('availability.production_financial_writes_enabled', false)
            ->assertJsonMissingPath('authorized_user_ids');
    }

    public function test_recipient_events_defer_without_attempts_until_in_app_notifications_are_enabled(): void
    {
        config()->set('empty_legs.notifications_enabled', false);
        $leg = $this->leg();
        $event = app(EmptyLegEventOutbox::class)->record(
            'empty_legs.publication.published', 'publication', (int) $leg->publication->id,
            'test:empty-leg-deferred:'.$leg->publication->id,
        );

        $this->artisan('skygroup:process-empty-leg-notifications', ['--event-id' => $event->id])->assertSuccessful();
        $this->assertSame('pending', $event->fresh()->status);
        $this->assertSame(0, (int) $event->fresh()->attempts);
        $this->assertSame('notifications_disabled', $event->fresh()->last_error);
        $this->assertNull($event->fresh()->processed_at);
    }

    public function test_in_app_delivery_processes_once_with_email_and_push_disabled(): void
    {
        config()->set('empty_legs.notifications_enabled', true);
        config()->set('empty_legs.email_enabled', false);
        config()->set('empty_legs.push_enabled', false);
        $leg = $this->leg();
        $providerUserId = (int) $leg->provider->user->id;
        $event = app(EmptyLegEventOutbox::class)->record(
            'empty_legs.publication.published', 'publication', (int) $leg->publication->id,
            'test:empty-leg-in-app-only:'.$leg->publication->id,
        );

        $this->artisan('skygroup:process-empty-leg-notifications', ['--event-id' => $event->id])->assertSuccessful();
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertDatabaseHas('empty_leg_notification_deliveries', [
            'event_uuid' => $event->event_uuid,
            'recipient_user_id' => $providerUserId,
            'channel' => 'in_app',
            'status' => 'sent',
        ]);
        $this->assertDatabaseMissing('empty_leg_notification_deliveries', [
            'event_uuid' => $event->event_uuid,
            'channel' => 'email',
        ]);
        $this->assertDatabaseMissing('empty_leg_notification_deliveries', [
            'event_uuid' => $event->event_uuid,
            'channel' => 'push',
        ]);
        $this->assertSame(1, Notificacion::query()->where('idempotency_key',
            "empty-leg:{$event->event_uuid}:user:{$providerUserId}:in_app")->count());

        $this->artisan('skygroup:process-empty-leg-notifications', ['--event-id' => $event->id])->assertSuccessful();
        $this->assertSame(1, Notificacion::query()->where('idempotency_key',
            "empty-leg:{$event->event_uuid}:user:{$providerUserId}:in_app")->count());
    }

    public function test_failed_event_uses_bounded_backoff_and_can_recover_idempotently(): void
    {
        $event = app(EmptyLegEventOutbox::class)->record(
            'empty_legs.publication.synthetic_retry', 'publication', 987656,
            'test:empty-leg-retry:'.Str::uuid(),
        );
        $job = new ProcessEmptyLegOutboxEvent((int) $event->id);
        $failedDelivery = \Mockery::mock(EmptyLegNotificationDispatcher::class);
        $failedDelivery->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('synthetic_gateway_timeout'));

        $this->assertSame('failed', $job->handle($failedDelivery));
        $event->refresh();
        $this->assertSame('pending', $event->status);
        $this->assertSame(1, (int) $event->attempts);
        $this->assertSame('synthetic_gateway_timeout', $event->last_error);
        $this->assertNotNull($event->available_at);

        $this->travel(31)->seconds();
        $recoveredDelivery = \Mockery::mock(EmptyLegNotificationDispatcher::class);
        $recoveredDelivery->shouldReceive('dispatch')->once()->andReturn('processed');
        $this->assertSame('processed', $job->handle($recoveredDelivery));
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(2, (int) $event->fresh()->attempts);
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_unconfigured_reminder_thresholds_do_not_create_events(): void
    {
        $this->assertSame([], config('empty_legs.notification_reminders.balance_hours_before_due'));
        $this->assertSame([], config('empty_legs.notification_reminders.flight_hours_before_departure'));
        $this->artisan('skygroup:scan-empty-leg-reminders')
            ->expectsOutput('Persisted 0 new reminder events.')
            ->assertSuccessful();
    }
}
