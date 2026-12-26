<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use App\Modelos\Usuario;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmptyLegA1FixtureCommandTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dry_run_verifies_the_authorized_a1_baseline_without_writing(): void
    {
        [$exit, $output] = $this->callCommand(['action' => 'dry-run']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('A1 target, ledger, schema and authorized baseline verified', $output);
        $this->assertStringNotContainsString('password', strtolower($output));
    }

    public function test_create_is_refused_without_both_explicit_write_gates(): void
    {
        $previous = getenv('EMPTY_LEG_A1_FIXTURES');
        putenv('EMPTY_LEG_A1_FIXTURES');
        try {
            [$exit, $output] = $this->callCommand(['action' => 'create']);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('Writes require --execute and EMPTY_LEG_A1_FIXTURES=1', $output);
        } finally {
            if ($previous === false) putenv('EMPTY_LEG_A1_FIXTURES'); else putenv('EMPTY_LEG_A1_FIXTURES='.$previous);
        }
    }

    public function test_wrong_database_host_is_refused_before_connection_identity_query(): void
    {
        config(['database.connections.pgsql.host' => 'localhost']);
        [$exit, $output] = $this->callCommand(['action' => 'dry-run']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('A1 fixture guard rejected the configured PostgreSQL target', $output);
    }

    public function test_cleanup_rolls_back_on_controlled_failure_then_retries_and_is_idempotent(): void
    {
        $preexistingIds = Usuario::query()->pluck('id')->all();
        [$batch, $user, $path, $token, $documentPath] = $this->makeSyntheticManifest();
        $armed = true;
        DB::listen(function ($query) use (&$armed): void {
            if ($armed && str_starts_with(strtolower(ltrim($query->sql)), 'delete from "users"')) {
                $armed = false;
                throw new \RuntimeException('controlled rollback test');
            }
        });

        try {
            [$failed, $failureOutput] = $this->callAuthorizedCommand(['action' => 'clean', '--execute' => true, '--batch' => $batch]);
            $this->assertSame(1, $failed, $failureOutput);
            $this->assertDatabaseHas('users', ['id' => $user->id]);
            $this->assertDatabaseHas('api_tokens', ['id' => $token, 'user_id' => $user->id]);
            $this->assertTrue(Storage::disk('charter_private')->exists($documentPath));
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('cleanup_pending', $manifest['state']);
            $this->assertSame('RuntimeException', $manifest['cleanup_failure']['class']);

            [$retried, $retryOutput] = $this->callAuthorizedCommand(['action' => 'clean', '--execute' => true, '--batch' => $batch]);
            $this->assertSame(0, $retried, $retryOutput);
            $this->assertDatabaseMissing('users', ['id' => $user->id]);
            $this->assertDatabaseMissing('api_tokens', ['id' => $token]);
            $this->assertFalse(Storage::disk('charter_private')->exists($documentPath));
            foreach ($preexistingIds as $id) $this->assertDatabaseHas('users', ['id' => $id]);

            [$again, $againOutput] = $this->callAuthorizedCommand(['action' => 'clean', '--execute' => true, '--batch' => $batch]);
            $this->assertSame(0, $again, $againOutput);
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('cleaned', $manifest['state']);
            $this->assertSame(3, $manifest['cleanup_attempts']);
        } finally {
            @unlink($path);
            @unlink($path.'.tmp');
            Storage::disk('charter_private')->delete($documentPath);
        }
    }

    private function makeSyntheticManifest(): array
    {
        $batch = (string) Str::uuid();
        $token = str_replace('-', '', $batch);
        $user = Usuario::query()->create([
            'name' => 'A1 Fixture Cleanup Test',
            'email' => 'a1.client.'.$token.'@example.test',
            'password' => Hash::make(Str::random(32)),
            'role' => 'client',
            'status' => 'active',
        ]);
        $directory = sys_get_temp_dir().'/skygroup-empty-legs-a1-fixtures';
        if (! is_dir($directory)) mkdir($directory, 0700, true);
        chmod($directory, 0700);
        $path = $directory.'/'.$batch.'.json';
        $documentPath = 'testing/a1-fixture-'.$token.'.pdf';
        Storage::disk('charter_private')->put($documentPath, '%PDF-1.4 synthetic fixture cleanup test');
        $manifest = [
            'format' => 1,
            'batch' => $batch,
            'state' => 'ready',
            'database_identity' => \App\Servicios\Testing\A1PreparedFixtureGuard::identity(),
            'accounts' => ['client' => ['user_id' => $user->id]],
            'provider_ids' => [], 'airport_ids' => [], 'aircraft_ids' => [],
            'empty_leg_ids' => [], 'publication_ids' => [], 'booking_ids' => [],
            'payment_attempt_ids' => [], 'refund_ids' => [], 'template_ids' => [],
            'contract_ids' => [], 'document_ids' => [], 'document_paths' => [$documentPath],
            'outbox_events' => [], 'scenario_ids' => [], 'synthetic_only' => true,
        ];
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        $apiToken = DB::table('api_tokens')->insertGetId([
            'user_id' => $user->id,
            'name' => 'a1-fixture-cleanup-test',
            'token' => hash('sha256', Str::random(48)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$batch, $user, $path, $apiToken, $documentPath];
    }

    private function callAuthorizedCommand(array $parameters): array
    {
        $previous = getenv('EMPTY_LEG_A1_FIXTURES');
        putenv('EMPTY_LEG_A1_FIXTURES=1');
        try {
            return $this->callCommand($parameters);
        } finally {
            if ($previous === false) putenv('EMPTY_LEG_A1_FIXTURES'); else putenv('EMPTY_LEG_A1_FIXTURES='.$previous);
        }
    }

    private function callCommand(array $parameters): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call('skygroup:empty-legs-a1-fixtures', $parameters, $output);

        return [$exit, $output->fetch()];
    }
}
