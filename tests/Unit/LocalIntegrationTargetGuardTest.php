<?php

namespace Tests\Unit;

use RuntimeException;
use Tests\Support\TestDatabaseIsolationGuard;
use Tests\TestCase;

class LocalIntegrationTargetGuardTest extends TestCase
{
    public function test_explicit_loopback_api_targets_are_allowed(): void
    {
        self::assertSame('http://127.0.0.1:8000/api/v1', TestDatabaseIsolationGuard::assertLocalIntegrationApiTarget('http://127.0.0.1:8000/api/v1/'));
        self::assertSame('https://localhost:8443/api/v1', TestDatabaseIsolationGuard::assertLocalIntegrationApiTarget('https://localhost:8443/api/v1'));
    }

    public function test_missing_production_and_ambiguous_api_targets_are_rejected(): void
    {
        foreach ([null, '', 'https://uber-aviones.onrender.com/api/v1', 'https://example.test/api/v1', 'http://user:pass@localhost/api/v1'] as $target) {
            try {
                TestDatabaseIsolationGuard::assertLocalIntegrationApiTarget($target);
                self::fail('Expected unsafe integration target to be rejected.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }
}
