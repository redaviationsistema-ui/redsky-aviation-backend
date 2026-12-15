<?php

namespace App\Consola\Comandos;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PrepararEmptyLegs8a1FixturesComando extends Command
{
    protected $signature = 'skygroup:prepare-empty-legs-8a1-fixtures {--scenario= : listing, bookings o 8a3-ttl} {--execute : Confirma la creación aditiva de fixtures locales}';

    protected $description = 'Prepare isolated local-only Empty Legs 8A.1 fixtures without deleting existing records';

    public function handle(EmptyLegService $legs): int
    {
        $scenario = (string) $this->option('scenario');
        try {
            $this->assertSafeTarget($scenario);
        } catch (Throwable $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        if (! $this->option('execute') || getenv('EMPTY_LEG_8A1_FIXTURES') !== '1'
            || ! in_array($scenario, ['listing', 'bookings', '8a3-ttl'], true)) {
            $this->error('Fixture creation refused. Require --execute, EMPTY_LEG_8A1_FIXTURES=1 and a supported local scenario.');

            return self::FAILURE;
        }

        $batch = (string) Str::uuid();
        $password = Str::random(48);
        $filePrefix = $scenario === '8a3-ttl' ? 'empty-legs-8a3-' : 'empty-legs-8a1-';
        $file = storage_path('app/private/'.$filePrefix.$batch.'.json');
        $accounts = [];
        $fixture = null;

        try {
            $this->ensurePrivateDirectory();
            $fixture = [
                'batch' => $batch,
                'environment' => app()->environment(),
                'database' => DB::connection()->getDatabaseName(),
                'synthetic_only' => true,
                'scenario' => $scenario,
            ];

            DB::transaction(function () use ($legs, $batch, $password, &$accounts, &$fixture): void {
                $providerUser = $this->createUser('provider', $batch, $password, 'provider');
                $provider = Proveedor::query()->create([
                    'user_id' => $providerUser->id,
                    'company_name' => "TEST8A1 $batch Provider",
                    'commercial_name' => 'TEST8A1',
                    'company_email' => $providerUser->email,
                    'base_airport' => 'MMMX',
                    'status' => 'active',
                    'operator_status' => 'active',
                    'approval_status' => 'approved',
                    'admin_validation_status' => 'approved',
                    'access_enabled' => true,
                ]);
                $providerUser->forceFill(['provider_id' => $provider->id])->save();

                $accounts[] = $this->account('provider', 'A', $providerUser, $password, ['provider_id' => $provider->id]);
                foreach (['A', 'B'] as $label) {
                    $accounts[] = $this->account('client', $label,
                        $this->createUser('client-'.$label, $batch, $password, 'client'), $password);
                }
                foreach (['read', 'finance'] as $label) {
                    $accounts[] = $this->account('admin', $label,
                        $this->createUser('admin-'.$label, $batch, $password, 'admin'), $password);
                }

                $origin = $this->airport('MMMX', 'MEX', 'Aeropuerto Internacional de la Ciudad de México', 'Ciudad de México', 'America/Mexico_City', 19.4361, -99.0719);
                $destination = $this->airport('MQQX', 'QAX', 'Empty Legs QA Test Airport', 'QA EmptyLeg', 'America/Mexico_City', 20.0, -99.0);
                $aircraft = Aeronave::factory()->create([
                    'provider_id' => $provider->id,
                    'capacity' => 8,
                    'range_km' => 5000,
                    'registration' => 'XA-8A1'.Str::upper(Str::random(5)),
                    'base_airport_id' => $origin->id,
                    'base_airport' => 'MMMX',
                    'approved_at' => now('UTC'),
                    'status' => 'active',
                ]);

                $departure = CarbonImmutable::now('America/Mexico_City')->addDays(35)->setTime(12, 30)->utc();
                $leg = $legs->save($provider->id, null, [
                    'aircraft_id' => $aircraft->id,
                    'origin_airport_id' => $origin->id,
                    'destination_airport_id' => $destination->id,
                    'departure_at' => $departure->toISOString(),
                    'arrival_at' => $departure->addHours(2)->toISOString(),
                    'booking_deadline_at' => $departure->subDays(2)->toISOString(),
                    'offered_seats' => 3,
                    'price_per_seat_minor' => 245000,
                    'currency' => 'MXN',
                    'deposit_percent' => 50,
                ]);

                $legs->transition($provider->id, $leg->id, EmptyLegPublicationStatus::Published, null);

                $fixture = array_merge($fixture, [
                    'provider_id' => $provider->id,
                    'provider_user_id' => $providerUser->id,
                    'aircraft_id' => $aircraft->id,
                    'empty_leg_id' => $leg->id,
                    'publication_id' => $leg->publication->id,
                    'origin_airport_id' => $origin->id,
                    'destination_airport_id' => $destination->id,
                    'offered_seats' => 3,
                    'price_per_seat_minor' => 245000,
                    'currency' => 'MXN',
                    'deposit_percent' => 50,
                    'departure_at' => $departure->toISOString(),
                ]);
            }, 3);

            $fixture['accounts'] = $accounts;
            $encoded = json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $handle = fopen($file, 'x');
            if ($handle === false) {
                throw new RuntimeException('Could not create the private fixture manifest.');
            }
            try {
                if (fwrite($handle, $encoded) !== strlen($encoded)) {
                    throw new RuntimeException('Could not persist the complete private fixture manifest.');
                }
            } finally {
                fclose($handle);
            }
            chmod($file, 0600);
        } catch (Throwable $failure) {
            if (is_file($file)) {
                @unlink($file);
            }
            $this->error('Fixture preparation failed: '.$failure->getMessage());
            $this->line('No existing rows were updated or deleted. Any committed rows from this new batch require inspection before retrying.');

            return self::FAILURE;
        }

        $this->info('Synthetic fixture batch created in the verified local test database.');
        $this->line('Scenario: '.$scenario.'; batch: '.$batch.'; publication ID: '.$fixture['publication_id'].'.');
        $this->line('Private manifest: '.$file);
        $this->warn('The manifest contains test credentials. Keep it private and do not commit it.');

        return self::SUCCESS;
    }

    private function assertSafeTarget(string $scenario): void
    {
        $connection = config('database.connections.pgsql');
        $host = trim(explode(';', (string) ($connection['host'] ?? ''))[0]);
        $database = (string) ($connection['database'] ?? '');
        $username = (string) ($connection['username'] ?? '');

        if (! app()->environment('testing') || app()->environment('production')) {
            throw new RuntimeException('Fixtures require APP_ENV=testing.');
        }
        $expectedDatabase = $scenario === '8a3-ttl' ? 'empty_legs_8a1_profile' : 'empty_legs_8a_tests';
        if (DB::getDriverName() !== 'pgsql' || $host !== '127.0.0.1'
            || (string) ($connection['port'] ?? '') !== '5432'
            || $database !== $expectedDatabase || $username !== 'sky_legs_7a_local'
            || filled($connection['url'] ?? null)) {
            throw new RuntimeException('Refusing a non-local or unapproved PostgreSQL target.');
        }
        if (app()->configurationIsCached() || filled(env('DATABASE_URL')) || filled(env('DB_URL'))
            || DB::connection()->getDatabaseName() !== $database) {
            throw new RuntimeException('Refusing cached, URL-overridden or mismatched database configuration.');
        }
    }

    private function ensurePrivateDirectory(): void
    {
        $directory = storage_path('app/private');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the private fixture directory.');
        }
        chmod($directory, 0700);
    }

    private function createUser(string $identity, string $batch, string $password, string $role): Usuario
    {
        $identity = strtolower($identity);

        return Usuario::factory()->create([
            'name' => 'TEST8A1 '.Str::headline($identity),
            'email' => 'empty-legs-8a1+'.str_replace('-', '.', $identity).'.'.str_replace('-', '', $batch).'@example.test',
            'password' => Hash::make($password),
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now('UTC'),
        ]);
    }

    private function account(string $role, string $label, Usuario $user, string $password, array $extra = []): array
    {
        return array_merge([
            'role' => $role,
            'label' => $label,
            'user_id' => $user->id,
            'email' => $user->email,
            'password' => $password,
        ], $extra);
    }

    private function airport(string $icao, string $iata, string $name, string $city, string $timezone, float $latitude, float $longitude): Aeropuerto
    {
        $airport = Aeropuerto::query()->where('icao', $icao)->first();
        if ($airport) {
            if ($airport->iata !== $iata || $airport->timezone !== $timezone || $airport->city !== $city) {
                throw new RuntimeException("Existing airport $icao is not the expected local integration fixture.");
            }

            return $airport;
        }

        return Aeropuerto::query()->create([
            'icao' => $icao,
            'iata' => $iata,
            'name' => $name,
            'city' => $city,
            'country' => 'México',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'timezone' => $timezone,
            'status' => 'active',
        ]);
    }
}
