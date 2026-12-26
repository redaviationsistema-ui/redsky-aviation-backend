<?php

namespace Tests\Support;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PDO;
use RuntimeException;
use Symfony\Component\Console\Command\Command;

/** Safety checks for running tests against the already-migrated A1 database. */
final class A1PreparedSchemaGuard
{
    public const MODE_ENV = 'A1_PGSQL_PREPARED_SCHEMA';

    private const DATABASE = 'skygroup_a1_charter_test_fresh';
    private const USER = 'skygroup_a1_test';
    private const HOST = '127.0.0.1';
    private const PORT = 55433;

    private const REQUIRED_COLUMNS = [
        'users' => ['id', 'email', 'role'],
        'providers' => ['id', 'user_id', 'is_test'],
        'aircraft' => ['id', 'provider_id', 'registration', 'is_test'],
        'flight_requests' => ['id', 'client_id', 'payment_status', 'workflow_status', 'is_test', 'fixture_fingerprint'],
        'quotes' => ['id', 'flight_request_id', 'is_test'],
        'reservations' => ['id', 'client_id', 'flight_request_id', 'reservation_code', 'status', 'is_test'],
        'payments' => ['id', 'reservation_id', 'status', 'provider', 'stripe_mode', 'livemode'],
        'reservation_contracts' => ['id', 'reservation_id', 'docusign_status', 'is_test'],
        'audit_logs' => ['id', 'action', 'entity', 'entity_id'],
        'charter_test_payment_authorizations' => ['id', 'user_id', 'authorized_by', 'active', 'reason'],
        'charter_payment_operations' => ['id', 'reservation_id', 'generation', 'state', 'stripe_idempotency_key', 'stripe_mode', 'livemode', 'test_authorization_id'],
        'charter_payment_exceptions' => ['id', 'reservation_id', 'status', 'stripe_mode', 'livemode'],
        'charter_refunds' => ['id', 'reservation_id', 'status', 'stripe_mode', 'livemode'],
        'webhook_events' => ['id', 'provider', 'event_id', 'stripe_mode', 'product_scope', 'outcome_code'],
        'charter_manual_payment_receipts' => ['id', 'reservation_id', 'status'],
        'charter_manual_payment_identity_claims' => ['id', 'receipt_id', 'reservation_id'],
        'aircraft_availability_blocks' => ['id', 'aircraft_id', 'empty_leg_id', 'start_datetime', 'end_datetime', 'status'],
        'empty_legs' => ['id', 'aircraft_id', 'provider_id'],
        'empty_leg_publications' => ['id', 'empty_leg_id', 'status'],
        'empty_leg_bookings' => ['id', 'publication_id', 'client_id', 'quantity', 'total_minor', 'paid_minor', 'balance_minor', 'financial_status'],
        'empty_leg_passengers' => ['id', 'booking_id', 'full_name'],
        'empty_leg_payment_attempts' => ['id', 'uuid', 'booking_id', 'amount_requested_minor', 'status', 'stripe_mode', 'financial_scope'],
        'empty_leg_refunds' => ['id', 'booking_id', 'status'],
        'empty_leg_financial_exceptions' => ['id', 'booking_id', 'status'],
        'empty_leg_contract_templates' => ['id', 'version', 'status'],
        'empty_leg_contracts' => ['id', 'empty_leg_booking_id', 'status'],
        'empty_leg_contract_documents' => ['id', 'contract_id', 'pdf_sha256'],
        'empty_leg_contract_events' => ['id', 'contract_id', 'event'],
        'empty_leg_test_accounts' => ['id', 'user_id', 'authorized_by', 'active', 'reason'],
        'empty_leg_test_providers' => ['id', 'provider_id', 'authorized_by', 'active', 'reason'],
        'financial_permissions' => ['id', 'code', 'product', 'action', 'description', 'is_active', 'created_at', 'updated_at'],
        'user_financial_permissions' => [
            'id', 'user_id', 'financial_permission_id', 'granted_by_user_id', 'reason', 'granted_at', 'is_active',
            'revoked_by_user_id', 'revoked_reason', 'revoked_at', 'created_at', 'updated_at',
        ],
    ];

    private const REQUIRED_INDEXES = [
        'aircraft_availability_blocks_empty_leg_id_unique',
        'charter_payment_generation_unique',
        'flight_requests_fixture_fingerprint_index',
        'charter_payment_ops_scoped_pi_uq',
        'charter_payment_ops_scoped_checkout_uq',
        'charter_payment_mode_pair_ck',
        'charter_payment_test_auth_ck',
        'payments_stripe_mode_pair_ck',
        'charter_refunds_mode_pair_ck',
        'charter_payment_exceptions_mode_pair_ck',
        'webhook_events_stripe_mode_ck',
        'webhook_events_product_scope_ck',
        'empty_leg_payment_one_active_per_booking_unique',
        'empty_leg_contract_one_active_template_unique',
        'reservation_contracts_reservation_unique',
        'aircraft_scope_identity_uq',
        'empty_legs_scope_identity_uq',
        'empty_leg_publications_scope_identity_uq',
        'financial_permissions_code_unique',
        'financial_permissions_is_active_index',
        'financial_permissions_product_index',
        'user_financial_permissions_financial_permission_id_is_active_in',
        'user_financial_permissions_granted_by_user_id_granted_at_index',
        'user_financial_permissions_one_active_idx',
        'user_financial_permissions_user_id_is_active_index',
        'user_financial_permissions_financial_permission_id_foreign',
        'user_financial_permissions_granted_by_user_id_foreign',
        'user_financial_permissions_revoked_by_user_id_foreign',
        'user_financial_permissions_user_id_foreign',
    ];

    private const REQUIRED_TRIGGERS = [
        'empty_leg_guard_blocks',
        'empty_leg_guard_legacy_availability',
    ];

    private const BLOCKED_COMMANDS = [
        'db:wipe', 'migrate', 'migrate:fresh', 'migrate:install', 'migrate:refresh',
        'migrate:reset', 'migrate:rollback',
    ];

    public static function enabled(): bool
    {
        return getenv(self::MODE_ENV) === '1';
    }

    public static function assertPreparedEnvironment(array $config, string $environment, array $identity): void
    {
        if (! self::enabled() || getenv('A1_PGSQL_ISOLATED') !== '1' || $environment !== 'testing') {
            throw new RuntimeException('A1 prepared-schema mode requires explicit isolated testing opt-in.');
        }

        $connection = $config['connections']['pgsql'] ?? [];
        $invalidConfig = [];
        if (($config['default'] ?? null) !== 'pgsql') $invalidConfig[] = 'default';
        if (! preg_match('/^'.preg_quote(self::HOST, '/').'(?:;connect_timeout=\d+)?$/', (string) ($connection['host'] ?? ''))) $invalidConfig[] = 'host';
        if ((string) ($connection['port'] ?? '') !== (string) self::PORT) $invalidConfig[] = 'port';
        if (($connection['database'] ?? null) !== self::DATABASE) $invalidConfig[] = 'database';
        if (($connection['username'] ?? null) !== self::USER) $invalidConfig[] = 'username';
        if (filled($connection['url'] ?? null)) $invalidConfig[] = 'url';
        if (blank($connection['password'] ?? null)) $invalidConfig[] = 'password';
        if ($invalidConfig !== []) {
            throw new RuntimeException('A1 prepared-schema mode rejected configured PostgreSQL fields: '.implode(', ', $invalidConfig).'.');
        }

        if (($identity['database'] ?? null) !== self::DATABASE
            || ($identity['user'] ?? null) !== self::USER
            || ($identity['host'] ?? null) !== self::HOST
            || (int) ($identity['port'] ?? 0) !== self::PORT
            || ! self::isAuthorizedDataDirectory($identity['data_directory'] ?? null)) {
            throw new RuntimeException('A1 prepared-schema mode rejected the PostgreSQL server identity.');
        }
    }

    public static function isAuthorizedDataDirectory(mixed $directory): bool
    {
        $home = rtrim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')), DIRECTORY_SEPARATOR);
        $directory = str_replace('\\', '/', (string) $directory);
        $home = str_replace('\\', '/', $home);

        return $home !== ''
            && str_starts_with($directory, $home.'/')
            && str_ends_with($directory, '/data')
            && str_contains($directory, '/UBERAVIONES/')
            && str_contains(strtolower($directory), 'a1')
            && str_contains($directory, (string) self::PORT);
    }

    /** @return array{database:string,user:string,host:string,port:int,data_directory:string} */
    public static function identity(PDO $pdo): array
    {
        $row = $pdo->query("select current_database() as database, current_user as \"user\", host(inet_server_addr()) as host, inet_server_port() as port, current_setting('data_directory') as data_directory")->fetch(PDO::FETCH_ASSOC);

        return [
            'database' => (string) $row['database'],
            'user' => (string) $row['user'],
            'host' => (string) $row['host'],
            'port' => (int) $row['port'],
            'data_directory' => (string) $row['data_directory'],
        ];
    }

    public static function assertSchema(PDO $pdo, string $migrationDirectory): void
    {
        $migrationRows = $pdo->query('select migration from migrations')->fetchAll(PDO::FETCH_COLUMN);
        $migrationFiles = array_map(
            static fn (string $path): string => basename($path, '.php'),
            glob(rtrim($migrationDirectory, '/'). '/*.php') ?: [],
        );
        $columns = [];
        foreach ($pdo->query("select table_name, column_name from information_schema.columns where table_schema = 'public'") as $row) {
            $columns[$row['table_name']][] = $row['column_name'];
        }
        $indexes = $pdo->query("select indexname from pg_indexes where schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);
        $constraints = $pdo->query("select conname from pg_constraint where connamespace = current_schema()::regnamespace")->fetchAll(PDO::FETCH_COLUMN);
        $triggers = $pdo->query("select tgname from pg_trigger where not tgisinternal and tgenabled <> 'D'")->fetchAll(PDO::FETCH_COLUMN);

        self::assertSchemaSnapshot([
            'migrations' => $migrationRows,
            'migration_files' => $migrationFiles,
            'columns' => $columns,
            'indexes' => array_values(array_unique([...$indexes, ...$constraints])),
            'triggers' => $triggers,
        ]);
    }

    public static function assertSchemaSnapshot(array $snapshot): void
    {
        $missingMigrations = array_values(array_diff($snapshot['migration_files'] ?? [], $snapshot['migrations'] ?? []));
        if ($missingMigrations !== []) {
            throw new RuntimeException('A1 schema is incomplete: one or more repository migrations are not recorded as applied.');
        }

        foreach (self::REQUIRED_COLUMNS as $table => $required) {
            $missing = array_diff($required, $snapshot['columns'][$table] ?? []);
            if ($missing !== []) {
                throw new RuntimeException("A1 schema is incomplete: required columns are missing from {$table}.");
            }
        }

        if (array_diff(self::REQUIRED_INDEXES, $snapshot['indexes'] ?? []) !== []) {
            throw new RuntimeException('A1 schema is incomplete: required financial or inventory uniqueness constraints are missing.');
        }
        if (array_diff(self::REQUIRED_TRIGGERS, $snapshot['triggers'] ?? []) !== []) {
            throw new RuntimeException('A1 schema is incomplete: required aircraft-window protection triggers are missing.');
        }
    }

    public static function assertArtisanCommandAllowed(string|Command $command, bool $preparedMode): void
    {
        if (! $preparedMode) return;
        $name = $command instanceof Command ? (string) $command->getName() : trim($command);
        if (in_array($name, self::BLOCKED_COMMANDS, true)) {
            throw new RuntimeException("A1 prepared-schema mode blocks destructive Artisan command [{$name}].");
        }
    }

    public static function installConsoleKernel(Application $app): void
    {
        if (! self::enabled()) return;

        $app->singleton(\Illuminate\Contracts\Console\Kernel::class, static fn (Application $app) =>
            new A1PreparedConsoleKernel($app, $app['events']));
    }

    public static function assertLaravelApplication(Application $app): void
    {
        $connection = $app['db']->connection('pgsql');
        $identity = (array) $connection->selectOne("select current_database() as database, current_user as \"user\", host(inet_server_addr()) as host, inet_server_port() as port, current_setting('data_directory') as data_directory");
        self::assertPreparedEnvironment(config('database'), (string) $app->environment(), $identity);

        $pdo = $connection->getPdo();
        self::assertSchema($pdo, database_path('migrations'));
        RefreshDatabaseState::$migrated = true;

        if (class_exists(\Illuminate\Support\Facades\Http::class)) {
            \Illuminate\Support\Facades\Http::preventStrayRequests();
        }

        $secret = (string) config('services.stripe.secret', '');
        $publishable = (string) config('services.stripe.publishable', '');
        if ($secret !== '' || $publishable !== '') {
            throw new RuntimeException('A1 prepared tests require Stripe credentials to be absent; payment gateways must be faked.');
        }

        foreach (['integration_key', 'user_id', 'account_id', 'private_key'] as $key) {
            if (filled(config("services.docusign.{$key}"))) {
                throw new RuntimeException('A1 prepared tests require DocuSign credentials to be absent.');
            }
        }
    }
}
