<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\ContratoReserva;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class CharterManualPaymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['charter_payments.payment_writes_enabled' => true]);
        Storage::fake('charter_private');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_financial_capabilities_expose_only_the_authenticated_users_boolean_permission(): void
    {
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);

        $allowed = $this->withToken(TokenApi::issue($admin, 'charter-capability-allowed'))
            ->getJson('/api/v1/admin/charter-financial-capabilities')->assertOk()
            ->assertJsonPath('charter_manual_payments.can_confirm', true)
            ->assertJsonPath('charter_manual_payments.can_view_evidence', true);
        $allowed->assertJsonMissingPath('charter_manual_payments.user_ids');

        $otherAdmin = $this->admin();
        $this->withToken(TokenApi::issue($otherAdmin, 'charter-capability-no-financial'))
            ->getJson('/api/v1/admin/charter-financial-capabilities')->assertOk()
            ->assertJsonPath('charter_manual_payments.can_confirm', false)
            ->assertJsonPath('charter_manual_payments.can_view_evidence', false);
    }

    public function test_closed_write_switch_hides_manual_confirmation_and_blocks_receipt_creation(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id], 'charter_payments.payment_writes_enabled' => false]);
        $token = TokenApi::issue($admin, 'charter-manual-switch-off');

        $this->withToken($token)->getJson('/api/v1/admin/charter-financial-capabilities')
            ->assertOk()
            ->assertJsonPath('charter_manual_payments.can_confirm', false)
            ->assertJsonPath('charter_finance.can_register_manual_payment', false)
            ->assertJsonPath('charter_finance.can_create_payment', false);

        $this->withToken($token)->withHeader('Idempotency-Key', 'switch-off-123')
            ->postJson('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload())
            ->assertStatus(423)
            ->assertJsonPath('code', 'PAYMENT_WRITES_DISABLED');
        $this->assertSame(0, \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ctx['reservation']->id)->count());
        $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
    }

    public function test_financial_admin_can_read_authoritative_manual_payment_authorization_without_mutating_state(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $statusBefore = $ctx['reservation']->fresh()->status;

        $this->withToken(TokenApi::issue($admin, 'charter-payment-authorization'))
            ->getJson('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payment-authorization')
            ->assertOk()->assertJsonPath('reservation_id', $ctx['reservation']->id)
            ->assertJsonStructure(['authorization' => ['authorized', 'can_pay', 'blocking_reasons', 'reservation_status']]);

        $this->assertSame($statusBefore, $ctx['reservation']->fresh()->status);
    }

    public function test_explicitly_permitted_admin_confirms_manual_payment_with_private_evidence(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('blockAircraftForPaidReservation')->once()->andReturn(Mockery::mock(AircraftAvailabilityBlock::class));
        $this->app->instance(AircraftAvailabilityService::class, $availability);

        $token = TokenApi::issue($admin, 'charter-manual');
        $response = $this->withToken($token)->withHeader('Idempotency-Key', 'manual-success-123')
            ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload());

        $response->assertCreated()->assertJsonPath('outcome', 'confirmed')
            ->assertJsonPath('financially_covered', true)
            ->assertJsonPath('confirmation_basis', 'admin_evidence_not_bank_verified')
            ->assertJsonPath('receipt.reference_last4', 'TEST')
            ->assertJsonMissingPath('receipt.reference');
        $this->assertSame('paid', $ctx['reservation']->fresh()->status);
        $this->assertSame('paid', Pago::query()->where('reservation_id', $ctx['reservation']->id)->sole()->status);
        $this->assertDatabaseHas('audit_logs', ['admin_user_id' => $admin->id, 'action' => 'charter_manual_payment_confirmed']);
        $this->assertCount(1, Storage::disk('charter_private')->allFiles('charter/manual-payment-evidence'));
        $evidenceUrl = $response->json('receipt.evidence_url');
        $this->withToken($token)->get($evidenceUrl)->assertOk();
        config(['charter_payments.financial_admin_user_ids' => []]);
        $this->withToken($token)->get($evidenceUrl)->assertForbidden();
    }

    public function test_admin_without_explicit_financial_permission_is_rejected(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => []]);
        $this->withToken(TokenApi::issue($admin, 'charter-no-financial-permission'))
            ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload())
            ->assertForbidden();
        $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
    }

    public function test_client_cannot_access_manual_confirmation_endpoint(): void
    {
        $ctx = $this->context();
        config(['charter_payments.financial_admin_user_ids' => [$ctx['client']->id]]);
        $this->withToken(TokenApi::issue($ctx['client'], 'charter-client-blocked'))
            ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload())
            ->assertForbidden();
        $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
    }

    public function test_generic_admin_updates_cannot_set_paid_or_operationally_confirmed_reservation(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        $token = TokenApi::issue($admin, 'charter-generic-blocked');
        $this->withToken($token)->patchJson('/api/v1/admin/reservations/'.$ctx['reservation']->id, ['payment_status' => 'paid'])->assertStatus(422);
        $this->withToken($token)->patchJson('/api/v1/admin/reservations/'.$ctx['reservation']->id, ['status' => 'confirmed'])->assertStatus(422);
        $this->withToken($token)->putJson('/api/v1/admin/requests/'.$ctx['flight']->id.'/workflow', ['workflow_status' => 'payment_confirmed'])->assertStatus(422);
        $this->withToken($token)->patchJson('/api/v1/admin/reservations/'.$ctx['reservation']->id, ['payment_status' => 'pending'])->assertOk();
        $this->assertSame('pending_payment', $ctx['reservation']->fresh()->status);
        $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->where('status', 'paid')->count());
    }

    public function test_missing_evidence_keeps_receipt_for_review_without_covering_obligation(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $payload = $this->payload();
        unset($payload['evidence']);
        $response = $this->withToken(TokenApi::issue($admin, 'charter-missing-evidence'))->withHeader('Idempotency-Key', 'manual-missing-123')
            ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $payload);
        $response->assertStatus(202)->assertJsonPath('outcome', 'review_required')
            ->assertJsonPath('financially_covered', false)
            ->assertJsonPath('exception', 'charter_manual_receipt_evidence_missing');
        $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
        $this->assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ctx['reservation']->id, 'status' => 'open']);
    }

    public function test_exact_idempotent_replay_returns_same_receipt_and_does_not_duplicate_payment(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('blockAircraftForPaidReservation')->once()->andReturn(Mockery::mock(AircraftAvailabilityBlock::class));
        $this->app->instance(AircraftAvailabilityService::class, $availability);
        $token = TokenApi::issue($admin, 'charter-idempotent');
        $key = 'manual-receipt-key-123';
        $payload = $this->payload();
        $first = $this->withToken($token)->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $payload, ['Idempotency-Key' => $key])->assertCreated();
        $second = $this->withToken($token)->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $payload, ['Idempotency-Key' => $key])->assertOk();
        $this->assertSame($first->json('receipt.id'), $second->json('receipt.id'));
        $this->assertTrue($second->json('idempotent_replay'));
        $this->assertSame(1, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
    }

    public function test_active_stripe_operation_preserves_manual_receipt_for_review(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        Pago::query()->create(['user_id' => $ctx['client']->id, 'reservation_id' => $ctx['reservation']->id,
            'flight_request_id' => $ctx['flight']->id, 'payment_type' => 'reservation', 'amount' => '15990.00',
            'currency' => 'USD', 'provider' => 'stripe', 'status' => 'pending']);
        CharterPaymentOperation::query()->create(['reservation_id' => $ctx['reservation']->id, 'flight_request_id' => $ctx['flight']->id,
            'user_id' => $ctx['client']->id, 'obligation_fingerprint' => hash('sha256', 'manual-active'.$ctx['reservation']->id),
            'channel' => 'checkout', 'state' => 'uncertain', 'generation' => 1, 'stripe_idempotency_key' => 'manual-active-'.$ctx['reservation']->id,
            'amount_minor' => 1599000, 'currency' => 'USD', 'request_payload' => []]);
        $response = $this->withToken(TokenApi::issue($admin, 'charter-active-stripe'))->withHeader('Idempotency-Key', 'manual-active-123')
            ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload());
        $response->assertStatus(202)->assertJsonPath('exception', 'charter_manual_stripe_operation_active');
        $this->assertSame(1, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
        $this->assertSame('pending_payment', $ctx['reservation']->fresh()->status);
    }

    public function test_partial_excess_wrong_currency_and_unauthorized_method_are_never_confirmed(): void
    {
        $cases = [
            ['amount_received' => '100.00', 'exception' => 'charter_manual_amount_mismatch'],
            ['amount_received' => '15991.00', 'exception' => 'charter_manual_amount_mismatch'],
            ['currency' => 'MXN', 'exception' => 'charter_manual_currency_mismatch'],
            ['method' => 'crypto_wallet', 'exception' => 'charter_manual_method_not_allowed'],
        ];
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        foreach ($cases as $index => $case) {
            $ctx = $this->context();
            $payload = array_replace($this->payload(), array_diff_key($case, ['exception' => true]));
            $response = $this->withToken(TokenApi::issue($admin, 'charter-invalid-'.$index))
                ->withHeader('Idempotency-Key', 'manual-invalid-'.$index.'-123')
                ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $payload);
            $response->assertStatus(202)->assertJsonPath('outcome', 'review_required')->assertJsonPath('financially_covered', false);
            $this->assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ctx['reservation']->id, 'code' => $case['exception'], 'status' => 'open']);
            $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
        }
    }

    public function test_zero_and_negative_received_amounts_are_rejected_without_a_receipt(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        foreach (['0.00', '-1.00'] as $index => $amount) {
            $payload = $this->payload();
            $payload['amount_received'] = $amount;
            $this->withToken(TokenApi::issue($admin, 'charter-nonpositive-'.$index))
                ->withHeader('Idempotency-Key', 'manual-nonpositive-'.$index.'-123')
                ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $payload)
                ->assertStatus(422);
        }
        $this->assertSame(0, \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $ctx['reservation']->id)->count());
        $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
    }

    public function test_missing_reference_contract_mismatch_and_terminal_reservation_are_reviewed(): void
    {
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        foreach (['reference', 'contract', 'snapshot', 'cancelled', 'expired_request'] as $case) {
            $ctx = $this->context();
            $expected = match ($case) {
                'reference' => 'charter_manual_reference_missing',
                'contract' => 'charter_manual_contract_not_completed',
                'snapshot' => 'charter_manual_commercial_snapshot_invalid',
                default => 'charter_manual_payment_after_cancellation',
            };
            $payload = $this->payload();
            if ($case === 'reference') $payload['reference'] = '';
            if ($case === 'contract') $ctx['reservation']->contract->update(['docusign_status' => 'sent', 'completed_at' => null]);
            if ($case === 'snapshot') $ctx['reservation']->update(['commercial_snapshot_hash' => str_repeat('0', 64)]);
            if ($case === 'cancelled') $ctx['reservation']->update(['status' => 'cancelled']);
            if ($case === 'expired_request') $ctx['flight']->update(['status' => 'expired']);
            $response = $this->withToken(TokenApi::issue($admin, 'charter-review-'.$case))
                ->withHeader('Idempotency-Key', 'manual-review-'.$case.'-123')
                ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $payload);
            $response->assertStatus(202)->assertJsonPath('outcome', 'review_required');
            $this->assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ctx['reservation']->id, 'code' => $expected, 'status' => 'open']);
            $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->where('status', 'paid')->count());
        }
    }

    public function test_duplicate_reference_across_reservations_is_preserved_as_an_exception(): void
    {
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('blockAircraftForPaidReservation')->once()->andReturn(Mockery::mock(AircraftAvailabilityBlock::class));
        $this->app->instance(AircraftAvailabilityService::class, $availability);
        $first = $this->context();
        $firstPayload = $this->payload();
        $this->withToken(TokenApi::issue($admin, 'charter-ref-first'))->withHeader('Idempotency-Key', 'manual-ref-first-123')
            ->post('/api/v1/admin/reservations/'.$first['reservation']->id.'/manual-payments', $firstPayload)->assertCreated();
        $second = $this->context();
        $secondPayload = $this->payload();
        $secondPayload['evidence'] = UploadedFile::fake()->createWithContent('different.pdf', "%PDF-1.4\ndifferent content\n");
        $response = $this->withToken(TokenApi::issue($admin, 'charter-ref-second'))->withHeader('Idempotency-Key', 'manual-ref-second-123')
            ->post('/api/v1/admin/reservations/'.$second['reservation']->id.'/manual-payments', $secondPayload);
        $response->assertStatus(202)->assertJsonPath('exception', 'charter_manual_reference_duplicate');
        $this->assertSame(1, Pago::query()->where('reservation_id', $first['reservation']->id)->where('status', 'paid')->count());
        $this->assertSame(0, Pago::query()->where('reservation_id', $second['reservation']->id)->count());
    }

    public function test_payment_already_paid_through_stripe_or_manually_cannot_be_confirmed_again(): void
    {
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        foreach (['stripe', 'manual'] as $provider) {
            $ctx = $this->context();
            Pago::query()->create(['user_id' => $ctx['client']->id, 'reservation_id' => $ctx['reservation']->id,
                'flight_request_id' => $ctx['flight']->id, 'payment_type' => 'reservation', 'amount' => '15990.00',
                'currency' => 'USD', 'provider' => $provider, 'status' => 'paid', 'paid_at' => now(),
                'stripe_payment_intent_id' => $provider === 'stripe' ? 'pi-already-paid-'.$ctx['reservation']->id : null,
                'transaction_reference' => $provider === 'manual' ? 'manual-prior-reference' : null]);
            $response = $this->withToken(TokenApi::issue($admin, 'charter-prior-'.$provider))
                ->withHeader('Idempotency-Key', 'manual-prior-'.$provider.'-123')
                ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload());
            $response->assertStatus(202)->assertJsonPath('outcome', 'review_required');
            $this->assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ctx['reservation']->id, 'code' => 'charter_manual_obligation_already_paid', 'status' => 'open']);
            $this->assertSame(1, Pago::query()->where('reservation_id', $ctx['reservation']->id)->where('status', 'paid')->count());
        }
    }

    public function test_storage_failure_never_creates_a_paid_payment(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $unusableRoot = sys_get_temp_dir().'/charter-private-root-file-'.bin2hex(random_bytes(6));
        file_put_contents($unusableRoot, 'not a directory');
        config(['filesystems.disks.charter_private.root' => $unusableRoot]);
        Storage::forgetDisk('charter_private');
        try {
            $this->withToken(TokenApi::issue($admin, 'charter-storage-failure'))->withHeader('Idempotency-Key', 'manual-storage-123')
                ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload())
                ->assertStatus(503)->assertJsonPath('code', 'evidence_storage_failed');
            $this->assertSame(0, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
        } finally {
            @unlink($unusableRoot);
        }
    }

    public function test_availability_conflict_keeps_received_payment_paid_but_does_not_confirm_flight(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('blockAircraftForPaidReservation')->once()->andThrow(new \RuntimeException('Aircraft conflict'));
        $this->app->instance(AircraftAvailabilityService::class, $availability);
        $response = $this->withToken(TokenApi::issue($admin, 'charter-availability-review'))->withHeader('Idempotency-Key', 'manual-aircraft-123')
            ->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload());
        $response->assertCreated()->assertJsonPath('outcome', 'confirmed')->assertJsonPath('financially_covered', true)
            ->assertJsonPath('exception', 'aircraft_availability_conflict_after_manual_payment');
        $this->assertSame('paid', Pago::query()->where('reservation_id', $ctx['reservation']->id)->sole()->status);
        $this->assertSame('payment_review_required', $ctx['reservation']->fresh()->status);
        $this->assertSame('payment_review_required', $ctx['flight']->fresh()->status);
        $this->assertNotSame('flight_confirmed', $ctx['flight']->fresh()->workflow_status);
    }

    public function test_contradictory_reuse_of_idempotency_key_is_blocked_and_audited(): void
    {
        $ctx = $this->context();
        $admin = $this->admin();
        config(['charter_payments.financial_admin_user_ids' => [$admin->id]]);
        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('blockAircraftForPaidReservation')->once()->andReturn(Mockery::mock(AircraftAvailabilityBlock::class));
        $this->app->instance(AircraftAvailabilityService::class, $availability);
        $token = TokenApi::issue($admin, 'charter-idempotency-conflict');
        $key = 'manual-key-conflict-123';
        $this->withToken($token)->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $this->payload(), ['Idempotency-Key' => $key])->assertCreated();
        $contradictory = $this->payload();
        $contradictory['amount_received'] = '15991.00';
        $response = $this->withToken($token)->post('/api/v1/admin/reservations/'.$ctx['reservation']->id.'/manual-payments', $contradictory, ['Idempotency-Key' => $key]);
        $response->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED')->assertJsonPath('outcome', 'review_required');
        $this->assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $ctx['reservation']->id, 'code' => 'charter_manual_idempotency_payload_conflict', 'status' => 'open']);
        $this->assertSame(1, Pago::query()->where('reservation_id', $ctx['reservation']->id)->count());
    }

    private function payload(): array
    {
        return ['method' => 'bank_transfer', 'institution' => 'Banco Test', 'reference' => 'TRX-UNIQUE-TEST',
            'amount_received' => '15990.00', 'currency' => 'USD', 'received_at' => now()->toIso8601String(),
            'evidence' => UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\nmanual receipt\n"), 'notes' => 'Prueba aislada'];
    }

    private function admin(): Usuario
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->syncRoles(['admin'], 'admin');
        return $admin;
    }

    private function context(): array
    {
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $providerUser = Usuario::factory()->create(['role' => Usuario::ROLE_PROVIDER, 'status' => 'active']);
        $provider = Proveedor::query()->create(['user_id' => $providerUser->id, 'company_name' => 'Manual payment test', 'commercial_name' => 'Manual payment test', 'approval_status' => 'approved']);
        $aircraft = Aeronave::query()->create(['provider_id' => $provider->id, 'model' => 'Citation', 'registration' => 'XA-'.strtoupper(substr(uniqid(), -7)),
            'capacity' => 6, 'base_airport' => 'MMMX', 'range_km' => 2500, 'speed_kmh' => 700, 'hourly_rate' => 5000, 'status' => 'active', 'currency' => 'USD']);
        $flight = SolicitudVuelo::query()->create(['client_id' => $client->id, 'origin' => 'MMMX', 'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(5), 'passengers' => 2, 'trip_type' => 'one_way', 'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id, 'final_price' => 15990, 'currency' => 'USD', 'status' => 'reserved',
            'workflow_status' => 'contrato pendiente', 'payment_status' => 'pending']);
        $reservation = Reserva::query()->create(['client_id' => $client->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flight->id, 'reservation_code' => 'MANUAL-'.$flight->id, 'status' => 'pending_payment', 'total_amount' => '15990.00', 'currency' => 'USD']);
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing($reservation);
        ContratoReserva::query()->create(['reservation_id' => $reservation->id, 'contract_code' => 'CTR-MANUAL-'.$reservation->id,
            'status' => 'completed', 'docusign_status' => 'completed', 'completed_at' => now(), 'signed_at' => now(),
            'terms_snapshot' => [...$reservation->commercial_snapshot, 'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash]]);
        return compact('client', 'providerUser', 'provider', 'aircraft', 'flight', 'reservation');
    }
}
