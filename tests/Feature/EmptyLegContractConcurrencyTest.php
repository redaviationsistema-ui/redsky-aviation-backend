<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegContractEvent;
use App\Modelos\EmptyLegContractTemplate;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use App\Servicios\EmptyLegs\EmptyLegEventOutbox;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegContractConcurrencyTest extends TestCase
{
    use EmptyLegBookingFixtures;

    public function test_parallel_template_activations_leave_one_active_template_in_the_same_scope(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires PostgreSQL and process support.');
        }
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $reviewer = Usuario::factory()->create(['role' => 'admin']);
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $templateIds = [];
        foreach (['activation-race-a-', 'activation-race-b-'] as $prefix) {
            $template = $registry->createDraft([
                'version' => $prefix.Str::lower(Str::random(8)),
                'company_snapshot' => ['legal_name' => 'Synthetic provider', 'identification' => 'SYNTHETIC-ACTIVATION', 'contact' => 'activation@example.test'],
                'legal_sections' => [['title' => 'Fixture', 'body' => 'Synthetic content used only for activation concurrency validation.']],
            ], (int) $admin->id);
            $template = $registry->submit($template, (int) $admin->id);
            $template = $registry->approve($template, (int) $reviewer->id, 'synthetic-activation-'.Str::lower(Str::random(8)));
            $templateIds[] = (int) $template->id;
        }

        $raceDirectory = sys_get_temp_dir().'/kevin-empty-leg-activation-race-'.bin2hex(random_bytes(8));
        mkdir($raceDirectory, 0700);
        $processes = [];
        try {
            foreach ($templateIds as $index => $templateId) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/empty_leg_template_activation_worker.php')], base_path());
                $process->setEnv([
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => (string) config('database.connections.pgsql.host'),
                    'DB_PORT' => (string) config('database.connections.pgsql.port'), 'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
                    'DB_USERNAME' => (string) config('database.connections.pgsql.username'), 'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
                    'DB_URL' => '', 'DATABASE_URL' => '', 'DB_SSLMODE' => 'disable', 'KEVIN_PGSQL_ISOLATED' => '1',
                ]);
                $process->setInput(json_encode([
                    'template_id' => $templateId, 'scope' => 'test', 'ready_path' => $raceDirectory.'/ready-'.$index,
                    'go_path' => $raceDirectory.'/go',
                ], JSON_THROW_ON_ERROR));
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 15;
            while ((! file_exists($raceDirectory.'/ready-0') || ! file_exists($raceDirectory.'/ready-1')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($raceDirectory.'/ready-0');
            $this->assertFileExists($raceDirectory.'/ready-1');
            file_put_contents($raceDirectory.'/go', 'go');
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('active', $result['status']);
            }
            $this->assertSame(1, EmptyLegContractTemplate::query()->whereNotNull('test_activated_at')->count());
            $this->assertNotNull($registry->active('test'));
            $this->assertNull($registry->active('live'));
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) $process->stop(1);
            }
            EmptyLegContractTemplate::query()->whereIn('id', $templateIds)->delete();
            Usuario::query()->whereKey($admin->id)->delete();
            Usuario::query()->whereKey($reviewer->id)->delete();
            File::deleteDirectory($raceDirectory);
        }
    }

    public function test_synthetic_publication_cleanup_uses_event_uuid_and_preserves_unrelated_events_after_failure(): void
    {
        $leg = $this->leg();
        $legId = (int) $leg->id;
        $publicationId = (int) $leg->publication->id;
        $aircraftId = (int) $leg->aircraft_id;
        $providerId = (int) $leg->provider_id;
        $providerUserId = (int) $leg->provider->user_id;
        $airportIds = [(int) $leg->origin_airport_id, (int) $leg->destination_airport_id];
        $unrelated = null;

        try {
            $unrelated = app(EmptyLegEventOutbox::class)->record(
                'empty_legs.publication.published', 'publication', 987654,
                'a1-outbox-cleanup-unrelated:'.Str::uuid(),
                ['publication_id' => 987654, 'empty_leg_id' => 987655],
            );
            $this->assertSame($legId, (int) app(EmptyLegService::class)
                ->transition($leg->provider_id, $legId, EmptyLegPublicationStatus::Published, 'Synthetic outbox cleanup test')->id);
            $fixtureEvents = DB::table('empty_leg_event_outbox')
                ->where('aggregate_type', 'publication')->where('aggregate_id', $publicationId)
                ->where('event_type', 'empty_legs.publication.published')->get(['event_uuid', 'event_type', 'aggregate_type', 'aggregate_id']);
            $this->assertCount(1, $fixtureEvents);
            $fixtureUuid = (string) $fixtureEvents[0]->event_uuid;

            try {
                throw new \RuntimeException('controlled cleanup failure');
            } catch (\RuntimeException $failure) {
                $this->assertSame('controlled cleanup failure', $failure->getMessage());
            } finally {
                $deleted = $this->deleteSyntheticOutboxEvents($legId, $publicationId, []);
            }

            $this->assertSame([$fixtureUuid], $deleted);
            $this->assertDatabaseMissing('empty_leg_event_outbox', ['event_uuid' => $fixtureUuid]);
            $this->assertDatabaseHas('empty_leg_event_outbox', ['event_uuid' => $unrelated->event_uuid, 'aggregate_id' => 987654]);
        } finally {
            $this->deleteSyntheticOutboxEvents($legId, $publicationId, []);
            if ($unrelated) {
                DB::table('empty_leg_notification_deliveries')->where('event_uuid', $unrelated->event_uuid)->delete();
                DB::table('empty_leg_event_outbox')->where('event_uuid', $unrelated->event_uuid)->delete();
            }
            DB::table('aircraft_availability_blocks')->where('empty_leg_id', $legId)->delete();
            DB::table('empty_leg_publications')->where('id', $publicationId)->delete();
            DB::table('empty_legs')->where('id', $legId)->delete();
            DB::table('aircraft_availability')->where('aircraft_id', $aircraftId)->delete();
            DB::table('aircraft')->where('id', $aircraftId)->delete();
            DB::table('providers')->where('id', $providerId)->delete();
            DB::table('airports')->whereIn('id', $airportIds)->delete();
            Usuario::query()->whereKey($providerUserId)->delete();
        }
    }

    public function test_two_simultaneous_generation_claims_create_only_one_document(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires PostgreSQL and process support.');
        }
        $kevinTarget = getenv('KEVIN_PGSQL_ISOLATED') === '1';
        $identity = DB::selectOne('SELECT current_database() db, current_user usr, host(inet_server_addr()) host, inet_server_port() port, current_setting(\'data_directory\') data_dir');
        if ($kevinTarget) {
            $this->assertSame('uber_aviones_kevin_test', $identity->db);
            $this->assertSame('kevin_test', $identity->usr);
            $this->assertSame(5432, (int) $identity->port);
            $this->assertSame('/var/lib/postgresql/data', $identity->data_dir);
        } else {
            $this->assertSame('empty_legs_8a_concurrency', $identity->db);
            $this->assertSame('empty_legs_concurrency_test', $identity->usr);
            $this->assertSame('127.0.0.1', $identity->host);
            $this->assertSame(55439, (int) $identity->port);
            $this->assertStringStartsWith('/tmp/skygroup-empty-leg-concurrency.', $identity->data_dir);
            $this->assertSame('1', getenv('EMPTY_LEG_CONCURRENCY_ISOLATED'));
        }

        $client = $this->client();
        $leg = $this->leg();
        $providerUserId = $leg->provider?->user_id;
        app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, 'Synthetic concurrent contract test');
        $publication = $leg->publication()->firstOrFail();
        $booking = $publication->bookings()->create([
            'folio' => (string) Str::uuid(), 'client_id' => $client->id, 'quantity' => 1, 'status' => 'confirmed',
            'unit_price_minor' => $publication->price_per_seat_minor, 'currency' => $publication->currency,
            'total_minor' => $publication->price_per_seat_minor, 'deposit_percent' => 100,
            'deposit_minor' => $publication->price_per_seat_minor, 'balance_minor' => 0, 'expires_at' => now()->addDay(),
            'paid_minor' => $publication->price_per_seat_minor, 'financial_status' => 'paid',
        ]);
        $booking->passengers()->create(['position' => 1, 'full_name' => 'Synthetic Passenger']);
        $booking->paymentAttempts()->create([
            'uuid' => (string) Str::uuid(), 'purpose' => 'full', 'status' => 'succeeded', 'currency' => $booking->currency,
            'amount_requested_minor' => $booking->total_minor, 'amount_received_minor' => $booking->total_minor,
            'amount_received_currency' => $booking->currency, 'idempotency_key_hash' => hash('sha256', 'contract-race-attempt-'.$booking->id),
            'request_fingerprint' => hash('sha256', 'contract-race-fingerprint-'.$booking->id),
            'stripe_idempotency_key' => 'contract-race-'.Str::random(24), 'stripe_status' => 'succeeded', 'paid_at' => now(),
            'financial_scope' => 'live', 'stripe_mode' => 'live', 'livemode' => true,
        ]);
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $templateCountBefore = EmptyLegContractTemplate::query()->count();
        $template = $registry->createDraft([
            'version' => 'race-'.Str::lower(Str::random(10)),
            'company_snapshot' => ['legal_name' => 'Synthetic Company', 'identification' => 'SYNTHETIC', 'contact' => 'synthetic@example.test'],
            'legal_sections' => [['title' => 'Fixture only', 'body' => 'Synthetic fixture content; no legal terms are approved by this test.']],
        ], $client->id);
        $template = $registry->submit($template, $client->id);
        $reviewer = $this->client();
        $template = $registry->approve($template, $reviewer->id, 'concurrency-fixture-reference');
        $registry->activate($template, 'live');

        $raceDirectory = sys_get_temp_dir().'/empty-leg-contract-race-'.bin2hex(random_bytes(8));
        mkdir($raceDirectory, 0700);
        $storageRoot = storage_path('framework/testing/empty-leg-contract-race-'.Str::uuid());
        mkdir($storageRoot, 0770, true);
        $processes = [];
        try {
            foreach ([1, 2] as $worker) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/empty_leg_contract_generation_worker.php')], base_path());
                $processEnvironment = [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql',
                    'DB_HOST' => (string) config('database.connections.pgsql.host'),
                    'DB_PORT' => (string) config('database.connections.pgsql.port'),
                    'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
                    'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
                    'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
                    'DB_URL' => '', 'DATABASE_URL' => '', 'CHARTER_PRIVATE_STORAGE_DRIVER' => 'local',
                ];
                $processEnvironment[$kevinTarget ? 'KEVIN_PGSQL_ISOLATED' : 'EMPTY_LEG_CONCURRENCY_ISOLATED'] = '1';
                $process->setEnv($processEnvironment);
                $process->setInput(json_encode([
                    'worker_name' => 'empty-leg-contract-worker-'.$worker.'-'.Str::random(6),
                    'booking_id' => $booking->id, 'client_id' => $client->id,
                    'idempotency_key' => 'race-worker-'.$worker.'-'.Str::random(12),
                    'ready_path' => $raceDirectory.'/ready-'.$worker, 'go_path' => $raceDirectory.'/go',
                    'storage_root' => $storageRoot,
                ], JSON_THROW_ON_ERROR));
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 15;
            while ((! file_exists($raceDirectory.'/ready-1') || ! file_exists($raceDirectory.'/ready-2')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($raceDirectory.'/ready-1');
            $this->assertFileExists($raceDirectory.'/ready-2');
            file_put_contents($raceDirectory.'/go', 'go');
            $results = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            $statuses = array_column($results, 'status_code');
            $this->assertSame(1, count(array_filter($statuses, fn ($status) => $status === 201)));
            $this->assertContains($statuses[0] === 201 ? $statuses[1] : $statuses[0], [200, 409]);
            $this->assertSame(1, EmptyLegContract::query()->where('empty_leg_booking_id', $booking->id)->count());
            $this->assertSame(1, EmptyLegContractDocument::query()->whereHas('contract', fn ($query) => $query->where('empty_leg_booking_id', $booking->id))->count());
            $events = EmptyLegContractEvent::query()->where('empty_leg_booking_id', $booking->id)->get(['event', 'reason_code', 'idempotency_key_hash']);
            $this->assertCount(2, $events, json_encode($events->toArray(), JSON_THROW_ON_ERROR));
            $this->assertDatabaseCount('empty_leg_contract_templates', $templateCountBefore + 1);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            $contractIds = EmptyLegContract::query()->where('empty_leg_booking_id', $booking->id)->pluck('id');
            EmptyLegContractEvent::query()->where('empty_leg_booking_id', $booking->id)->delete();
            EmptyLegContractDocument::query()->whereIn('contract_id', $contractIds)->delete();
            EmptyLegContract::query()->whereIn('id', $contractIds)->delete();
            EmptyLegContractTemplate::query()->whereKey($template->id)->delete();
            EmptyLegPaymentAttempt::query()->where('booking_id', $booking->id)->delete();
            $booking->passengers()->delete();
            $publicationId = $booking->publication_id;
            $bookingId = (int) $booking->id;
            $booking->delete();
            $legId = $leg->id;
            $aircraftId = $leg->aircraft_id;
            $providerId = $leg->provider_id;
            $airportIds = [$leg->origin_airport_id, $leg->destination_airport_id];
            $this->deleteSyntheticOutboxEvents((int) $legId, (int) $publicationId, [$bookingId]);
            DB::table('aircraft_availability_blocks')->where('empty_leg_id', $legId)->delete();
            DB::table('empty_leg_publications')->where('id', $publicationId)->delete();
            DB::table('empty_legs')->where('id', $legId)->delete();
            DB::table('aircraft_availability')->where('aircraft_id', $aircraftId)->delete();
            DB::table('aircraft')->where('id', $aircraftId)->delete();
            DB::table('providers')->where('id', $providerId)->delete();
            DB::table('airports')->whereIn('id', $airportIds)->delete();
            if ($providerUserId !== null) Usuario::query()->whereKey($providerUserId)->delete();
            Usuario::query()->whereKey($client->id)->delete();
            Usuario::query()->whereKey($reviewer->id)->delete();
            File::deleteDirectory($raceDirectory);
            File::deleteDirectory($storageRoot);
        }
    }

    /** Delete outbox rows only when their aggregate IDs belong to this fixture. */
    private function deleteSyntheticOutboxEvents(int $legId, int $publicationId, array $bookingIds): array
    {
        $events = DB::table('empty_leg_event_outbox')->where(function ($scope) use ($legId, $publicationId, $bookingIds): void {
            $scope->where(fn ($query) => $query->where('aggregate_type', 'empty_leg')->where('aggregate_id', $legId))
                ->orWhere(fn ($query) => $query->where('aggregate_type', 'publication')->where('aggregate_id', $publicationId));
            if ($bookingIds !== []) {
                $scope->orWhere(fn ($query) => $query->where('aggregate_type', 'booking')->whereIn('aggregate_id', $bookingIds));
            }
        })->get(['event_uuid', 'event_type', 'aggregate_type', 'aggregate_id']);

        foreach ($events as $event) {
            $validScope = ($event->aggregate_type === 'empty_leg' && (int) $event->aggregate_id === $legId)
                || ($event->aggregate_type === 'publication' && (int) $event->aggregate_id === $publicationId)
                || ($event->aggregate_type === 'booking' && in_array((int) $event->aggregate_id, $bookingIds, true));
            if (! $validScope || ! str_starts_with((string) $event->event_type, 'empty_legs.')) {
                throw new \RuntimeException('Refusing to delete an outbox event outside the synthetic fixture scope.');
            }
        }

        $uuids = $events->pluck('event_uuid')->map(fn ($uuid) => (string) $uuid)->all();
        if ($uuids !== []) {
            DB::table('empty_leg_notification_deliveries')->whereIn('event_uuid', $uuids)->delete();
            $deleted = DB::table('empty_leg_event_outbox')->whereIn('event_uuid', $uuids)->delete();
            if ($deleted !== count($uuids)) {
                throw new \RuntimeException('Outbox cleanup did not remove exactly the recorded synthetic event UUIDs.');
            }
        }

        return $uuids;
    }
}
