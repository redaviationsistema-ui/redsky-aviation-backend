<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Jobs\EmptyLegs\GenerateEligibleEmptyLegContract;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\EmptyLegTestAccount;
use App\Modelos\ConfiguracionSistema;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractTestAuthorization;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegContractTestAuthorizationService;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use App\Servicios\EmptyLegs\EmptyLegDocuSignProfileResolver;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegContractAutomationPolicy;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\Support\FinancialPermissionTestSupport;
use Tests\TestCase;

class EmptyLegContractTestAuthorizationApiTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;
    use FinancialPermissionTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('empty_leg_contract_test_authorizations')) {
            $this->markTestSkipped('Requires the isolated PostgreSQL schema with TEST contract authorization migration.');
        }
        config(['financial_environment.environment' => 'live', 'financial_environment.empty_legs_enabled' => true,
            'financial_environment.empty_leg_contract_auto_test_allowed' => true, 'empty_legs.bookings_enabled' => true]);
        $profiles = $this->createMock(EmptyLegDocuSignProfileResolver::class);
        $profiles->method('unavailableReason')->willReturn(null);
        $this->app->instance(EmptyLegDocuSignProfileResolver::class, $profiles);
    }

    private function activeTestTemplate(?string $rendererHash = null): \App\Modelos\EmptyLegContractTemplate
    {
        $author = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $reviewer = Usuario::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $template = $registry->createDraft([
            'version' => 'contract-test-'.Str::lower(Str::random(10)),
            'design' => 'sky_group_llc_executive',
            'company_snapshot' => [
                'legal_name' => 'SKY GROUP LLC', 'identification' => 'DEMO-TEST', 'contact' => 'legal@example.test',
                'authorized_representative_user_id' => $reviewer->id,
                'signature_order' => 'representative_first',
                'authorized_representative_authority_confirmed' => true,
                'authorized_representative_authority_reference' => 'AUTHORITY-DEMO-TEST',
            ],
            'legal_sections' => [['title' => 'Test clause', 'body' => 'Contract fixture clause for a DocuSign DEMO isolated authorization test.']],
        ], (int) $author->id);
        if ($rendererHash !== null) {
            $template->forceFill(['view_sha256' => $rendererHash])->save();
        }
        $registry->submit($template, (int) $author->id);
        $registry->approve($template, (int) $reviewer->id, 'approval-demo-contract-test');
        $registry->activate($template, 'test');

        return $template->fresh();
    }

    private function syntheticBooking(): \App\Modelos\EmptyLegBooking
    {
        $provider = $this->provider();
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => Usuario::factory()->create(['role' => 'admin'])->id,
            'active' => true, 'reason' => 'Isolated TEST contract authorization feature test.',
        ]);
        [$origin, $destination] = collect([[19.43, -99.07], [20.53, -103.31]])->map(function (array $coordinates) {
            return \App\Modelos\Aeropuerto::query()->create([
                'icao' => strtoupper(Str::random(4)), 'name' => 'Synthetic test airport',
                'latitude' => $coordinates[0], 'longitude' => $coordinates[1], 'status' => 'active',
            ]);
        });
        $aircraft = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $provider->id, 'is_empty_leg_test' => true, 'capacity' => 6, 'range_km' => 4000,
            'registration' => 'XA-'.Str::upper(Str::random(8)), 'base_airport_id' => $origin->id,
            'base_airport' => $origin->icao, 'approved_at' => now(), 'status' => 'active',
        ]);
        $leg = app(EmptyLegService::class)->save((int) $provider->id, null, [
            'aircraft_id' => $aircraft->id, 'origin_airport_id' => $origin->id,
            'destination_airport_id' => $destination->id,
            'departure_at' => now('UTC')->addDay()->toISOString(),
            'arrival_at' => now('UTC')->addDay()->addHours(2)->toISOString(),
            'booking_deadline_at' => now('UTC')->addHours(20)->toISOString(),
            'offered_seats' => 3, 'price_per_seat_minor' => 245000, 'currency' => 'MXN', 'deposit_percent' => 50,
        ]);
        $published = app(EmptyLegService::class)->transition(
            (int) $provider->id, (int) $leg->id, EmptyLegPublicationStatus::Published, 'Isolated TEST contract authorization fixture',
        );
        $client = $this->client();
        EmptyLegTestAccount::query()->create([
            'user_id' => $client->id, 'authorized_by' => Usuario::factory()->create(['role' => 'admin'])->id,
            'active' => true, 'reason' => 'Synthetic test account used by the isolated contract suite.',
        ]);

        return app(\App\Servicios\EmptyLegs\EmptyLegBookingService::class)
            ->create((int) $client->id, (int) $published->id, 1)['booking'];
    }

    public function test_only_demo_synthetic_test_booking_can_receive_a_scoped_expiring_authorization(): void
    {
        $this->activeTestTemplate();
        $booking = $this->syntheticBooking();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->grantFinancialPermissions($admin, ['empty_legs.test_contracts.authorize', 'empty_legs.test_contracts.read', 'empty_legs.test_contracts.revoke']);
        $token = TokenApi::issue($admin);
        $path = '/api/v1/admin/empty-leg-bookings/'.$booking->id.'/contract-test-authorizations';

        $response = $this->withToken($token)->postJson($path, [
            'reason' => 'Isolated end-to-end signature test.',
            'expires_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('authorization.status', 'active');
        $authorizationId = (int) $response->json('authorization.id');
        self::assertTrue(app(EmptyLegContractTestAuthorizationService::class)->active($booking->fresh()));

        $this->withToken($token)->getJson('/api/v1/admin/empty-leg-bookings/'.$booking->id.'/contract-test-authorization')
            ->assertOk()->assertJsonPath('authorization.id', $authorizationId);
        $this->withToken($token)->postJson($path.'/'.$authorizationId.'/revoke', [
            'reason' => 'End isolated contract test authorization.',
        ])->assertOk()->assertJsonPath('authorization.status', 'revoked');
        self::assertFalse(app(EmptyLegContractTestAuthorizationService::class)->active($booking->fresh()));
    }

    public function test_test_booking_queue_requires_read_permission_and_returns_dynamic_non_pii_reservation_data(): void
    {
        $booking = $this->syntheticBooking();
        $booking->load('publication.emptyLeg.originAirport', 'publication.emptyLeg.destinationAirport');
        $adminWithoutPermission = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $path = '/api/v1/admin/empty-leg-contracts/test-bookings';
        $this->withToken(TokenApi::issue($adminWithoutPermission))->getJson($path)->assertForbidden();

        $reader = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->grantFinancialPermissions($reader, ['empty_legs.test_contracts.read']);
        $response = $this->withToken(TokenApi::issue($reader))->getJson($path.'?folio='.urlencode((string) $booking->folio).'&per_page=20')->assertOk()
            ->assertJsonPath('test_bookings.data.0.id', (int) $booking->id)
            ->assertJsonPath('test_bookings.data.0.folio', (string) $booking->folio)
            ->assertJsonPath('test_bookings.data.0.currency', (string) $booking->currency)
            ->assertJsonPath('test_bookings.data.0.total_minor', (int) $booking->total_minor)
            ->assertJsonStructure(['test_bookings' => ['data' => [[
                'route' => ['origin' => ['city', 'code'], 'destination' => ['city', 'code']],
                'reasons', 'eligible', 'contract_status', 'balance_minor',
            ]]]]);
        self::assertArrayNotHasKey('passengers', $response->json('test_bookings.data.0'));
    }

    public function test_authorization_requires_explicit_financial_permission_and_cannot_target_live_booking(): void
    {
        $this->activeTestTemplate();
        $booking = $this->syntheticBooking();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $path = '/api/v1/admin/empty-leg-bookings/'.$booking->id.'/contract-test-authorizations';
        $this->withToken(TokenApi::issue($admin))->postJson($path, [
            'reason' => 'Should be permission denied.', 'expires_at' => now()->addDay()->toIso8601String(),
        ])->assertForbidden();
        $this->assertDatabaseMissing('empty_leg_contract_test_authorizations', ['empty_leg_booking_id' => $booking->id]);

        $live = new \App\Modelos\EmptyLegBooking(['is_test' => false]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(EmptyLegContractTestAuthorizationService::class)->authorize(
            $live, $admin, 'Should reject LIVE booking target.', now()->addDay(), null, null,
        );
    }

    public function test_active_test_template_is_reported_without_authorizing_every_synthetic_booking(): void
    {
        $template = $this->activeTestTemplate();
        $booking = $this->syntheticBooking();

        $state = app(EmptyLegContractService::class)->state($booking);

        self::assertSame($template->version, $state['template']['version']);
        self::assertSame('active', $state['template']['status']);
        self::assertContains('test_booking_contracts_disabled', $state['reasons']);
        self::assertNotContains('approved_template_unavailable', $state['reasons']);
        self::assertFalse($state['eligible']);
        self::assertFalse($state['actions']['generate']);
    }

    public function test_test_template_visibility_is_independent_of_global_database_environment(): void
    {
        $template = $this->activeTestTemplate();
        $booking = $this->syntheticBooking();
        $state = app(EmptyLegContractService::class)->state($booking);

        self::assertSame($template->version, $state['template']['version']);
        self::assertSame('active', $state['template']['status']);
        self::assertNotContains('test_financial_scope_unverified', $state['reasons']);
        self::assertContains('test_booking_contracts_disabled', $state['reasons']);
        self::assertNotContains('approved_template_unavailable', $state['reasons']);
        self::assertFalse($state['eligible']);
        self::assertFalse($state['actions']['generate']);
    }

    public function test_a_confirmed_payment_from_another_financial_scope_cannot_unlock_contract_generation(): void
    {
        $this->activeTestTemplate();
        $booking = $this->syntheticBooking();
        $booking->passengers()->create(['position' => 1, 'full_name' => 'Pasajero TEST aislado']);
        $deposit = (int) $booking->deposit_minor;
        $booking->forceFill([
            'status' => 'confirmed', 'financial_status' => 'partially_paid',
            'paid_minor' => $deposit, 'balance_minor' => (int) $booking->total_minor - $deposit,
        ])->save();
        $booking->paymentAttempts()->create([
            'uuid' => (string) Str::uuid(), 'purpose' => 'deposit', 'status' => 'succeeded',
            'currency' => $booking->currency, 'amount_requested_minor' => $deposit,
            'amount_received_minor' => $deposit, 'amount_received_currency' => $booking->currency,
            'idempotency_key_hash' => hash('sha256', 'wrong-scope-test-'.$booking->id),
            'request_fingerprint' => hash('sha256', 'wrong-scope-request-'.$booking->id),
            'stripe_idempotency_key' => 'empty-leg-wrong-scope-'.Str::random(20),
            'stripe_status' => 'succeeded', 'livemode' => false, 'paid_at' => now(),
            'financial_scope' => 'live', 'stripe_mode' => 'test',
        ]);

        $state = app(EmptyLegContractService::class)->state($booking->fresh());

        self::assertContains('payment_scope_mismatch', $state['reasons']);
        self::assertContains('deposit_not_confirmed', $state['reasons']);
        self::assertFalse($state['actions']['generate']);
    }

    public function test_three_test_contract_permissions_are_assignable_through_financial_permission_management(): void
    {
        $this->activeTestTemplate();
        $booking = $this->syntheticBooking();
        $grantingAdmin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $targetAdmin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->grantFinancialPermissions($grantingAdmin, [
            'financial_permissions.read', 'financial_permissions.assign', 'financial_permissions.revoke',
        ]);
        $grantToken = TokenApi::issue($grantingAdmin);
        $targetToken = TokenApi::issue($targetAdmin);

        foreach ([
            'empty_legs.test_contracts.read',
            'empty_legs.test_contracts.authorize',
            'empty_legs.test_contracts.revoke',
        ] as $permission) {
            $this->withToken($grantToken)->postJson('/api/v1/admin/users/'.$targetAdmin->id.'/financial-permissions', [
                'permission_code' => $permission,
                'reason' => 'Grant TEST contract controls to a separate active admin.',
            ])->assertCreated()->assertJsonPath('assignment.permission.code', $permission);
        }

        $this->withToken($targetToken)->getJson('/api/v1/admin/empty-leg-contracts/test-bookings?per_page=20')
            ->assertOk()->assertJsonPath('test_bookings.data.0.id', (int) $booking->id);
        $this->withToken($targetToken)->getJson('/api/v1/admin/empty-leg-bookings/'.$booking->id.'/contract-test-authorization')
            ->assertOk()->assertJsonPath('authorization', null);
        $path = '/api/v1/admin/empty-leg-bookings/'.$booking->id.'/contract-test-authorizations';
        $authorized = $this->withToken($targetToken)->postJson($path, [
            'reason' => 'Scoped isolated contract signing verification.',
            'expires_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated();
        $authorizationId = (int) $authorized->json('authorization.id');
        $this->withToken($targetToken)->postJson($path.'/'.$authorizationId.'/revoke', [
            'reason' => 'End the isolated contract signing verification.',
        ])->assertOk()->assertJsonPath('authorization.status', 'revoked');
    }

    public function test_authorized_demo_booking_generates_a_test_template_pdf_without_becoming_commercially_valid(): void
    {
        $artifacts = glob(resource_path('views/pdf/empty_leg_contract_artifacts/sky_group_executive/*.blade.php')) ?: [];
        self::assertNotEmpty($artifacts, 'The approved renderer artifact is missing from this checkout.');
        $artifactHash = hash_file('sha256', $artifacts[0]);
        self::assertIsString($artifactHash);
        $template = $this->activeTestTemplate($artifactHash);
        self::assertTrue(app(EmptyLegContractTemplateRegistry::class)->integrityValid($template));
        self::assertSame($template->view_sha256, hash_file('sha256', $artifacts[0]));
        self::assertSame(
            'pdf.empty_leg_contract_artifacts.sky_group_executive.'.$artifactHash,
            app(EmptyLegContractTemplateRegistry::class)->viewNameFor($template),
        );
        $booking = $this->syntheticBooking();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->grantFinancialPermissions($admin, ['empty_legs.test_contracts.authorize']);
        $authorization = app(EmptyLegContractTestAuthorizationService::class)->authorize(
            $booking, $admin, 'Isolated generation test only.', now()->addDay(), '127.0.0.1', 'phpunit',
        );

        $booking->passengers()->create(['position' => 1, 'full_name' => 'Pasajero TEST aislado']);
        $deposit = (int) $booking->deposit_minor;
        $booking->forceFill([
            'status' => 'confirmed', 'financial_status' => 'partially_paid',
            'paid_minor' => $deposit, 'balance_minor' => (int) $booking->total_minor - $deposit,
        ])->save();
        $booking->paymentAttempts()->create([
            'uuid' => (string) Str::uuid(), 'purpose' => 'deposit', 'status' => 'succeeded',
            'currency' => $booking->currency, 'amount_requested_minor' => $deposit,
            'amount_received_minor' => $deposit, 'amount_received_currency' => $booking->currency,
            'idempotency_key_hash' => hash('sha256', 'isolated-test-contract-'.$booking->id),
            'request_fingerprint' => hash('sha256', 'isolated-test-contract-request-'.$booking->id),
            'stripe_idempotency_key' => 'empty-leg-isolated-test-'.Str::random(20),
            'stripe_status' => 'succeeded', 'livemode' => false, 'paid_at' => now(),
            'financial_scope' => 'test', 'stripe_mode' => 'test',
        ]);
        Storage::fake('charter_private');

        $contracts = app(EmptyLegContractService::class);
        $state = $contracts->state($booking->fresh());
        self::assertTrue($state['eligible'], json_encode($state));
        self::assertSame($authorization->template_version, $state['template']['version']);
        self::assertTrue($state['synthetic']);
        self::assertFalse($state['commercially_valid']);

        $result = $contracts->requestGeneration((int) $booking->id, (int) $booking->client_id, (int) $admin->id, 'isolated-test-contract-generation-'.$booking->id);
        self::assertSame(201, $result['status_code']);
        self::assertTrue($result['state']['document_available']);
        self::assertSame($authorization->template_version, $result['state']['contract']['template_version']);
        self::assertTrue($result['state']['contract']['synthetic']);
        self::assertFalse($result['state']['contract']['commercially_valid']);

        $download = $this->withToken(TokenApi::issue(Usuario::query()->findOrFail($booking->client_id)))
            ->get('/api/v1/client/empty-leg-bookings/'.$booking->id.'/contract/pdf');
        $download->assertOk()->assertHeader('content-type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $download->streamedContent());
    }

    public function test_automatic_test_policy_generates_distinct_contracts_for_multiple_bookings_without_individual_authorizations(): void
    {
        $template = $this->activeTestTemplate();
        ConfiguracionSistema::query()->updateOrCreate(
            ['key' => 'empty_legs.contract_automation.test'],
            ['group' => 'empty_legs_contracts', 'value' => true],
        );
        $this->assertTrue(app(EmptyLegContractAutomationPolicy::class)->enabled('test'));
        Storage::fake('charter_private');
        $bookings = [$this->syntheticBooking(), $this->syntheticBooking()];

        foreach ($bookings as $booking) {
            $booking->passengers()->create(['position' => 1, 'full_name' => 'Pasajero TEST aislado']);
            $deposit = (int) $booking->deposit_minor;
            $booking->forceFill([
                'status' => 'confirmed', 'financial_status' => 'partially_paid',
                'paid_minor' => $deposit, 'balance_minor' => (int) $booking->total_minor - $deposit,
            ])->save();
            $booking->paymentAttempts()->create([
                'uuid' => (string) Str::uuid(), 'purpose' => 'deposit', 'status' => 'succeeded',
                'currency' => $booking->currency, 'amount_requested_minor' => $deposit,
                'amount_received_minor' => $deposit, 'amount_received_currency' => $booking->currency,
                'idempotency_key_hash' => hash('sha256', 'auto-test-contract-'.$booking->id),
                'request_fingerprint' => hash('sha256', 'auto-test-contract-request-'.$booking->id),
                'stripe_idempotency_key' => 'empty-leg-auto-test-'.Str::random(20),
                'stripe_status' => 'succeeded', 'livemode' => false, 'paid_at' => now(),
                'financial_scope' => 'test', 'stripe_mode' => 'test',
            ]);
        }
        Queue::fake();
        Artisan::call('skygroup:process-empty-leg-auto-contracts', ['--execute' => true, '--limit' => 10]);
        self::assertStringContainsString('2 eligible synthetic TEST booking(s) found', Artisan::output());
        Queue::assertPushed(GenerateEligibleEmptyLegContract::class, 2);
        foreach ($bookings as $booking) {
            (new GenerateEligibleEmptyLegContract(
                (int) $booking->id,
                'backfill:'.$booking->id.':'.$template->version,
            ))->handle(app(EmptyLegContractAutomationPolicy::class), app(EmptyLegContractService::class));
        }

        $contracts = EmptyLegContract::query()->whereIn('empty_leg_booking_id', array_map(fn ($booking) => $booking->id, $bookings))->get();
        self::assertCount(2, $contracts);
        self::assertCount(2, $contracts->pluck('empty_leg_booking_id')->unique());
        self::assertSame([$template->version], $contracts->pluck('template_version')->unique()->values()->all());
        self::assertSame(0, DB::table('empty_leg_contract_test_authorizations')
            ->whereIn('empty_leg_booking_id', array_map(fn ($booking) => $booking->id, $bookings))->count());
        foreach ($bookings as $booking) {
            $state = app(EmptyLegContractService::class)->state($booking->fresh());
            self::assertTrue($state['document_available'], json_encode($state));
            self::assertTrue($state['synthetic']);
            self::assertFalse($state['commercially_valid']);
        }

        $exceptionBooking = $this->syntheticBooking();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        EmptyLegContractTestAuthorization::query()->create([
            'empty_leg_booking_id' => $exceptionBooking->id, 'authorized_by_user_id' => $admin->id,
            'template_version' => $template->version, 'status' => 'revoked',
            'reason' => 'Synthetic exception used to verify administrator revocation remains effective.',
            'authorized_at' => now()->subMinute(), 'expires_at' => now()->addDay(),
            'revoked_by_user_id' => $admin->id, 'revoked_at' => now(),
            'revoked_reason' => 'Synthetic exception revoked in isolated test.',
        ]);
        self::assertFalse(app(EmptyLegContractService::class)->allowsRealContract($exceptionBooking));
        self::assertContains('test_contract_exception_revoked', app(EmptyLegContractService::class)->state($exceptionBooking)['reasons']);
    }

    public function test_automation_policy_is_admin_permission_gated_audited_and_keeps_live_closed(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->grantFinancialPermissions($admin, ['financial_permissions.read', 'financial_permissions.assign']);
        $token = TokenApi::issue($admin);
        $path = '/api/v1/admin/empty-leg-contracts/automation-policy';

        $this->withToken($token)->getJson($path)->assertOk()
            ->assertJsonPath('automation_policy.test.enabled', false)
            ->assertJsonPath('automation_policy.live.enabled', false);
        $this->withToken($token)->putJson($path, [
            'test' => true, 'live' => false, 'reason' => 'Enable isolated TEST automation after DEMO verification.',
        ])->assertOk()->assertJsonPath('automation_policy.test.enabled', true);
        $this->withToken($token)->putJson($path, [
            'test' => true, 'live' => true, 'reason' => 'Attempt to enable LIVE during TEST validation.',
        ])->assertStatus(409)->assertJsonFragment(['live_contract_automation_requires_deployment_gate']);

        self::assertSame(1, DB::table('audit_logs')->where('action', 'empty_leg_contract_automation_policy_updated')->count());
        self::assertFalse((bool) ConfiguracionSistema::query()->where('key', 'empty_legs.contract_automation.live')->first()?->value);
    }

    public function test_test_automation_requires_the_deployment_gate_even_when_admin_requests_it(): void
    {
        config(['financial_environment.empty_leg_contract_auto_test_allowed' => false]);
        ConfiguracionSistema::query()->updateOrCreate(
            ['key' => 'empty_legs.contract_automation.test'],
            ['group' => 'empty_legs_contracts', 'value' => true],
        );

        self::assertFalse(app(EmptyLegContractAutomationPolicy::class)->enabled('test'));
        self::assertFalse(app(EmptyLegContractAutomationPolicy::class)->status()['test']['deployment_gate']);
    }
}
