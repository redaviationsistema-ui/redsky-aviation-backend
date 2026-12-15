<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PhpUnitDatabaseIsolationTest extends TestCase
{
    public function test_default_phpunit_profile_uses_ephemeral_sqlite_not_environment_databases(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('', (string) config('database.connections.pgsql.url'));
    }
}
