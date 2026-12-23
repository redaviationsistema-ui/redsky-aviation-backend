<?php

namespace Tests\Feature;

use App\Modelos\Usuario;
use App\Modelos\TokenApi;
use App\Modelos\Proveedor;
use App\Modelos\Aeronave;
use App\Modelos\EmptyLegTestAccount;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Aeropuerto;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\Support\FinancialPermissionTestSupport;

/** Requires the explicitly prepared A1 schema; deliberately uses no migration trait. */
class EmptyLegTestAdministrationApiTest extends TestCase
{
    use DatabaseTransactions;
    use FinancialPermissionTestSupport;
    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('empty_leg_test_accounts') || ! Schema::hasTable('empty_leg_test_providers')) {
            $this->markTestSkipped('Apply the reviewed migration only in the authorized A1 test database first.');
        }
    }

    private function admin(int $id, bool $allowed = true): Usuario
    {
        $actor = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN]);
        config(['empty_legs.financial_admin_user_ids' => $allowed ? [(int) $actor->id] : []]);
        if ($allowed) $this->grantAllEmptyLegPermissions($actor);
        config(['empty_legs.test_payments_enabled' => true]);
        return $actor;
    }

    public function test_authorized_admin_can_list_accounts(): void
    {
        $actor = $this->admin(910001);
        $this->withToken(TokenApi::issue($actor))->getJson('/api/v1/admin/empty-legs/test-access/accounts')->assertOk();
    }

    public function test_provider_test_directory_includes_commercial_and_pending_candidates_without_test_rows_and_paginates(): void
    {
        $actor = $this->admin(910007);
        $commercial = Proveedor::factory()->create([
            'company_name' => 'A1 Directory Commercial Candidate', 'approval_status' => 'approved', 'access_enabled' => true,
        ]);
        $pending = Proveedor::factory()->create([
            'company_name' => 'A1 Directory Pending Candidate', 'approval_status' => 'pending', 'access_enabled' => false,
        ]);

        $base = '/api/v1/admin/empty-legs/test-access/providers?search=A1%20Directory&per_page=1';
        $first = $this->withToken(TokenApi::issue($actor))->getJson($base.'&page=1')->assertOk()
            ->assertJsonPath('providers.total', 2)->assertJsonPath('providers.per_page', 1)
            ->assertJsonPath('providers.data.0.provider_id', (int) $commercial->id)
            ->assertJsonPath('providers.data.0.active', null)
            ->assertJsonPath('providers.data.0.allowed_scopes.0', 'live');
        $second = $this->getJson($base.'&page=2')->assertOk()
            ->assertJsonPath('providers.data.0.provider_id', (int) $pending->id)
            ->assertJsonPath('providers.data.0.active', null)
            ->assertJsonPath('providers.data.0.allowed_scopes', []);

        self::assertSame(1, $first->json('providers.current_page'));
        self::assertSame(2, $second->json('providers.current_page'));
    }

    public function test_admin_without_explicit_allowlist_is_forbidden(): void
    {
        $actor = $this->admin(910002, false);
        $this->withToken(TokenApi::issue($actor))->getJson('/api/v1/admin/empty-legs/test-access/accounts')->assertForbidden();
    }

    public function test_client_and_provider_roles_cannot_use_test_admin_api(): void
    {
        foreach ([Usuario::ROLE_CLIENT, Usuario::ROLE_PROVIDER] as $role) {
            $actor = Usuario::factory()->create(['role' => $role]);
            $this->withToken(TokenApi::issue($actor))->getJson('/api/v1/admin/empty-legs/test-access/accounts')->assertForbidden();
        }
    }

    public function test_repeated_account_authorization_updates_one_row_and_keeps_audit_history(): void
    {
        $actor = $this->admin(910003);
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT]);
        $this->withToken(TokenApi::issue($actor))->postJson('/api/v1/admin/empty-legs/test-access/accounts', ['user_id' => $client->id, 'reason' => 'Synthetic authorization test'])->assertCreated();
        $this->postJson('/api/v1/admin/empty-legs/test-access/accounts', ['user_id' => $client->id, 'reason' => 'Repeat authorization test'])->assertCreated();

        $this->assertSame(1, EmptyLegTestAccount::query()->where('user_id', $client->id)->count());
        $this->assertSame(2, RegistroAuditoria::query()->where('module', 'empty_leg_test_access')->where('entity', 'empty_leg_test_account')->where('entity_id', $client->id)->count());
    }

    public function test_repeated_revocation_is_audited_without_deleting_authorization(): void
    {
        $actor = $this->admin(910004);
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT]);
        $this->withToken(TokenApi::issue($actor))->postJson('/api/v1/admin/empty-legs/test-access/accounts', ['user_id' => $client->id, 'reason' => 'Synthetic authorization test'])->assertCreated();
        $account = EmptyLegTestAccount::query()->where('user_id', $client->id)->firstOrFail();
        $url = '/api/v1/admin/empty-legs/test-access/accounts/'.$account->id.'/revoke';
        $this->postJson($url, ['reason' => 'Synthetic revocation test'])->assertOk();
        $this->postJson($url, ['reason' => 'Repeat revocation test'])->assertOk();

        $this->assertDatabaseHas('empty_leg_test_accounts', ['id' => $account->id, 'user_id' => $client->id, 'active' => false]);
        $this->assertSame(3, RegistroAuditoria::query()->where('module', 'empty_leg_test_access')->where('entity', 'empty_leg_test_account')->where('entity_id', $client->id)->count());
    }

    public function test_test_authorization_is_additive_for_providers_with_live_aircraft_and_publications(): void
    {
        $actor = $this->admin(910005);
        $provider = Proveedor::factory()->create();
        Aeronave::factory()->create(['provider_id' => $provider->id]);

        $this->withToken(TokenApi::issue($actor))->postJson('/api/v1/admin/empty-legs/test-access/providers', ['provider_id' => $provider->id, 'reason' => 'Synthetic provider test'])->assertCreated();
        $this->assertDatabaseHas('empty_leg_test_providers', ['provider_id' => $provider->id, 'active' => true]);
        $this->assertDatabaseHas('aircraft', ['id' => $provider->aircraft()->firstOrFail()->id, 'is_empty_leg_test' => false]);

        $providerWithLeg = Proveedor::factory()->create();
        $aircraft = Aeronave::factory()->create(['provider_id' => $providerWithLeg->id]);
        $airportSuffix = strtoupper(substr(md5((string) $providerWithLeg->id), 0, 3));
        $origin = Aeropuerto::query()->create(['icao' => 'T'.$airportSuffix, 'name' => 'Synthetic Origin']);
        $destination = Aeropuerto::query()->create(['icao' => 'U'.$airportSuffix, 'name' => 'Synthetic Destination']);
        DB::table('empty_legs')->insert([
            'provider_id' => $providerWithLeg->id,
            'aircraft_id' => $aircraft->id,
            'origin_airport_id' => $origin->id,
            'destination_airport_id' => $destination->id,
            'departure_at' => now()->addDay(),
            'arrival_at' => now()->addDay()->addHours(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->postJson('/api/v1/admin/empty-legs/test-access/providers', ['provider_id' => $providerWithLeg->id, 'reason' => 'Existing leg test'])->assertCreated();
        $this->assertDatabaseHas('empty_leg_test_providers', ['provider_id' => $providerWithLeg->id, 'active' => true]);
        $this->assertDatabaseHas('empty_legs', ['provider_id' => $providerWithLeg->id, 'is_test' => false]);
    }

    public function test_provider_test_access_directory_includes_commercial_and_not_yet_authorized_providers(): void
    {
        $actor = $this->admin(910007);
        $commercialProvider = Proveedor::factory()->create([
            'approval_status' => 'approved',
            'access_enabled' => true,
        ]);
        $pendingProvider = Proveedor::factory()->create(['approval_status' => 'pending']);
        $sourceAircraft = Aeronave::factory()->create([
            'provider_id' => $commercialProvider->id, 'is_empty_leg_test' => false,
            'manufacturer' => 'Gulfstream', 'model' => 'G280', 'capacity' => 8,
        ]);
        Aeronave::factory()->create([
            'provider_id' => $commercialProvider->id, 'is_empty_leg_test' => true,
            'test_source_aircraft_id' => $sourceAircraft->id, 'registration' => 'TST-G280',
            'manufacturer' => 'Gulfstream', 'model' => 'G280', 'capacity' => 8,
            'status' => 'inactive', 'approved_at' => null,
        ]);
        $token = TokenApi::issue($actor);
        $this->withToken($token)->postJson('/api/v1/admin/empty-legs/test-access/providers', [
            'provider_id' => $commercialProvider->id,
            'reason' => 'Synthetic directory test',
        ])->assertCreated();

        $directory = $this->withToken($token)->getJson('/api/v1/admin/empty-legs/test-access/providers')
            ->assertOk()
            ->assertJsonPath('providers.total', 2)
            ->assertJsonFragment([
                'id' => (int) $commercialProvider->id,
                'provider_id' => (int) $commercialProvider->id,
                'approval_status' => 'approved',
                'access_enabled' => true,
                'active' => true,
                'authorization_status' => 'active',
                'aircraft_metrics' => ['commercial' => 1, 'synthetic_test' => 1],
                'commercial_publication_count' => 0,
                'test_publication_count' => 0,
            ]);
        $providerRow = collect($directory->json('providers.data'))
            ->first(fn (array $row): bool => (int) ($row['provider_id'] ?? 0) === (int) $commercialProvider->id);
        $this->assertNotNull($providerRow, json_encode($directory->json('providers.data')));
        $this->assertSame((int) $sourceAircraft->id, (int) $providerRow['synthetic_aircraft'][0]['test_source_aircraft_id']);
        $this->assertSame((int) $sourceAircraft->id, (int) $providerRow['synthetic_aircraft'][0]['test_source_aircraft']['id']);
        $this->assertSame('G280', $providerRow['synthetic_aircraft'][0]['test_source_aircraft']['model']);
        $pendingRow = collect($directory->json('providers.data'))
            ->first(fn (array $row): bool => (int) ($row['provider_id'] ?? 0) === (int) $pendingProvider->id);
        $this->assertNotNull($pendingRow);
        $this->assertSame('pending', $pendingRow['approval_status']);
        $this->assertFalse($pendingRow['access_enabled']);
        $this->assertNull($pendingRow['active']);
        $this->assertSame('not_authorized', $pendingRow['authorization_status']);
    }

    public function test_audit_rows_record_actor_target_and_before_after_values(): void
    {
        $actor = $this->admin(910006);
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT]);
        $this->withToken(TokenApi::issue($actor))->postJson('/api/v1/admin/empty-legs/test-access/accounts', ['user_id' => $client->id, 'reason' => 'Audit values test'])->assertCreated();

        $entry = RegistroAuditoria::query()->where('module', 'empty_leg_test_access')->where('entity', 'empty_leg_test_account')->where('entity_id', $client->id)->firstOrFail();
        $this->assertSame((int) $actor->id, (int) $entry->admin_user_id);
        $this->assertSame((int) $client->id, (int) $entry->user_id);
        $this->assertSame('authorized', $entry->action);
        $this->assertSame('Audit values test', $entry->reason);
        $this->assertNull($entry->old_values);
        $this->assertSame(['active' => true, 'reason' => 'Audit values test'], $entry->new_values);
    }
}
