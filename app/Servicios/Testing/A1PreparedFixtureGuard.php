<?php

namespace App\Servicios\Testing;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use RuntimeException;

final class A1PreparedFixtureGuard
{
    public const IDENTITY = 'skygroup_a1_charter_test_fresh|skygroup_a1_test|127.0.0.1|55433|/Users/kevindj/Library/Application Support/UBERAVIONES/postgresql-a1-55433/data';
    public const LEDGER = 'ee337e3a5c1c792b54b9f3f5a9dcc7fc';
    public const SCHEMA = 'ea57c13d8922ea3db53844fefdcf0b4d';
    public const BASELINE_ROWS = '413b64fe8ca8dd0df2e8fd2d3cc9417bd710669ce69a9574d28a7a24f6a8e3a1';

    public function verify(bool $requireBaseline = true): array
    {
        $connection = config('database.connections.pgsql');
        $host = trim(explode(';', (string) ($connection['host'] ?? ''))[0]);
        if (app()->isProduction() || app()->configurationIsCached()
            || DB::getDriverName() !== 'pgsql'
            || $host !== '127.0.0.1'
            || (string) ($connection['port'] ?? '') !== '55433'
            || (string) ($connection['database'] ?? '') !== 'skygroup_a1_charter_test_fresh'
            || (string) ($connection['username'] ?? '') !== 'skygroup_a1_test'
            || filled($connection['url'] ?? null) || filled(env('DATABASE_URL')) || filled(env('DB_URL'))) {
            throw new RuntimeException('A1 fixture guard rejected the configured PostgreSQL target.');
        }

        $actualIdentity = DB::selectOne("select current_database()||'|'||current_user||'|'||host(inet_server_addr())||'|'||inet_server_port()||'|'||current_setting('data_directory') as identity")->identity;
        if (! hash_equals(self::IDENTITY, (string) $actualIdentity)) {
            throw new RuntimeException('A1 fixture guard rejected the connected PostgreSQL identity.');
        }
        $ledger = (string) DB::selectOne("select md5(coalesce(string_agg(migration||':'||batch::text,',' order by migration),'')) as fingerprint from migrations")->fingerprint;
        if (! hash_equals(self::LEDGER, $ledger)) {
            throw new RuntimeException('A1 fixture guard rejected the migration ledger.');
        }
        $schema = (string) DB::selectOne("select md5((select coalesce(string_agg(table_name||'.'||column_name||':'||data_type,',' order by table_name,column_name),'') from information_schema.columns where table_schema='public') || (select coalesce(string_agg(indexname||':'||indexdef,',' order by indexname),'') from pg_indexes where schemaname='public') || (select coalesce(string_agg(conname||':'||pg_get_constraintdef(oid),',' order by conname),'') from pg_constraint where connamespace=current_schema()::regnamespace) || (select coalesce(string_agg(tgname||':'||tgenabled::text,',' order by tgname),'') from pg_trigger where not tgisinternal)) as fingerprint")->fingerprint;
        if (! hash_equals(self::SCHEMA, $schema)) {
            throw new RuntimeException('A1 fixture guard rejected the prepared schema fingerprint.');
        }
        $rows = $this->rowsFingerprint();
        if ($requireBaseline && ! hash_equals(self::BASELINE_ROWS, $rows)) {
            throw new RuntimeException('A1 fixture guard rejected the data fingerprint; expected the authorized clean baseline.');
        }

        return ['identity' => (string) $actualIdentity, 'ledger' => $ledger, 'schema' => $schema, 'rows' => $rows];
    }

    public function rowsFingerprint(): string
    {
        $process = new Process(['pg_dump', '-h', '127.0.0.1', '-p', '55433', '-U', 'skygroup_a1_test', '-d', 'skygroup_a1_charter_test_fresh', '--data-only', '--no-owner', '--no-privileges']);
        $process->setTimeout(60);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not calculate the A1 PostgreSQL data fingerprint.');
        }
        $dump = preg_replace('/^SELECT pg_catalog\.setval.*\R/m', '', $process->getOutput());
        $dump = preg_replace('/^\\\\(?:un)?restrict .*\R/m', '', (string) $dump);
        $fingerprint = hash('sha256', (string) $dump);
        if (! preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
            throw new RuntimeException('The A1 data fingerprint did not have the expected SHA-256 format.');
        }

        return $fingerprint;
    }
}
