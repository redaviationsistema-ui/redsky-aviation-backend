<?php

namespace Tests\Feature;

use App\Modelos\EmptyLegOutboxEvent;
use App\Modelos\Notificacion;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegEventOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class EmptyLegOutboxNotificationsTest extends TestCase
{
    use DatabaseTransactions;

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

    public function test_notifications_stay_pending_and_financial_writes_stay_off_by_default(): void
    {
        config()->set('empty_legs.notifications_enabled', false);
        $event = app(EmptyLegEventOutbox::class)->record('empty_legs.publication.published', 'publication', 987655,
            'test:empty-leg-disabled-delivery:987655');

        $this->artisan('skygroup:process-empty-leg-notifications')
            ->expectsOutput('Empty Leg notification delivery is disabled; persisted events remain pending.')
            ->assertSuccessful();
        $this->assertSame('pending', $event->fresh()->status);

        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->withToken(TokenApi::issue($admin))->getJson('/api/v1/admin/empty-legs/financial-capabilities')
            ->assertOk()->assertJsonPath('capabilities.can_view_financials', true)
            ->assertJsonPath('capabilities.can_request_refunds', false)
            ->assertJsonPath('availability.production_financial_writes_enabled', false)
            ->assertJsonMissingPath('authorized_user_ids');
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
