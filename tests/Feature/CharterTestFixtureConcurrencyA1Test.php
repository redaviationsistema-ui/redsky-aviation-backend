<?php

namespace Tests\Feature;

use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\ContratoReserva;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Servicios\Pagos\CharterTestFixtureGenerator;
use Illuminate\Support\Facades\DB;
use Tests\Support\A1PreparedSchemaGuard;
use Tests\TestCase;

/** PostgreSQL A1 only: a genuine two-process race against the authorization row lock. */
class CharterTestFixtureConcurrencyA1Test extends TestCase
{
    public function test_two_concurrent_fixture_generators_with_same_key_create_one_fixture(): void
    {
        if (! A1PreparedSchemaGuard::enabled() || ! function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires the protected PostgreSQL A1 profile and pcntl.');
        }
        config(['charter_payments.test_fixtures_enabled' => true]);
        $tag = bin2hex(random_bytes(8));
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active', 'email' => 'ctf-admin-'.$tag.'@example.invalid']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active', 'email' => 'ctf-client-'.$tag.'@example.invalid']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $client->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'Concurrency synthetic fixture', 'authorized_at' => now(),
        ]);
        $departureAt = now()->addDays(7)->startOfMinute()->toIso8601String();
        $storedKey = 'ctf_'.hash('sha256', $client->id.'|concurrent-'.$tag);
        $providerEmail = 'charter-test-provider-'.substr(hash('sha256', $storedKey), 0, 20).'@example.invalid';

        $directory = sys_get_temp_dir().'/charter-test-fixture-race-'.$tag;
        mkdir($directory, 0700);
        $barrier = $directory.'/go';
        $children = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $pid = pcntl_fork();
                if ($pid === -1) throw new \RuntimeException('Unable to fork Charter fixture worker.');
                if ($pid === 0) {
                    try {
                        DB::disconnect('pgsql'); DB::purge('pgsql');
                        $application = require base_path('bootstrap/app.php');
                        A1PreparedSchemaGuard::installConsoleKernel($application);
                        $application->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                        A1PreparedSchemaGuard::assertLaravelApplication($application);
                        $identity = DB::connection('pgsql')->selectOne('select current_database() db, current_user usr, host(inet_server_addr()) host, inet_server_port() port, current_setting(\'data_directory\') data_dir');
                        if ($identity->db !== 'skygroup_a1_charter_test_fresh' || $identity->usr !== 'skygroup_a1_test'
                            || $identity->host !== '127.0.0.1' || (int) $identity->port !== 55433
                            || $identity->data_dir !== '/Users/redaviation/Library/Application Support/UBERAVIONES/postgresql-a1-55433-red/data') {
                            throw new \RuntimeException('Fixture worker connected outside PostgreSQL A1.');
                        }
                        file_put_contents($directory.'/ready-'.$index, '1');
                        $deadline = microtime(true) + 10;
                        while (! is_file($barrier) && microtime(true) < $deadline) usleep(10000);
                        if (! is_file($barrier)) throw new \RuntimeException('Fixture concurrency barrier timed out.');
                        config(['charter_payments.test_fixtures_enabled' => true]);
                        $result = app(CharterTestFixtureGenerator::class)->create(
                            Usuario::query()->findOrFail($admin->id), [
                                'client_id' => $client->id, 'origin' => 'MMMX', 'destination' => 'KORD',
                                'departure_at' => $departureAt, 'passengers' => 1,
                                'amount_minor' => 10000, 'currency' => 'USD', 'reason' => 'Concurrent synthetic fixture',
                            ], 'concurrent-'.$tag,
                        );
                        file_put_contents($directory.'/result-'.$index.'.json', json_encode($result, JSON_THROW_ON_ERROR));
                        exit(0);
                    } catch (\Throwable $exception) {
                        file_put_contents($directory.'/result-'.$index.'.json', json_encode(['error' => $exception->getMessage()]));
                        exit(1);
                    }
                }
                $children[] = $pid;
            }

            $deadline = microtime(true) + 10;
            while (count(glob($directory.'/ready-*') ?: []) < 2 && microtime(true) < $deadline) usleep(10000);
            self::assertCount(2, glob($directory.'/ready-*') ?: [], 'Both PostgreSQL workers must reach the race barrier.');
            touch($barrier);
            $exits = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $exits[] = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
            }
            self::assertSame([true, true], $exits);
            $first = json_decode((string) file_get_contents($directory.'/result-0.json'), true, flags: JSON_THROW_ON_ERROR);
            $second = json_decode((string) file_get_contents($directory.'/result-1.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('error', $first);
            self::assertArrayNotHasKey('error', $second);
            self::assertSame($first['reservation_id'], $second['reservation_id']);
            self::assertSame(1, Reserva::query()->where('client_id', $client->id)->where('is_test', true)->count());
        } finally {
            touch($barrier);
            foreach ($children as $pid) if (function_exists('pcntl_waitpid')) @pcntl_waitpid($pid, $status);
            $flight = SolicitudVuelo::query()->where('client_id', $client->id)->where('is_test', true)->first();
            if ($flight) {
                $reservation = $flight->reservation;
                if ($reservation) {
                    DB::table('audit_logs')->where('entity', 'charter_test_fixture')->where('entity_id', (string) $reservation->id)->delete();
                    ContratoReserva::query()->where('reservation_id', $reservation->id)->delete();
                    Reserva::query()->whereKey($reservation->id)->delete();
                }
                $flight->quotes()->delete();
                $flight->delete();
            }
            CharterTestPaymentAuthorization::query()->where('user_id', $client->id)->delete();
            $testProviders = Proveedor::query()->where('is_test', true)->whereHas('user', fn ($q) => $q->where('email', $providerEmail))->get();
            foreach ($testProviders as $provider) {
                $provider->aircraft()->where('is_test', true)->delete();
                $providerUser = $provider->user;
                $provider->delete();
                $providerUser?->delete();
            }
            $client->delete();
            $admin->delete();
            foreach (glob($directory.'/*') ?: [] as $path) unlink($path);
            rmdir($directory);
        }
    }
}
