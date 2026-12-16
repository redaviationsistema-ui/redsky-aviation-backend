<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\TokenApi;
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
}
