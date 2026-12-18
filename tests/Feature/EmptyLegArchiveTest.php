<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\TokenApi;
use App\Modelos\EmptyLeg;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegArchiveTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires the isolated Empty Legs PostgreSQL test database.');
        }
    }

    public function test_provider_can_soft_delete_only_an_empty_draft_and_the_row_remains_in_database(): void
    {
        $leg = $this->leg();
        $this->withToken(TokenApi::issue($leg->provider->user));

        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id)->assertOk()->assertJsonPath('deleted', true);

        $this->assertSoftDeleted('empty_legs', ['id' => $leg->id]);
        $this->assertDatabaseHas('empty_leg_publications', ['empty_leg_id' => $leg->id, 'status' => 'draft']);
        $this->getJson('/api/v1/operator/empty-legs')->assertOk()->assertJsonCount(0, 'empty_legs.data');
        $this->withToken(TokenApi::issue(Usuario::factory()->create(['role' => 'admin'])));
        $this->getJson('/api/v1/admin/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.id', $leg->id)
            ->assertJsonStructure(['empty_leg' => ['deleted_at']]);
    }

    public function test_cancelled_publication_can_be_archived_listed_and_restored_without_republishing(): void
    {
        $leg = $this->leg();
        app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Cancelled, 'Cancelación local de prueba');
        $this->withToken(TokenApi::issue($leg->provider->user));

        $this->postJson('/api/v1/operator/empty-legs/'.$leg->id.'/archive')->assertOk()
            ->assertJsonPath('empty_leg.publication.display_status', 'archived')
            ->assertJsonPath('empty_leg.publication.allowed_actions.0', 'restore');
        $this->assertDatabaseHas('empty_leg_publications', ['id' => $leg->publication->id, 'status' => 'cancelled']);
        $this->getJson('/api/v1/operator/empty-legs')->assertOk()->assertJsonCount(0, 'empty_legs.data');
        $this->getJson('/api/v1/operator/empty-legs?status=archived')->assertOk()->assertJsonPath('empty_legs.data.0.publication.status', 'cancelled');
        $this->withToken(TokenApi::issue($this->client()));
        $this->getJson('/api/v1/client/empty-legs')->assertOk()->assertJsonMissing(['id' => $leg->id]);
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertNotFound();

        $this->withToken(TokenApi::issue($leg->provider->user));
        $this->postJson('/api/v1/operator/empty-legs/'.$leg->id.'/restore')->assertOk()
            ->assertJsonPath('empty_leg.publication.status', 'cancelled')
            ->assertJsonPath('empty_leg.publication.archived_at', null);
        $this->getJson('/api/v1/operator/empty-legs?status=cancelled')->assertOk()->assertJsonCount(1, 'empty_legs.data');
    }

    public function test_archive_and_delete_are_rejected_for_active_foreign_or_reserved_publications(): void
    {
        $leg = $this->leg();
        DB::table('empty_leg_publications')->where('id', $leg->publication->id)->update(['status' => 'published']);
        $this->withToken(TokenApi::issue($leg->provider->user));
        $this->postJson('/api/v1/operator/empty-legs/'.$leg->id.'/archive')->assertConflict();
        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id)->assertConflict();

        $other = $this->leg();
        $this->postJson('/api/v1/operator/empty-legs/'.$other->id.'/archive')->assertNotFound();
    }

    public function test_active_reservation_blocks_archiving_and_remains_available_to_the_provider(): void
    {
        config(['empty_legs.bookings_enabled' => true]);
        $leg = app(EmptyLegService::class)->transition(
            ($draft = $this->leg())->provider_id,
            $draft->id,
            EmptyLegPublicationStatus::Published,
            null,
        );
        $client = $this->client();
        $this->withToken(TokenApi::issue($client));
        $booking = $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1], ['Idempotency-Key' => 'archive-active-hold'])
            ->assertCreated()->json('booking.id');

        $this->withToken(TokenApi::issue($leg->provider->user));
        $this->postJson('/api/v1/operator/empty-legs/'.$leg->id.'/archive')->assertConflict();
        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id.'/bookings')->assertOk()->assertJsonPath('bookings.data.0.id', $booking);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $booking, 'status' => 'held']);
    }

    public function test_archive_rejects_pending_financial_exceptions_and_preserves_history(): void
    {
        $leg = $this->leg();
        $bookingId = DB::table('empty_leg_bookings')->insertGetId([
            'folio' => (string) \Illuminate\Support\Str::uuid(),
            'publication_id' => $leg->publication->id,
            'client_id' => $this->client()->id,
            'quantity' => 1,
            'status' => 'cancelled',
            'unit_price_minor' => 245000,
            'currency' => 'MXN',
            'total_minor' => 245000,
            'deposit_percent' => 50,
            'deposit_minor' => 122500,
            'balance_minor' => 122500,
            'expires_at' => now('UTC')->subMinute(),
            'financial_status' => 'review_required',
            'paid_minor' => 0,
            'refunded_minor' => 0,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        DB::table('empty_leg_publications')->where('id', $leg->publication->id)->update(['status' => 'cancelled']);
        DB::table('empty_leg_financial_exceptions')->insert([
            'booking_id' => $bookingId, 'exception_type' => 'manual_review', 'status' => 'open',
            'code' => 'test_pending', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->withToken(TokenApi::issue($leg->provider->user));

        $this->postJson('/api/v1/operator/empty-legs/'.$leg->id.'/archive')->assertConflict();
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('empty_leg_financial_exceptions', ['booking_id' => $bookingId, 'resolved_at' => null]);
    }

    public function test_provider_physically_deletes_an_eligible_draft_and_keeps_audit_and_parent_records(): void
    {
        $leg = $this->leg();
        $providerUser = $leg->provider->user;
        $ids = [
            'leg' => $leg->id,
            'publication' => $leg->publication->id,
            'provider' => $leg->provider_id,
            'aircraft' => $leg->aircraft_id,
            'origin' => $leg->origin_airport_id,
            'destination' => $leg->destination_airport_id,
        ];
        $this->withToken(TokenApi::issue($providerUser));

        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.allowed_actions.0', 'edit')
            ->assertJsonFragment(['force_delete']);

        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id.'/permanent', ['confirmation' => 'eliminar'])->assertUnprocessable();
        $this->assertDatabaseHas('empty_legs', ['id' => $ids['leg']]);

        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id.'/permanent', ['confirmation' => 'ELIMINAR'])
            ->assertOk()->assertJsonPath('deleted', true)->assertJsonPath('id', $ids['leg']);

        $this->assertDatabaseMissing('empty_legs', ['id' => $ids['leg']]);
        $this->assertDatabaseMissing('empty_leg_publications', ['id' => $ids['publication']]);
        $this->assertDatabaseHas('providers', ['id' => $ids['provider']]);
        $this->assertDatabaseHas('aircraft', ['id' => $ids['aircraft']]);
        $this->assertDatabaseHas('airports', ['id' => $ids['origin']]);
        $this->assertDatabaseHas('airports', ['id' => $ids['destination']]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $providerUser->id,
            'action' => 'empty_leg.permanently_deleted',
            'module' => 'empty_legs',
            'entity' => 'empty_leg',
            'entity_id' => (string) $ids['leg'],
            'result' => 'success',
        ]);
        $this->getJson('/api/v1/operator/empty-legs/'.$ids['leg'])->assertNotFound();
        $this->withToken(TokenApi::issue($this->client()));
        $this->getJson('/api/v1/client/empty-legs/'.$ids['leg'])->assertNotFound();
    }

    public function test_provider_can_permanently_delete_cancelled_and_archived_terminal_empty_legs(): void
    {
        $cancelled = $this->leg();
        app(EmptyLegService::class)->transition($cancelled->provider_id, $cancelled->id, EmptyLegPublicationStatus::Cancelled, 'Synthetic test cancellation');
        $this->markPublicationEventsProcessed($cancelled->publication->id);
        $this->withToken(TokenApi::issue($cancelled->provider->user));
        $this->getJson('/api/v1/operator/empty-legs/'.$cancelled->id)->assertOk()->assertJsonFragment(['force_delete']);
        $this->deleteJson('/api/v1/operator/empty-legs/'.$cancelled->id.'/permanent', ['confirmation' => 'ELIMINAR'])->assertOk();
        $this->assertDatabaseMissing('empty_legs', ['id' => $cancelled->id]);

        $archived = $this->leg();
        app(EmptyLegService::class)->transition($archived->provider_id, $archived->id, EmptyLegPublicationStatus::Cancelled, 'Synthetic test cancellation');
        $this->markPublicationEventsProcessed($archived->publication->id);
        app(EmptyLegService::class)->archive($archived->provider_id, $archived->id);
        $this->withToken(TokenApi::issue($archived->provider->user));
        $this->getJson('/api/v1/operator/empty-legs?status=archived')->assertOk()->assertJsonFragment(['force_delete']);
        $this->deleteJson('/api/v1/operator/empty-legs/'.$archived->id.'/permanent', ['confirmation' => 'ELIMINAR'])->assertOk();
        $this->assertDatabaseMissing('empty_legs', ['id' => $archived->id]);
    }

    public function test_soft_deleted_drafts_are_available_in_the_deleted_filter_for_permanent_cleanup(): void
    {
        $leg = $this->leg();
        $this->withToken(TokenApi::issue($leg->provider->user));
        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id)->assertOk();

        $this->getJson('/api/v1/operator/empty-legs?status=deleted')->assertOk()
            ->assertJsonPath('empty_legs.data.0.id', $leg->id)
            ->assertJsonPath('empty_legs.data.0.publication.display_status', 'deleted')
            ->assertJsonFragment(['force_delete']);

        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id.'/permanent', ['confirmation' => 'ELIMINAR'])->assertOk();
        $this->assertDatabaseMissing('empty_legs', ['id' => $leg->id]);
        $this->assertDatabaseMissing('empty_leg_publications', ['empty_leg_id' => $leg->id]);
    }

    public function test_permanent_delete_is_hidden_or_rejected_for_active_or_foreign_records(): void
    {
        $leg = $this->leg();
        DB::table('empty_leg_publications')->where('id', $leg->publication->id)->update(['status' => 'published']);
        $this->withToken(TokenApi::issue($leg->provider->user));

        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonMissing(['force_delete']);
        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id.'/permanent', ['confirmation' => 'ELIMINAR'])
            ->assertConflict()->assertJsonFragment(['message' => 'Solo se pueden eliminar definitivamente borradores, publicaciones canceladas o archivadas cuyo estado subyacente sea terminal.']);
        $this->assertDatabaseHas('empty_legs', ['id' => $leg->id]);

        $foreign = $this->leg();
        $this->deleteJson('/api/v1/operator/empty-legs/'.$foreign->id.'/permanent', ['confirmation' => 'ELIMINAR'])->assertNotFound();
        $this->assertDatabaseHas('empty_legs', ['id' => $foreign->id]);
    }

    public function test_permanent_delete_preserves_reservation_passenger_and_payment_history(): void
    {
        $legWithPassenger = $this->leg();
        $bookingWithPassenger = $this->createCancelledBooking($legWithPassenger);
        DB::table('empty_leg_passengers')->insert([
            'booking_id' => $bookingWithPassenger,
            'position' => 1,
            'full_name' => 'Synthetic Passenger',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        app(EmptyLegService::class)->transition($legWithPassenger->provider_id, $legWithPassenger->id, EmptyLegPublicationStatus::Cancelled, 'Synthetic test cancellation');
        app(EmptyLegService::class)->archive($legWithPassenger->provider_id, $legWithPassenger->id);
        $this->withToken(TokenApi::issue($legWithPassenger->provider->user));
        $this->getJson('/api/v1/operator/empty-legs/'.$legWithPassenger->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.blocked_actions.force_delete', 'El Empty Leg conserva pasajeros asociados; se debe preservar ese historial.');
        $this->deleteJson('/api/v1/operator/empty-legs/'.$legWithPassenger->id.'/permanent', ['confirmation' => 'ELIMINAR'])
            ->assertConflict()->assertJsonFragment(['message' => 'El Empty Leg conserva pasajeros asociados; se debe preservar ese historial.']);
        $this->assertDatabaseHas('empty_leg_passengers', ['booking_id' => $bookingWithPassenger, 'full_name' => 'Synthetic Passenger']);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingWithPassenger]);

        $legWithPayment = $this->leg();
        $bookingWithPayment = $this->createCancelledBooking($legWithPayment);
        $attemptId = $this->createFailedPaymentAttempt($bookingWithPayment);
        $this->withToken(TokenApi::issue($legWithPayment->provider->user));
        $this->deleteJson('/api/v1/operator/empty-legs/'.$legWithPayment->id.'/permanent', ['confirmation' => 'ELIMINAR'])
            ->assertConflict()->assertJsonFragment(['message' => 'El Empty Leg conserva intentos o registros de pago; se debe preservar su historial financiero.']);
        $this->assertDatabaseHas('empty_leg_payment_attempts', ['id' => $attemptId, 'booking_id' => $bookingWithPayment]);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingWithPayment]);
        $this->assertDatabaseHas('empty_legs', ['id' => $legWithPayment->id]);
    }

    public function test_archived_eligible_leg_keeps_delete_action_and_archived_block_explains_protected_history(): void
    {
        $eligible = $this->leg();
        app(EmptyLegService::class)->transition($eligible->provider_id, $eligible->id, EmptyLegPublicationStatus::Cancelled, 'Synthetic cancellation');
        $this->markPublicationEventsProcessed($eligible->publication->id);
        app(EmptyLegService::class)->archive($eligible->provider_id, $eligible->id);
        $this->withToken(TokenApi::issue($eligible->provider->user));
        $this->getJson('/api/v1/operator/empty-legs?status=archived')->assertOk()->assertJsonFragment(['force_delete']);
        $this->assertDatabaseHas('empty_legs', ['id' => $eligible->id]);

        $blocked = $this->leg();
        $bookingId = $this->createCancelledBooking($blocked);
        app(EmptyLegService::class)->transition($blocked->provider_id, $blocked->id, EmptyLegPublicationStatus::Cancelled, 'Synthetic cancellation');
        $this->markPublicationEventsProcessed($blocked->publication->id);
        app(EmptyLegService::class)->archive($blocked->provider_id, $blocked->id);
        $this->withToken(TokenApi::issue($blocked->provider->user));

        $this->getJson('/api/v1/operator/empty-legs/'.$blocked->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.blocked_actions.force_delete', 'El Empty Leg conserva reservaciones históricas; se debe preservar el historial del cliente.');
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId]);
    }

    public function test_outbox_delivery_automatically_unlocks_eligible_archived_deletion(): void
    {
        config()->set('empty_legs.notifications_enabled', true);
        config()->set('empty_legs.email_enabled', false);
        config()->set('empty_legs.push_enabled', false);
        $leg = $this->leg();
        app(EmptyLegService::class)->transition(
            $leg->provider_id, $leg->id, EmptyLegPublicationStatus::Cancelled, 'Synthetic cancellation for outbox test',
        );
        app(EmptyLegService::class)->archive($leg->provider_id, $leg->id);
        $this->withToken(TokenApi::issue($leg->provider->user));

        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.blocked_actions.force_delete', 'El Empty Leg tiene eventos operativos pendientes; espera a que se procesen antes de eliminarlo.');

        $eventId = DB::table('empty_leg_event_outbox')->where('aggregate_type', 'publication')
            ->where('aggregate_id', $leg->publication->id)->value('id');
        $this->assertNotNull($eventId);
        $this->artisan('skygroup:process-empty-leg-notifications', ['--event-id' => $eventId])->assertSuccessful();

        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonMissingPath('empty_leg.publication.blocked_actions.force_delete')
            ->assertJsonFragment(['force_delete']);
        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id.'/permanent', ['confirmation' => 'ELIMINAR'])
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertDatabaseMissing('empty_legs', ['id' => $leg->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'empty_leg.permanently_deleted',
            'entity_id' => (string) $leg->id,
            'result' => 'success',
        ]);
    }

    public function test_pending_outbox_and_operational_records_block_permanent_delete(): void
    {
        $leg = $this->leg();
        DB::table('empty_leg_event_outbox')->insert([
            'event_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'event_type' => 'empty_legs.publication.pending_test',
            'aggregate_type' => 'publication',
            'aggregate_id' => $leg->publication->id,
            'idempotency_key' => 'hard-delete-pending-'.\Illuminate\Support\Str::uuid(),
            'payload' => json_encode(['empty_leg_id' => $leg->id]),
            'status' => 'pending',
            'attempts' => 0,
            'occurred_at' => now('UTC'),
            'available_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->withToken(TokenApi::issue($leg->provider->user));
        $this->deleteJson('/api/v1/operator/empty-legs/'.$leg->id.'/permanent', ['confirmation' => 'ELIMINAR'])
            ->assertConflict()->assertJsonFragment(['message' => 'El Empty Leg tiene eventos operativos pendientes; espera a que se procesen antes de eliminarlo.']);
        $this->assertDatabaseHas('empty_legs', ['id' => $leg->id]);

        $operational = $this->leg();
        DB::table('empty_leg_operational_completions')->insert([
            'empty_leg_id' => $operational->id,
            'completed_by_user_id' => $operational->provider->user->id,
            'completion_note' => 'Synthetic completion history',
            'completed_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->withToken(TokenApi::issue($operational->provider->user));
        $this->deleteJson('/api/v1/operator/empty-legs/'.$operational->id.'/permanent', ['confirmation' => 'ELIMINAR'])
            ->assertConflict()->assertJsonFragment(['message' => 'El Empty Leg conserva una finalización operativa; se debe preservar su historial.']);
        $this->assertDatabaseHas('empty_leg_operational_completions', ['empty_leg_id' => $operational->id]);
        $this->assertDatabaseHas('empty_legs', ['id' => $operational->id]);
    }

    private function createCancelledBooking(EmptyLeg $leg): int
    {
        return DB::table('empty_leg_bookings')->insertGetId([
            'folio' => (string) \Illuminate\Support\Str::uuid(),
            'publication_id' => $leg->publication->id,
            'client_id' => $this->client()->id,
            'quantity' => 1,
            'status' => 'cancelled',
            'unit_price_minor' => 245000,
            'currency' => 'MXN',
            'total_minor' => 245000,
            'deposit_percent' => 50,
            'deposit_minor' => 122500,
            'balance_minor' => 122500,
            'expires_at' => now('UTC')->subMinute(),
            'financial_status' => 'unpaid',
            'paid_minor' => 0,
            'refunded_minor' => 0,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    private function createFailedPaymentAttempt(int $bookingId): int
    {
        $uuid = (string) \Illuminate\Support\Str::uuid();

        return DB::table('empty_leg_payment_attempts')->insertGetId([
            'uuid' => $uuid,
            'booking_id' => $bookingId,
            'purpose' => 'deposit',
            'status' => 'failed',
            'currency' => 'MXN',
            'amount_requested_minor' => 122500,
            'amount_received_minor' => 0,
            'idempotency_key_hash' => hash('sha256', $uuid.'-key'),
            'request_fingerprint' => hash('sha256', $uuid.'-fingerprint'),
            'stripe_idempotency_key' => 'hard-delete-test-'.$uuid,
            'livemode' => false,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    private function markPublicationEventsProcessed(int $publicationId): void
    {
        DB::table('empty_leg_event_outbox')->where('aggregate_type', 'publication')
            ->where('aggregate_id', $publicationId)
            ->update(['status' => 'processed', 'processed_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }
}
