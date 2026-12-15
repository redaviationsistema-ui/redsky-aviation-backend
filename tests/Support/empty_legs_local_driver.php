<?php

declare(strict_types=1);

/*
 * Local integration-test coordinator. Start only with PHP's built-in server bound
 * to 127.0.0.1. It is not registered as a Laravel route and refuses every host,
 * database, fixture or environment outside the explicit local test allowlist.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$respond = static function (int $status, string $body = ''): never {
    http_response_code($status);
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    if ($body !== '') {
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
    }
    exit;
};

try {
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (! in_array($remote, ['127.0.0.1', '::1'], true) || PHP_SAPI !== 'cli-server') {
        $respond(403);
    }
    if ((string) getenv('APP_ENV') !== 'testing' || (string) getenv('APP_ENV') === 'production') {
        $respond(503);
    }

    $driverKey = (string) getenv('EMPTY_LEG_LOCAL_DRIVER_KEY');
    $fixturePath = (string) getenv('EMPTY_LEG_LOCAL_FIXTURE_FILE');
    $apiBase = rtrim((string) getenv('EMPTY_LEG_LOCAL_API_BASE'), '/');
    if (strlen($driverKey) < 32 || $fixturePath === '' || $apiBase !== 'http://127.0.0.1:8765/api/v1') {
        $respond(503);
    }
    if (! hash_equals($driverKey, (string) ($_SERVER['HTTP_X_EMPTY_LEG_LOCAL_DRIVER_KEY'] ?? ''))) {
        $respond(403);
    }

    $backendRoot = dirname(__DIR__, 2);
    require_once $backendRoot.'/vendor/autoload.php';
    $app = require $backendRoot.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $connection = config('database.connections.pgsql');
    $host = trim(explode(';', (string) ($connection['host'] ?? ''))[0]);
    if (! app()->environment('testing') || app()->configurationIsCached()
        || DB::getDriverName() !== 'pgsql' || $host !== '127.0.0.1'
        || (string) ($connection['port'] ?? '') !== '5432'
        || ! in_array((string) ($connection['database'] ?? ''), ['empty_legs_8a_tests', 'empty_legs_8a1_profile'], true)
        || (string) ($connection['username'] ?? '') !== 'sky_legs_7a_local'
        || filled($connection['url'] ?? null) || filled(env('DATABASE_URL')) || filled(env('DB_URL'))
        || strtoupper((string) data_get(DB::selectOne("SELECT current_setting('TimeZone') AS timezone"), 'timezone')) !== 'UTC'
        || DB::connection()->getDatabaseName() !== (string) ($connection['database'] ?? '')) {
        $respond(503);
    }

    $privateRoot = realpath(storage_path('app/private'));
    $realFixture = realpath($fixturePath);
    if (! $privateRoot || ! $realFixture || ! str_starts_with($realFixture, $privateRoot.DIRECTORY_SEPARATOR)
        || ! preg_match('/^empty-legs-8a[13]-[a-f0-9-]{36}\.json$/', basename($realFixture))
        || (fileperms($realFixture) & 0077) !== 0) {
        $respond(503);
    }
    $fixture = json_decode((string) file_get_contents($realFixture), true, 512, JSON_THROW_ON_ERROR);
    if (($fixture['synthetic_only'] ?? false) !== true
        || ($fixture['environment'] ?? null) !== 'testing'
        || ($fixture['database'] ?? null) !== (string) ($connection['database'] ?? '')
        || ! in_array(($fixture['scenario'] ?? null), ['listing', 'bookings', '8a3-ttl'], true)
        || empty($fixture['empty_leg_id']) || empty($fixture['provider_id'])) {
        $respond(503);
    }
    if (($fixture['scenario'] === '8a3-ttl' && $fixture['database'] !== 'empty_legs_8a1_profile')
        || ($fixture['scenario'] !== '8a3-ttl' && $fixture['database'] !== 'empty_legs_8a_tests')) {
        $respond(503);
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($method !== 'GET' || ! is_string($path) || ! preg_match('#^/([a-z-]+)$#', $path, $match)
        || isset($_GET) && $_GET !== []) {
        $respond(404);
    }
    $stage = $match[1];
    $listingStages = ['catalogo', 'detalle', 'pause', 'pausado', 'resume', 'cancel', 'cancelado'];
    $bookingStages = ['catalogo', 'pasajeros', 'resumen', 'cliente-b', 'liberacion', 'vencimiento', 'vuelo', 'perdida', 'pause', 'cancel', 'cancelado', 'historial'];
    $ttlStages = ['catalogo', 'ttl-held', 'ttl-expired', 'ttl-client-b'];
    $allowed = $fixture['scenario'] === 'listing' ? $listingStages : ($fixture['scenario'] === '8a3-ttl' ? $ttlStages : $bookingStages);
    if (! in_array($stage, $allowed, true)) {
        $respond(404);
    }

    $accounts = $fixture['accounts'];
    $account = static function (string $role, string $label = 'A') use ($accounts): array {
        foreach ($accounts as $candidate) {
            if (($candidate['role'] ?? null) === $role && ($candidate['label'] ?? null) === $label) {
                return $candidate;
            }
        }
        throw new RuntimeException('fixture_account_missing');
    };

    $traceSequence = 0;
    $api = static function (string $method, string $path, ?array $payload = null, ?string $token = null, ?string $idempotencyKey = null) use ($apiBase, $fixture, &$traceSequence): array {
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ((string) getenv('EMPTY_LEG_8A3_TRACE') === '1') {
            $traceSequence++;
            $headers[] = 'X-Empty-Leg-Test-Source: local_driver';
            $headers[] = 'X-Empty-Leg-Test-Run: '.$fixture['batch'];
            $headers[] = 'X-Empty-Leg-Request-ID: '.$fixture['batch'].'-driver-'.$traceSequence;
        }
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer '.$token;
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: '.$idempotencyKey;
        }
        $options = ['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'timeout' => 15,
            'protocol_version' => 1.1,
        ]];
        if ($payload !== null) {
            $options['http']['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        $context = stream_context_create($options);
        $body = file_get_contents($apiBase.$path, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $statusMatch)) {
                $status = (int) $statusMatch[1];
            }
        }
        $decoded = is_string($body) && $body !== '' ? json_decode($body, true) : null;

        return [$status, is_array($decoded) ? $decoded : [], $responseHeaders];
    };
    $tokenFor = static function (string $role, string $label = 'A') use ($account, $api): string {
        $credentials = $account($role, $label);
        [$status, $body] = $api('POST', '/auth/login', [
            'email' => $credentials['email'],
            'password' => $credentials['password'],
        ]);
        if ($status !== 200 || ! is_string($body['token'] ?? null)) {
            throw new RuntimeException('local_api_test_login_failed_'.$status);
        }

        return $body['token'];
    };
    $expect = static function (bool $ok, string $code): void {
        if (! $ok) {
            throw new RuntimeException($code);
        }
    };
    $legId = (int) $fixture['empty_leg_id'];
    $providerToken = null;
    $clientToken = null;
    $clientBToken = null;
    $catalogLeg = static function (string $token) use ($api, $legId): ?array {
        [$status, $body] = $api('GET', '/client/empty-legs', null, $token);
        if ($status !== 200) {
            throw new RuntimeException('local_api_catalog_failed_'.$status);
        }
        foreach (($body['empty_legs'] ?? []) as $leg) {
            if ((int) ($leg['id'] ?? 0) === $legId) {
                return $leg;
            }
        }

        return null;
    };
    $clientBookings = static function (string $token) use ($api, $legId): array {
        [$status, $body] = $api('GET', '/client/empty-leg-bookings', null, $token);
        if ($status !== 200) {
            throw new RuntimeException('local_api_bookings_failed_'.$status);
        }

        return array_values(array_filter($body['bookings']['data'] ?? [], fn ($booking) => (int) data_get($booking, 'empty_leg.id') === $legId));
    };

    if ($fixture['scenario'] === '8a3-ttl') {
        $clientToken = $tokenFor('client');
        $clientBToken = $tokenFor('client', 'B');
        if ($stage === 'catalogo') {
            $expect($clientBookings($clientToken) === [] && $clientBookings($clientBToken) === [], 'ttl_catalog_stage_created_or_found_booking');
            $leg = $catalogLeg($clientToken);
            $expect($leg !== null && data_get($leg, 'publication.status') === 'published'
                && (int) data_get($leg, 'publication.offered_seats') === 3
                && (int) data_get($leg, 'publication.available_seats') === 3, 'ttl_catalog_inventory_not_clean');
        } elseif ($stage === 'ttl-held') {
            $rows = $clientBookings($clientToken);
            $active = array_values(array_filter($rows, fn ($row) => $row['status'] === 'held'));
            $quantity = array_sum(array_map(fn ($row) => (int) $row['quantity'], $active));
            usort($rows, fn ($a, $b) => (int) $b['id'] <=> (int) $a['id']);
            $held = $rows[0] ?? null;
            $expect(count($active) === 1 && $held !== null && $held['status'] === 'held'
                && (int) $held['quantity'] === 2 && $quantity === 2, 'ttl_single_two_seat_hold_not_created_by_flutter');
        } elseif ($stage === 'ttl-expired') {
            // The read-side booking list may omit a hold as soon as its wall-clock
            // deadline passes. Read the exact synthetic client's row from this
            // allowlisted local profile so the scheduler can perform the expiry.
            $candidate = DB::table('empty_leg_bookings')
                ->where('publication_id', (int) $fixture['publication_id'])
                ->where('client_id', (int) $account('client')['user_id'])
                ->where('quantity', 2)
                ->orderByDesc('id')
                ->first();
            $held = $candidate === null ? null : (array) $candidate;
            $expect($held !== null && in_array($held['status'], ['held', 'expired'], true)
                && Carbon\CarbonImmutable::parse($held['expires_at'])->isPast(), 'ttl_initial_hold_missing');
            $exit = Artisan::call('skygroup:expire-empty-leg-bookings');
            $expect($exit === 0, 'ttl_scheduler_failed');
            [$status, $detail] = $api('GET', '/client/empty-leg-bookings/'.(int) $held['id'], null, $clientToken);
            $expect($status === 200 && data_get($detail, 'booking.status') === 'expired', 'ttl_scheduler_did_not_persist_expiry');
            $expect(Carbon\CarbonImmutable::parse($held['expires_at'])->isPast(), 'ttl_hold_expiration_not_reached');
            [$status] = $api('POST', '/client/empty-leg-bookings/'.(int) $held['id'].'/payment-intents', ['purpose' => 'deposit'], $clientToken, '8a3-expired-'.bin2hex(random_bytes(12)));
            $expect($status === 409, 'expired_payment_not_rejected_'.$status);
            $leg = $catalogLeg($clientToken);
            $expect((int) data_get($leg, 'publication.available_seats') === 3, 'ttl_inventory_not_released');
            if (config('empty_legs.notifications_enabled')) {
                Artisan::call('skygroup:process-empty-leg-notifications', ['--limit' => 100]);
                Artisan::call('queue:work', ['--queue' => 'empty-legs-notifications', '--stop-when-empty' => true, '--tries' => 1]);
                [$notifyStatus, $notify] = $api('GET', '/client/empty-leg-notifications?per_page=100', null, $clientToken);
                $items = data_get($notify, 'notifications.data', []);
                $expect($notifyStatus === 200 && collect($items)->contains(fn ($row) => $row['type'] === 'empty_legs.booking.expired' && (int) data_get($row, 'payload.booking_id', data_get($row, 'data.booking_id')) === (int) $held['id']), 'ttl_internal_notification_missing');
            }
        } elseif ($stage === 'ttl-client-b') {
            $rows = $clientBookings($clientBToken);
            $held = collect($rows)->first(fn ($booking) => $booking['status'] === 'held' && (int) $booking['quantity'] === 2);
            if ($held === null) {
                [$createStatus, $created] = $api('POST', '/client/empty-legs/'.$legId.'/bookings', ['quantity' => 2], $clientBToken, '8a3-client-b-'.bin2hex(random_bytes(12)));
                $expect($createStatus === 201, 'client_b_released_inventory_reservation_failed_'.$createStatus);
                $held = data_get($created, 'booking');
            }
            $expect($held !== null, 'client_b_did_not_reserve_released_seats');
            $leg = $catalogLeg($clientBToken);
            $expect((int) data_get($leg, 'publication.available_seats') === 1, 'ttl_released_inventory_oversold');
        } else {
            $respond(404, 'unsupported_ttl_stage');
        }
        $respond(200);
    }

    if ($stage === 'catalogo') {
        $providerToken = $tokenFor('provider');
        if ($fixture['scenario'] === 'bookings') {
            [$status] = $api('POST', '/operator/empty-legs/'.$legId.'/publish', null, $providerToken);
            $expect($status === 200, 'provider_publish_failed_'.$status);
        }
        $clientToken = $tokenFor('client');
        $leg = $catalogLeg($clientToken);
        $expect($leg !== null && data_get($leg, 'publication.status') === 'published', 'published_leg_missing_from_real_catalog');
        $expect((int) data_get($leg, 'publication.offered_seats') === 3
            && (int) data_get($leg, 'publication.available_seats') === 3
            && (int) data_get($leg, 'publication.price_per_seat_minor') === 245000, 'catalog_inventory_or_price_mismatch');
        $respond(200);
    }

    if ($fixture['scenario'] === 'listing') {
        $providerToken = $tokenFor('provider');
        $clientToken = $tokenFor('client');
        if ($stage === 'detalle') {
            [$status, $body] = $api('GET', '/client/empty-legs/'.$legId, null, $clientToken);
            $expect($status === 200 && (int) data_get($body, 'empty_leg.id') === $legId, 'client_detail_failed');
        } elseif ($stage === 'pause') {
            [$status] = $api('POST', '/operator/empty-legs/'.$legId.'/pause', null, $providerToken);
            $expect($status === 200, 'provider_pause_failed_'.$status);
        } elseif ($stage === 'pausado') {
            $expect($catalogLeg($clientToken) === null, 'paused_leg_still_visible');
            [$status, $body] = $api('GET', '/operator/empty-legs/'.$legId, null, $providerToken);
            $expect($status === 200 && data_get($body, 'empty_leg.publication.status') === 'paused', 'provider_pause_state_mismatch');
        } elseif ($stage === 'resume') {
            [$status] = $api('POST', '/operator/empty-legs/'.$legId.'/publish', null, $providerToken);
            $expect($status === 200, 'provider_resume_failed_'.$status);
        } elseif ($stage === 'cancel') {
            [$status] = $api('POST', '/operator/empty-legs/'.$legId.'/cancel', ['reason' => 'Cierre de integration_test local'], $providerToken);
            $expect($status === 200, 'provider_cancel_failed_'.$status);
        } elseif ($stage === 'cancelado') {
            $expect($catalogLeg($clientToken) === null, 'cancelled_leg_still_visible');
            [$status] = $api('GET', '/client/empty-legs/'.$legId, null, $clientToken);
            $expect($status === 404, 'cancelled_detail_not_404_'.$status);
        }
        $respond(200);
    }

    $clientToken = $tokenFor('client');
    $clientBToken = $tokenFor('client', 'B');
    $providerToken = $tokenFor('provider');
    $rows = $clientBookings($clientToken);
    usort($rows, fn ($a, $b) => (int) $b['id'] <=> (int) $a['id']);
    $latest = $rows[0] ?? null;
    if ($stage === 'pasajeros') {
        $expect($latest !== null && $latest['status'] === 'held' && (int) $latest['quantity'] === 2, 'two_seat_hold_missing');
    } elseif ($stage === 'resumen') {
        $bookingId = (int) ($latest['id'] ?? 0);
        [$status, $detail] = $api('GET', '/client/empty-leg-bookings/'.$bookingId, null, $clientToken);
        $expect($status === 200 && (int) data_get($detail, 'booking.total_minor') === 490000
            && (int) data_get($detail, 'booking.deposit_minor') === 245000
            && count(data_get($detail, 'booking.passengers', [])) === 2, 'booking_summary_or_passengers_mismatch');
    } elseif ($stage === 'cliente-b') {
        $bookingId = (int) ($latest['id'] ?? 0);
        [$status] = $api('GET', '/client/empty-leg-bookings/'.$bookingId, null, $clientBToken);
        $expect($status === 404, 'foreign_client_booking_not_404_'.$status);
    } elseif ($stage === 'liberacion') {
        $leg = $catalogLeg($clientToken);
        $expect($leg !== null && (int) data_get($leg, 'publication.available_seats') === 3, 'cancelled_hold_did_not_release_seats');
    } elseif ($stage === 'vencimiento') {
        $expect(! collect($clientBookings($clientToken))->contains(fn ($booking) => $booking['status'] === 'held'), 'unexpected_live_hold_after_cancel');
    } elseif ($stage === 'vuelo') {
        $respond(200, (string) $legId);
    } elseif ($stage === 'perdida') {
        $respond(200);
    } elseif ($stage === 'pause') {
        [$status] = $api('POST', '/operator/empty-legs/'.$legId.'/pause', null, $providerToken);
        $expect($status === 200, 'provider_pause_with_hold_failed_'.$status);
    } elseif ($stage === 'cancel') {
        $expect($latest !== null && $latest['status'] === 'held', 'booking_not_held_before_ui_cancel');
        [$status, $body] = $api('POST', '/client/empty-leg-bookings/'.(int) $latest['id'].'/cancel', [
            'reason' => 'Cancelación coordinada del integration_test local',
        ], $clientToken);
        $expect($status === 200 && data_get($body, 'booking.status') === 'cancelled', 'client_cancel_api_failed_'.$status);
    } elseif ($stage === 'cancelado') {
        $expect($latest !== null && $latest['status'] === 'cancelled', 'client_booking_not_cancelled');
    } elseif ($stage === 'historial') {
        $expect(collect($clientBookings($clientToken))->contains(fn ($booking) => $booking['status'] === 'cancelled'), 'cancelled_booking_missing_from_history');
    }
    $respond(200);
} catch (Throwable $failure) {
    error_log('Empty Legs local driver rejected stage: '.$failure->getMessage());
    $respond(409, 'local_integration_stage_failed:'.$failure->getMessage());
}
