<?php

namespace App\Consola\Comandos;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\EmptyLeg;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PrepararIntegracionEmptyLegsComando extends Command
{
    protected $signature = 'skygroup:prepare-empty-legs-7d-fixtures {--execute : Confirma la creación aditiva de fixtures locales}';

    protected $description = 'Create isolated, synthetic Empty Legs 7D integration users and published flights';

    public function handle(EmptyLegService $legs): int
    {
        try {
            $this->assertSafeTarget();
        } catch (Throwable $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        if (! $this->option('execute') || getenv('EMPTY_LEG_7D_FIXTURES') !== '1') {
            $this->error('Fixture creation refused. Require --execute and EMPTY_LEG_7D_FIXTURES=1.');

            return self::FAILURE;
        }

        // Reuse the existing local batch instead of silently creating duplicate synthetic rows.
        foreach (glob(storage_path('app/private/empty-legs-7d-*.json')) ?: [] as $existingPath) {
            try {
                $existing = json_decode((string) file_get_contents($existingPath), true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }

            if (($existing['synthetic_only'] ?? false) === true
                && ($existing['environment'] ?? null) === 'testing'
                && ($existing['database'] ?? null) === DB::connection()->getDatabaseName()) {
                $this->info('Existing synthetic 7D fixture batch found; reusing it without writes.');
                $this->line('Batch: '.($existing['batch'] ?? 'unknown'));
                $this->line('Private credentials file: '.$existingPath);

                return self::SUCCESS;
            }
        }

        $batch = (string) Str::uuid();
        $password = Str::random(48);
        $accounts = [];
        $providers = [];

        try {
            DB::transaction(function () use ($batch, $password, $legs, &$accounts, &$providers): void {
                foreach (['A', 'B'] as $suffix) {
                    $user = $this->createUser("provider-$suffix", $batch, $password);
                    $provider = Proveedor::query()->create([
                        'user_id' => $user->id,
                        'company_name' => "TEST7D $batch Provider $suffix",
                        'commercial_name' => "TEST7D $suffix",
                        'company_email' => $user->email,
                        'base_airport' => 'T7D'.($suffix === 'A' ? 'A' : 'B'),
                        'status' => 'active',
                        'operator_status' => 'active',
                        'approval_status' => 'approved',
                        'admin_validation_status' => 'approved',
                        'access_enabled' => true,
                    ]);
                    $user->forceFill(['provider_id' => $provider->id])->save();
                    $providers[$suffix] = $provider;
                    $accounts[] = ['role' => 'provider', 'label' => $suffix, 'user_id' => $user->id,
                        'provider_id' => $provider->id, 'email' => $user->email, 'password' => $password];
                }

                foreach (['A', 'B', 'C'] as $suffix) {
                    $user = $this->createUser("client-$suffix", $batch, $password, 'client');
                    $accounts[] = ['role' => 'client', 'label' => $suffix, 'user_id' => $user->id,
                        'email' => $user->email, 'password' => $password];
                }

                foreach (['read', 'finance'] as $role) {
                    $user = $this->createUser("admin-$role", $batch, $password, 'admin');
                    $accounts[] = ['role' => 'admin', 'label' => $role, 'user_id' => $user->id,
                        'email' => $user->email, 'password' => $password];
                }

                $airports = [];
                foreach ([
                    ['A', 19.43, -99.07], ['B', 20.53, -103.31],
                    ['C', 21.04, -86.87], ['D', 25.78, -80.29],
                ] as [$suffix, $latitude, $longitude]) {
                    $code = 'T7D'.$suffix;
                    $airports[$suffix] = Aeropuerto::query()->create([
                        'icao' => $code,
                        'name' => "TEST7D $batch Airport $suffix",
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'status' => 'active',
                    ]);
                }

                $aircraft = [];
                foreach (['A', 'B'] as $suffix) {
                    $base = $airports[$suffix];
                    $aircraft[$suffix] = Aeronave::factory()->create([
                        'provider_id' => $providers[$suffix]->id,
                        'capacity' => 8,
                        'range_km' => 5000,
                        'registration' => 'XA-7D'.Str::upper(Str::random(8)),
                        'base_airport_id' => $base->id,
                        'base_airport' => $base->icao,
                        'approved_at' => now('UTC'),
                        'status' => 'active',
                    ]);
                }

                $futureA = $this->createPublishedLeg($legs, $providers['A']->id, $aircraft['A'], $airports['A'], $airports['B'], now('UTC')->addDays(10));
                $futureB = $this->createPublishedLeg($legs, $providers['B']->id, $aircraft['B'], $airports['C'], $airports['D'], now('UTC')->addDays(12));
                $operationalDeparture = now('UTC')->addMinutes(5);
                $operationalDeadline = now('UTC')->addMinutes(2);
                $operational = $this->createPublishedLeg(
                    $legs, $providers['A']->id, $aircraft['A'], $airports['A'], $airports['B'],
                    $operationalDeparture, $operationalDeadline,
                );

                // Create a separate past-departure fixture using the real domain service and a frozen clock.
                // It is never reused for a confirmed reservation and no existing flight is changed.
                $realNow = CarbonImmutable::now('UTC');
                $frozenNow = $realNow->subDays(30);
                Carbon::setTestNow($frozenNow);
                CarbonImmutable::setTestNow($frozenNow);
                try {
                    $past = $this->createPublishedLeg($legs, $providers['A']->id, $aircraft['A'], $airports['A'], $airports['B'], $realNow->subDays(23));
                } finally {
                    Carbon::setTestNow();
                    CarbonImmutable::setTestNow();
                }

                foreach ($accounts as &$account) {
                    if ($account['role'] === 'provider') {
                        $account['published_leg_id'] = $account['label'] === 'A' ? $futureA->id : $futureB->id;
                        $account['operational_leg_id'] = $account['label'] === 'A' ? $operational->id : null;
                        $account['past_leg_id'] = $account['label'] === 'A' ? $past->id : null;
                    }
                }
                unset($account);
            }, 3);

            $privateDirectory = storage_path('app/private');
            if (! is_dir($privateDirectory) && ! mkdir($privateDirectory, 0700, true) && ! is_dir($privateDirectory)) {
                throw new RuntimeException('Could not create the private fixture directory.');
            }
            @chmod($privateDirectory, 0700);
            $credentialsPath = $privateDirectory.'/empty-legs-7d-'.$batch.'.json';
            $content = json_encode([
                'batch' => $batch,
                'environment' => app()->environment(),
                'database' => DB::connection()->getDatabaseName(),
                'synthetic_only' => true,
                'accounts' => $accounts,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (file_put_contents($credentialsPath, $content, LOCK_EX) === false) {
                throw new RuntimeException('Could not write private fixture credentials.');
            }
            @chmod($credentialsPath, 0600);
        } catch (Throwable $failure) {
            $this->error('Fixture creation failed: '.$failure->getMessage());
            $this->line('No existing rows were updated or deleted. Inspect only this new batch before retrying.');

            return self::FAILURE;
        }

        $this->info('Synthetic 7D fixtures created in the verified local database.');
        $this->line('Batch: '.$batch);
        $this->line('Accounts: '.count($accounts).' (2 approved providers, 3 clients, 2 admins).');
        $this->line('Airports: 4; aircraft: 2; published flights: 4 (2 long-term future, 1 near-term operational, 1 frozen-clock fixture).');
        $this->line('Private credentials file: '.$credentialsPath);
        $this->warn('The credentials file contains local test passwords. Do not commit or share it.');

        return self::SUCCESS;
    }

    private function assertSafeTarget(): void
    {
        $connection = config('database.connections.pgsql');
        $host = trim(explode(';', (string) ($connection['host'] ?? ''))[0]);
        $database = (string) ($connection['database'] ?? '');
        $username = (string) ($connection['username'] ?? '');
        $url = trim((string) ($connection['url'] ?? ''));

        if (! app()->environment('testing') || app()->environment('production')) {
            throw new RuntimeException('Fixtures require APP_ENV=testing.');
        }
        if (DB::getDriverName() !== 'pgsql' || $host !== '127.0.0.1'
            || ! in_array($database, ['empty_legs_7a_local_20261212', 'empty_legs_8a32_e2e', 'empty_legs_8a32_mobile', 'empty_legs_8a33_e2e', 'empty_legs_8a33_ops'], true)
            || $username !== 'sky_legs_7a_local' || $url !== '') {
            throw new RuntimeException('Refusing a non-local or unapproved PostgreSQL target.');
        }
        if (app()->configurationIsCached() || filled(env('DATABASE_URL')) || filled(env('DB_URL'))) {
            throw new RuntimeException('Refusing cached configuration or a database URL override.');
        }
        if (DB::connection()->getDatabaseName() !== $database) {
            throw new RuntimeException('Effective connected database does not match the approved integration database.');
        }
    }

    private function createUser(string $identity, string $batch, string $password, string $role = 'provider'): Usuario
    {
        return Usuario::factory()->create([
            'name' => 'TEST7D '.Str::headline($identity),
            'email' => strtolower('empty-legs-7d+'.str_replace('-', '.', $identity).'.'.str_replace('-', '', $batch).'@example.test'),
            'password' => Hash::make($password),
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now('UTC'),
        ]);
    }

    private function createPublishedLeg(EmptyLegService $service, int $providerId, Aeronave $aircraft, Aeropuerto $origin, Aeropuerto $destination, \DateTimeInterface $departure, ?\DateTimeInterface $bookingDeadline = null): EmptyLeg
    {
        $departure = CarbonImmutable::instance($departure);
        $leg = $service->save($providerId, null, [
            'aircraft_id' => $aircraft->id,
            'origin_airport_id' => $origin->id,
            'destination_airport_id' => $destination->id,
            'departure_at' => $departure->toISOString(),
            'arrival_at' => $departure->addHours(2)->toISOString(),
            'booking_deadline_at' => CarbonImmutable::instance($bookingDeadline ?? $departure->subDay())->toISOString(),
            'offered_seats' => 8,
            'price_per_seat_minor' => 245000,
            'currency' => 'MXN',
            'deposit_percent' => 50,
        ]);

        return $service->transition($providerId, $leg->id, EmptyLegPublicationStatus::Published, null);
    }
}
