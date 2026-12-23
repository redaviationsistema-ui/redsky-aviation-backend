<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

/** Uses the protected PostgreSQL A1 schema and never invokes migrations. */
class ProviderAircraftFinancialEnvironmentApiTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('empty_leg_test_providers') || ! Schema::hasColumn('aircraft', 'is_empty_leg_test')) {
            $this->markTestSkipped('The reviewed PostgreSQL aircraft TEST isolation schema is unavailable.');
        }
        config([
            'financial_environment.environment' => 'live',
            'empty_legs.bookings_enabled' => true,
            'empty_legs.payments_enabled' => true,
            'empty_legs.live_payments_enabled' => true,
            'empty_legs.test_payments_enabled' => true,
            'empty_legs.balance_due_days' => 30,
            'services.stripe.secret' => 'sk_live_providerscopetestonly',
            'services.stripe.publishable' => 'pk_live_providerscopetestonly',
            'services.stripe.webhook_secret' => 'whsec_live_provider_scope_test_only',
            'services.stripe.webhook_secret_mode' => 'live',
            'services.stripe.test_secret' => 'sk_test_providerscopetestonly',
            'services.stripe.test_publishable' => 'pk_test_providerscopetestonly',
            'services.stripe.test_webhook_secret' => 'whsec_test_provider_scope_test_only',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);
    }

    private function ownAircraft(bool $isTest = false): array
    {
        $provider = $this->provider();
        $user = Usuario::query()->findOrFail($provider->user_id);
        $aircraft = Aeronave::factory()->create([
            'provider_id' => $provider->id,
            'is_empty_leg_test' => $isTest,
            'capacity' => 6,
            'range_km' => 4000,
            'status' => 'active',
            'approved_at' => now(),
        ]);

        return [$provider, $user, $aircraft];
    }

    private function authorizeTestProvider(int $providerId, bool $active = true): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $providerId,
            'authorized_by' => $admin->id,
            'active' => $active,
            'reason' => 'A1 synthetic provider scope test',
        ]);
    }

    private function getFinancialEnvironment(Usuario $user, int $aircraftId)
    {
        return $this->withToken(TokenApi::issue($user))
            ->getJson('/api/v1/proveedor/aeronaves/'.$aircraftId.'/financial-environment');
    }

    public function test_live_aircraft_is_owned_and_existing_live_publication_is_unchanged(): void
    {
        $leg = $this->leg();
        $leg = app(EmptyLegService::class)->transition(
            (int) $leg->provider_id,
            (int) $leg->id,
            EmptyLegPublicationStatus::Published,
            null,
        );
        $provider = $leg->provider;
        $aircraft = $leg->aircraft;
        $user = Usuario::query()->findOrFail($provider->user_id);
        $publicationBefore = array_map(fn (string $field) => $leg->publication->getRawOriginal($field),
            ['status', 'is_test', 'published_at', 'updated_at']);

        $response = $this->getFinancialEnvironment($user, (int) $aircraft->id)
            ->assertOk()
            ->assertJsonPath('financial_environment.aircraft_id', (int) $aircraft->id)
            ->assertJsonPath('financial_environment.aircraft_scope', 'live')
            ->assertJsonPath('financial_environment.provider_authorized_scope', 'live')
            ->assertJsonPath('financial_environment.scope_compatible', true)
            ->assertJsonPath('financial_environment.stripe_mode', 'live')
            ->assertJsonPath('financial_environment.stripe.connectivity_verified', false);

        $publicationAfter = $leg->publication->fresh();
        $this->assertSame($publicationBefore, array_map(fn (string $field) => $publicationAfter->getRawOriginal($field),
            ['status', 'is_test', 'published_at', 'updated_at']));
        $this->assertSame(false, (bool) $aircraft->fresh()->is_empty_leg_test);
        self::assertArrayHasKey('publication_eligibility', $response->json('financial_environment'));
    }

    public function test_authorized_test_aircraft_returns_test_scope_and_payment_readiness(): void
    {
        [$provider, $user, $aircraft] = $this->ownAircraft(true);
        $this->authorizeTestProvider((int) $provider->id);

        $response = $this->getFinancialEnvironment($user, (int) $aircraft->id)
            ->assertOk()
            ->assertJsonPath('financial_environment.aircraft_scope', 'test')
            ->assertJsonPath('financial_environment.provider_authorized_scope', 'both')
            ->assertJsonPath('financial_environment.provider_authorized_scopes.0', 'live')
            ->assertJsonPath('financial_environment.provider_authorized_scopes.1', 'test')
            ->assertJsonPath('financial_environment.scope_compatible', true)
            ->assertJsonPath('financial_environment.stripe_mode', 'test')
            ->assertJsonPath('financial_environment.product_configuration.product', 'empty_legs');
        self::assertSame(true, $response->json('financial_environment.payments_available'), json_encode($response->json()));
        $response
            ->assertJsonPath('financial_environment.stripe.credentials_compatible', true)
            ->assertJsonPath('financial_environment.stripe.webhook_configured', true)
            ->assertJsonPath('financial_environment.stripe.connectivity_verified', false)
            ->assertJsonPath('financial_environment.unavailable_reasons', []);
    }

    public function test_test_aircraft_without_provider_authorization_is_never_returned_as_test_ready(): void
    {
        [, $user, $aircraft] = $this->ownAircraft(true);

        $this->getFinancialEnvironment($user, (int) $aircraft->id)
            ->assertOk()
            ->assertJsonPath('financial_environment.aircraft_scope', 'test')
            ->assertJsonPath('financial_environment.provider_authorized_scope', 'live')
            ->assertJsonPath('financial_environment.scope_compatible', false)
            ->assertJsonPath('financial_environment.stripe_mode', null)
            ->assertJsonPath('financial_environment.payments_available', false)
            ->assertJsonFragment(['test_provider_authorization_inactive']);
    }

    public function test_revoked_test_provider_keeps_test_aircraft_blocked_without_live_fallback(): void
    {
        [$provider, $user, $aircraft] = $this->ownAircraft(true);
        $this->authorizeTestProvider((int) $provider->id, false);

        $this->getFinancialEnvironment($user, (int) $aircraft->id)
            ->assertOk()
            ->assertJsonPath('financial_environment.aircraft_scope', 'test')
            ->assertJsonPath('financial_environment.provider_authorized_scope', 'live')
            ->assertJsonPath('financial_environment.provider_authorized_scopes', ['live'])
            ->assertJsonPath('financial_environment.scope_compatible', false)
            ->assertJsonPath('financial_environment.stripe_mode', null)
            ->assertJsonPath('financial_environment.payments_available', false)
            ->assertJsonFragment(['test_provider_authorization_inactive']);
    }

    public function test_dual_authorization_keeps_live_and_test_aircraft_financially_separate(): void
    {
        [$provider, $user, $liveAircraft] = $this->ownAircraft(false);
        $this->authorizeTestProvider((int) $provider->id);
        $testAircraft = Aeronave::factory()->create([
            'provider_id' => $provider->id, 'is_empty_leg_test' => true,
            'capacity' => 6, 'range_km' => 4000, 'status' => 'inactive', 'approved_at' => null,
        ]);

        $this->getFinancialEnvironment($user, (int) $liveAircraft->id)
            ->assertOk()->assertJsonPath('financial_environment.provider_authorized_scope', 'both')
            ->assertJsonPath('financial_environment.aircraft_scope', 'live')
            ->assertJsonPath('financial_environment.stripe_mode', 'live')
            ->assertJsonPath('financial_environment.scope_compatible', true);
        $this->getFinancialEnvironment($user, (int) $testAircraft->id)
            ->assertOk()->assertJsonPath('financial_environment.provider_authorized_scope', 'both')
            ->assertJsonPath('financial_environment.aircraft_scope', 'test')
            ->assertJsonPath('financial_environment.stripe_mode', 'test')
            ->assertJsonPath('financial_environment.scope_compatible', true);
    }

    public function test_provider_cannot_read_another_providers_aircraft_financial_environment(): void
    {
        [, $foreignUser, $foreignAircraft] = $this->ownAircraft();
        [, $requestingUser] = $this->ownAircraft();

        $this->getFinancialEnvironment($requestingUser, (int) $foreignAircraft->id)->assertNotFound();
        $this->assertNotSame($foreignUser->id, $requestingUser->id);
    }

    public function test_administrator_cannot_use_provider_aircraft_financial_environment_endpoint(): void
    {
        [, , $aircraft] = $this->ownAircraft();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);

        $this->getFinancialEnvironment($admin, (int) $aircraft->id)->assertForbidden();
    }

    public function test_test_credential_and_webhook_failures_are_reported_without_returning_secrets(): void
    {
        [$provider, $user, $aircraft] = $this->ownAircraft(true);
        $this->authorizeTestProvider((int) $provider->id);
        config([
            'services.stripe.test_secret' => 'sk_live_wrong_mode_test_only',
            'services.stripe.test_publishable' => 'pk_live_wrong_mode_testonly',
            'services.stripe.test_webhook_secret' => '',
            'services.stripe.test_webhook_secret_mode' => 'live',
        ]);

        $response = $this->getFinancialEnvironment($user, (int) $aircraft->id)
            ->assertOk()
            ->assertJsonPath('financial_environment.stripe_mode', 'test')
            ->assertJsonPath('financial_environment.payments_available', false)
            ->assertJsonPath('financial_environment.stripe.credentials_compatible', false)
            ->assertJsonPath('financial_environment.stripe.webhook_configured', false)
            ->assertJsonPath('financial_environment.stripe.connectivity_verified', false)
            ->assertJsonFragment(['stripe_test_secret_required'])
            ->assertJsonFragment(['stripe_test_publishable_key_required'])
            ->assertJsonFragment(['stripe_webhook_secret_required']);

        $response->assertDontSee('sk_live_wrong_mode_test_only')
            ->assertDontSee('pk_live_wrong_mode_testonly')
            ->assertDontSee('whsec_live_provider_scope_test_only');
    }
}
