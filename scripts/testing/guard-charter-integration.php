<?php

declare(strict_types=1);

use Tests\Support\TestDatabaseIsolationGuard;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__, 2).'/tests/Support/TestDatabaseIsolationGuard.php';

try {
    $apiBase = TestDatabaseIsolationGuard::assertLocalIntegrationApiTarget(getenv('INTEGRATION_API_BASE_URL') ?: null);
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (! $app->environment('testing')) throw new RuntimeException('Integration blocked: APP_ENV must be testing.');
    $stripeMode = getenv('CHARTER_INTEGRATION_STRIPE');
    $mockMode = $stripeMode === 'mock' && getenv('CHARTER_INTEGRATION_DOCUSIGN') === 'mock';
    $sandboxMode = $stripeMode === 'stripe-test-api'
        && getenv('CHARTER_INTEGRATION_DOCUSIGN') === 'mock'
        && getenv('ALLOW_EXTERNAL_STRIPE_TEST_API') === 'true'
        && str_starts_with((string) getenv('STRIPE_SECRET_KEY'), 'sk_test_');
    if (! $mockMode && ! $sandboxMode) {
        throw new RuntimeException('Integration blocked: use test-suite mocks, or explicitly opt in to Stripe test API with DocuSign mocked.');
    }

    $target = TestDatabaseIsolationGuard::assertAllowed(
        app()->environment(), config('database'), getenv('A1_PGSQL_ISOLATED') ?: null,
        getenv('PHASE_G_PGSQL_ISOLATED') ?: null,
    );
    if ($target !== 'sqlite') {
        $identity = \Illuminate\Support\Facades\DB::connection()->selectOne(
            'SELECT current_database() AS database_name, current_user AS user_name, inet_server_port() AS port, current_setting(\'data_directory\') AS data_directory'
        );
        $expectedIdentities = match ($target) {
            'pgsql' => [],
            'phase-g-pgsql' => array_map(fn ($database) => [$database, 'phase_g_test', 55434, '/tmp/phase_g_uber_20261217_pgdata'], [
                'phase_g_empty_legs_concurrency', 'phase_g_full_regression', 'phase_g_laravel_regression', 'phase_g_original_migrations',
            ]),
            'phase-g2-pgsql' => array_map(fn ($database) => [$database, 'phase_g2_test', 55435, '/tmp/phase_g2_uber_20261218_pgdata'], [
                'phase_g2_laravel', 'phase_g2_laravel_clean', 'phase_g2_portal_verify', 'phase_g2_ui',
                'phase_g2_final_regression', 'phase_g2_final_regression_20261218',
            ]),
            default => [],
        };
        $identityMatches = $target === 'pgsql'
            ? ($identity->database_name === 'skygroup_a1_charter_test_fresh'
                && $identity->user_name === 'skygroup_a1_test' && (int) $identity->port === 55433
                && \Tests\Support\A1PreparedSchemaGuard::isAuthorizedDataDirectory($identity->data_directory))
            : false;
        foreach ($expectedIdentities as [$database, $username, $port, $directory]) {
            $identityMatches = $identityMatches
                || ($identity->database_name === $database && $identity->user_name === $username
                    && (int) $identity->port === $port && $identity->data_directory === $directory);
        }
        if (! $identityMatches) throw new RuntimeException('Integration blocked: PostgreSQL server identity differs from the allowlisted disposable cluster.');
    }

    fwrite(STDOUT, "Integration target approved: ".parse_url($apiBase, PHP_URL_HOST)."; database guard={$target}; Stripe={$stripeMode}; DocuSign=mock\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(78);
}
