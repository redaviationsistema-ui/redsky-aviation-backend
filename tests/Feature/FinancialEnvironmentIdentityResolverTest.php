<?php

namespace Tests\Feature;

use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FinancialEnvironmentIdentityResolverTest extends TestCase
{
    use DatabaseTransactions;

    public function test_absent_commercial_database_names_do_not_break_identity_probe_on_an_isolated_cluster(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('financial_environment_identity')) {
            $this->markTestSkipped('Requires the isolated PostgreSQL schema with the financial identity marker migration.');
        }

        $connectionName = (string) config('database.default');
        $connectionConfig = (array) config('database.connections.'.$connectionName);
        $actual = DB::selectOne('select current_database() as db_name, current_user as db_user, host(inet_server_addr()) as server_host');
        $marker = 'isolated-demo-identity-marker-for-test';
        config([
            'financial_environment.environment' => 'demo',
            'financial_environment.demo_database_name' => $actual->db_name,
            'financial_environment.demo_database_host' => $connectionConfig['host'],
            'financial_environment.demo_database_server_address' => $actual->server_host,
            'financial_environment.demo_database_username' => $actual->db_user,
            'financial_environment.demo_isolation_marker' => $marker,
            'financial_environment.commercial_database_names' => ['commercial-postgres-on-another-render-instance'],
        ]);
        DB::table('financial_environment_identity')->updateOrInsert(
            ['singleton' => 1], ['environment' => 'demo', 'isolation_marker' => $marker, 'updated_at' => now(), 'created_at' => now()],
        );

        $result = app(FinancialEnvironmentIdentityResolver::class)->demoIdentity();

        // The disposable test role is the bootstrap PostgreSQL superuser, so the
        // resolver must correctly fail closed for that independent reason. The
        // absent remote commercial DB name must not turn into a connection error
        // or a false commercial CONNECT grant.
        self::assertContains('demo_database_user_is_privileged', $result['reasons']);
        self::assertNotContains('demo_database_unavailable_or_identity_unverifiable', $result['reasons']);
        self::assertNotContains('demo_database_user_can_connect_to_commercial_database', $result['reasons']);
    }
}
