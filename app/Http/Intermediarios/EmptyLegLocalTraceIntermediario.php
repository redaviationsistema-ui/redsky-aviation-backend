<?php

namespace App\Http\Intermediarios;

use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\IdempotencyKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Local-only request trace for the 8A.3.1 identity/TTL investigation. */
class EmptyLegLocalTraceIntermediario
{
    public function handle(Request $request, Closure $next)
    {
        $connection = config('database.connections.pgsql');
        $host = trim(explode(';', (string) ($connection['host'] ?? ''))[0]);
        $database = (string) ($connection['database'] ?? '');
        $enabled = app()->environment('testing')
            && filter_var(env('EMPTY_LEG_8A3_TRACE', false), FILTER_VALIDATE_BOOL)
            && DB::getDriverName() === 'pgsql'
            && $host === '127.0.0.1'
            && (string) ($connection['port'] ?? '') === '5432'
            && in_array($database, ['empty_legs_8a_tests', 'empty_legs_8a1_profile'], true)
            && ! filled(env('DB_URL')) && ! filled(env('DATABASE_URL'));

        if (! $enabled) {
            return $next($request);
        }

        $requestId = (string) $request->header('X-Empty-Leg-Request-ID', '');
        if (! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $requestId)) {
            $requestId = (string) Str::uuid();
        }
        $runId = (string) $request->header('X-Empty-Leg-Test-Run', '');
        if (! preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $runId)) {
            $runId = 'unassigned';
        }
        $source = (string) $request->header('X-Empty-Leg-Test-Source', 'unknown');
        if (! in_array($source, ['flutter', 'local_driver', 'http_harness', 'fixture_preparer'], true)) {
            $source = 'unknown';
        }

        $user = $request->user();
        $userId = $user?->getAuthIdentifier();
        $profileId = $user?->profile?->getKey();
        $routeLegId = $request->route('leg');
        $routeBookingId = $request->route('booking');
        $quantity = $request->isMethod('post') && $request->is('api/v1/client/empty-legs/*/bookings')
            ? $request->input('quantity')
            : null;
        $rawIdempotencyKey = (string) $request->header('Idempotency-Key', '');
        $idempotencyFingerprint = $rawIdempotencyKey === '' ? null : hash('sha256', $rawIdempotencyKey);
        $isCreate = $request->isMethod('post') && $request->is('api/v1/client/empty-legs/*/bookings');
        $existingKey = $isCreate && $userId !== null && $rawIdempotencyKey !== ''
            ? IdempotencyKey::query()->where('user_id', $userId)
                ->where('operation', 'empty_leg_booking.create')
                ->where('idempotency_key', $rawIdempotencyKey)->exists()
            : false;

        $response = $next($request);
        $body = json_decode((string) $response->getContent(), true);
        $body = is_array($body) ? $body : [];
        $responseUser = data_get($body, 'user.id', data_get($body, 'data.user.id'));
        $effectiveUserId = $userId ?? $responseUser;
        $bookingId = data_get($body, 'booking.id', $routeBookingId);
        $booking = is_numeric($bookingId) ? EmptyLegBooking::query()->find((int) $bookingId) : null;
        $legId = is_numeric($routeLegId) ? (int) $routeLegId : null;
        $publicationId = $booking?->publication_id;
        if ($publicationId === null && $legId !== null) {
            $publicationId = EmptyLeg::query()->with('publication')->find($legId)?->publication?->getKey();
        }
        $disposition = $existingKey ? 'replay_or_conflict' : ($response->getStatusCode() === 201 && $isCreate ? 'created' : 'no_create');

        $trace = [
            'run_id' => $runId,
            'request_id' => $requestId,
            'source' => $source,
            'method' => $request->method(),
            'path' => $request->path(),
            'timestamp_utc' => now('UTC')->toIso8601ZuluString(),
            'authenticated_user_id' => $userId,
            'resolved_profile_id' => $profileId,
            'response_user_id' => $responseUser,
            'empty_leg_id' => $legId,
            'publication_id' => $publicationId,
            'requested_quantity' => is_numeric($quantity) ? (int) $quantity : null,
            'booking_id' => $booking?->id ?? (is_numeric($bookingId) ? (int) $bookingId : null),
            'persisted_owner_user_id' => $booking?->client_id,
            'persisted_quantity' => $booking?->quantity,
            'persisted_status' => $booking?->status?->value ?? $booking?->status,
            'idempotency_fingerprint' => $idempotencyFingerprint,
            'idempotency_disposition' => $disposition,
            'http_status' => $response->getStatusCode(),
        ];

        Log::channel('single')->info('empty_legs_local_trace', $trace);
        $response->headers->set('X-Empty-Leg-Request-ID', $requestId);

        return $response;
    }
}
