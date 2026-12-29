<?php

namespace Tests\Unit;

use App\Servicios\EmptyLegs\EmptyLegFinancialIsolation;
use Tests\TestCase;

class EmptyLegFinancialIsolationTest extends TestCase
{
    public function test_non_postgresql_database_cannot_be_marked_as_verified_for_test_contracts(): void
    {
        config(['database.default' => 'sqlite']);

        $result = app(EmptyLegFinancialIsolation::class)->status();

        self::assertFalse($result['verified']);
        self::assertContains('test_financial_scope_requires_postgresql', $result['reasons']);
        self::assertFalse($result['checks']['database_constraints']);
    }
}
