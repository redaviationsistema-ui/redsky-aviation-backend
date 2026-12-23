<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Servicios\Administracion\AdminAuditServicio;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Creates synthetic Charter records only; it never opens a payment or emits external effects. */
class CharterTestFixtureGenerator
{
    public function create(Usuario $actor, array $input, string $idempotencyKey, ?string $ip = null, ?string $agent = null): array
    {
        if (! (bool) config('charter_payments.test_fixtures_enabled')) {
            throw new ServiceUnavailableHttpException(null, 'CHARTER_TEST_FIXTURES_DISABLED');
        }
        if (! Schema::hasTable('charter_test_payment_authorizations')
            || ! Schema::hasColumn('flight_requests', 'is_test')
            || ! Schema::hasColumn('flight_requests', 'fixture_fingerprint')
            || ! Schema::hasColumn('reservations', 'is_test')
            || ! Schema::hasColumn('reservation_contracts', 'is_test')) {
            throw new ServiceUnavailableHttpException(null, 'CHARTER_TEST_FIXTURE_SCHEMA_UNAVAILABLE');
        }

        $client = Usuario::query()->findOrFail((int) $input['client_id']);
        abort_unless(in_array(strtolower((string) $client->role), ['client', 'cliente'], true), 422, 'CHARTER_TEST_FIXTURE_CLIENT_REQUIRED');
        abort_unless(strtolower((string) $client->status) === 'active', 403, 'CHARTER_TEST_FIXTURE_CLIENT_INACTIVE');
        $key = trim($idempotencyKey);
        abort_unless(strlen($key) >= 8 && strlen($key) <= 200, 422, 'CHARTER_TEST_FIXTURE_IDEMPOTENCY_KEY_INVALID');
        $canonical = [
            'client_id' => (int) $client->id,
            'origin' => strtoupper(trim($input['origin'])),
            'destination' => strtoupper(trim($input['destination'])),
            'departure_at' => \Illuminate\Support\Carbon::parse($input['departure_at'])->utc()->toIso8601String(),
            'passengers' => (int) $input['passengers'],
            'amount_minor' => (int) $input['amount_minor'],
            'currency' => strtoupper($input['currency']),
            'reason' => trim($input['reason']),
        ];
        $fingerprint = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $storedKey = 'ctf_'.hash('sha256', $client->id.'|'.$key);

        try {
            return DB::transaction(function () use ($actor, $client, $canonical, $fingerprint, $storedKey, $ip, $agent) {
                if (config('financial_environment.environment') === 'demo') {
                    app(CharterDemoPaymentPrincipal::class)->authorization();
                } else {
                    $authorization = CharterTestPaymentAuthorization::query()->where('user_id', $client->id)
                        ->lockForUpdate()->first();
                    abort_unless($authorization && $authorization->active, 403, 'CHARTER_TEST_ACCOUNT_NOT_AUTHORIZED');
                }

                $existing = SolicitudVuelo::query()->where('client_id', $client->id)->where('idempotency_key', $storedKey)->first();
                if ($existing) {
                    if (! hash_equals((string) $existing->fixture_fingerprint, $fingerprint) || ! $existing->is_test) {
                        throw new ConflictHttpException('CHARTER_TEST_FIXTURE_IDEMPOTENCY_CONFLICT');
                    }
                    return $this->responseFor($existing, true);
                }

                $suffix = substr(hash('sha256', $storedKey), 0, 20);
                $providerUser = Usuario::query()->create([
                    'name' => 'Synthetic Charter Provider '.$suffix,
                    'email' => 'charter-test-provider-'.$suffix.'@example.invalid',
                    'password' => Hash::make(Str::random(64)), 'role' => 'provider', 'status' => 'inactive',
                ]);
                $provider = Proveedor::query()->create([
                    'user_id' => $providerUser->id, 'company_name' => 'Synthetic Charter Provider '.$suffix,
                    'commercial_name' => 'Synthetic Charter Provider '.$suffix,
                    'approval_status' => 'suspended', 'notes' => 'Synthetic TEST fixture; not eligible for commercial operations.',
                ]);
                $provider->forceFill(['is_test' => true])->save();

                $aircraft = $provider->aircraft()->create([
                    'model' => 'Synthetic TEST aircraft', 'registration' => 'TST-'.strtoupper(substr($suffix, 0, 12)),
                    'capacity' => $canonical['passengers'], 'base_airport' => $canonical['origin'],
                    'hourly_rate' => 0, 'currency' => $canonical['currency'], 'status' => 'inactive',
                ]);
                $aircraft->forceFill(['is_test' => true])->save();
                $amount = number_format($canonical['amount_minor'] / 100, 2, '.', '');

                $flight = SolicitudVuelo::query()->create([
                    'client_id' => $client->id, 'idempotency_key' => $storedKey,
                    'assigned_provider_id' => $provider->id, 'assigned_aircraft_id' => $aircraft->id,
                    'assigned_aircraft_model' => $aircraft->model,
                    'origin' => $canonical['origin'], 'destination' => $canonical['destination'],
                    'departure_datetime' => $canonical['departure_at'], 'departure_date' => substr($canonical['departure_at'], 0, 10),
                    'passengers' => $canonical['passengers'], 'trip_type' => 'one_way', 'aircraft_type' => 'synthetic_test',
                    'base_price' => $amount, 'operational_fee' => '0.00', 'priority_price' => '0.00', 'final_price' => $amount,
                    'currency' => $canonical['currency'], 'pricing_formula_version' => 'charter_test_fixture_v1',
                    'pricing_context' => ['flight_cost' => 0, 'total_amount' => $amount, 'selected_card_price' => $amount,
                        'total' => $amount, 'final_price' => $amount, 'currency' => $canonical['currency'], 'synthetic' => true],
                    'payment_method' => 'stripe', 'payment_status' => 'pending', 'status' => 'reserved', 'workflow_status' => 'payment_pending',
                ]);
                $flight->forceFill(['is_test' => true, 'fixture_fingerprint' => $fingerprint])->save();
                $quote = Cotizacion::query()->create([
                    'flight_request_id' => $flight->id, 'aircraft_id' => $aircraft->id, 'provider_id' => $provider->id,
                    'subtotal' => $amount, 'taxes' => '0.00', 'fees' => '0.00', 'total' => $amount,
                    'currency' => $canonical['currency'], 'provider_notes' => 'Synthetic TEST quote.', 'status' => 'accepted',
                ]);
                $quote->forceFill(['is_test' => true])->save();
                $reservation = Reserva::query()->create([
                    'client_id' => $client->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
                    'flight_request_id' => $flight->id, 'quote_id' => $quote->id,
                    'reservation_code' => 'CTF-'.strtoupper(substr($suffix, 0, 16)), 'status' => 'pending_payment',
                    'total_amount' => $amount, 'currency' => $canonical['currency'],
                ]);
                $reservation->forceFill(['is_test' => true])->save();
                app(CommercialSnapshotService::class)->persistIfMissing($reservation);
                $snapshot = $reservation->commercial_snapshot;
                $contract = ContratoReserva::query()->create([
                    'reservation_id' => $reservation->id,
                    'contract_code' => 'CTF-CONTRACT-'.strtoupper(substr($suffix, 0, 16)),
                    'status' => 'completed', 'terms_snapshot' => [...$snapshot, 'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash],
                    'docusign_envelope_id' => null, 'docusign_status' => 'completed',
                    'generated_at' => now(), 'completed_at' => now(), 'signer_name' => 'Synthetic TEST Client',
                    'signer_email' => 'charter-test-client-'.$client->id.'@example.invalid', 'client_user_id' => $client->id,
                ]);
                $contract->forceFill(['is_test' => true])->save();

                app(AdminAuditServicio::class)->record(
                    actor: $actor, action: 'charter_test_fixture_created', module: 'reservation_payments',
                    entity: 'charter_test_fixture', entityId: $reservation->id, before: null,
                    after: ['client_id' => $client->id, 'flight_request_id' => $flight->id,
                        'quote_id' => $quote->id, 'reservation_id' => $reservation->id, 'contract_id' => $contract->id,
                        'synthetic' => true, 'payment_intent_created' => false],
                    reason: $canonical['reason'], result: 'created', description: 'Synthetic Charter TEST fixture created.',
                    ipAddress: $ip, userAgent: $agent,
                );

                return $this->responseFor($flight, false);
            }, 3);
        } catch (QueryException $exception) {
            $existing = SolicitudVuelo::query()->where('client_id', $client->id)->where('idempotency_key', $storedKey)->first();
            if ($existing && $existing->is_test && hash_equals((string) $existing->fixture_fingerprint, $fingerprint)) {
                return $this->responseFor($existing, true);
            }
            throw $exception;
        }
    }

    private function responseFor(SolicitudVuelo $flight, bool $replayed): array
    {
        $reservation = $flight->reservation()->with('contract')->firstOrFail();
        return ['replayed' => $replayed, 'payment_intent_created' => false, 'payment_mode' => 'test',
            'flight_request_id' => (int) $flight->id, 'quote_id' => (int) $reservation->quote_id,
            'reservation_id' => (int) $reservation->id, 'contract_id' => (int) $reservation->contract->id,
            'reservation_code' => $reservation->reservation_code, 'amount_minor' => (int) round((float) $reservation->total_amount * 100),
            'currency' => strtoupper((string) $reservation->currency)];
    }
}
