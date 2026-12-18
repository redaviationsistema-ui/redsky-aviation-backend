<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\ContratoReserva;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Contratos\ContratoReservaServicio;
use App\Servicios\Pagos\CharterPaymentOperationService;
use App\Servicios\Pagos\ReservationPaymentAuthorizationService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class ContractSignatureFinancialProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['charter_payments.payment_writes_enabled' => true]);
    }

    public function test_completed_signature_creates_one_reusable_pending_placeholder_and_enables_valid_flow(): void
    {
        $context = $this->makeContext();
        $result = $this->sign($context);

        $this->assertSame('pending', $result?->status);
        $this->assertSame('manual', $result?->provider);
        $this->assertTrue((bool) data_get($result?->gateway_response, 'contract_signature_placeholder'));
        $this->assertSame('completed', $context['contract']->fresh()->docusign_status);
        $this->assertSame($context['snapshotHash'], data_get($context['contract']->fresh()->terms_snapshot, 'commercial_snapshot_hash'));
        $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertSame('pago pendiente', $context['flight']->fresh()->workflow_status);

        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('evaluateReservationPaymentAvailability')->once()->andReturn([
            'can_pay' => true, 'hold_valid' => true, 'reservation_booked' => false,
            'availability' => ['available' => true], 'invalid_reason' => null,
        ]);
        $authorization = (new ReservationPaymentAuthorizationService($availability, app(CommercialSnapshotService::class)))
            ->evaluate($context['reservation']->fresh(['contract', 'payments', 'flightRequest', 'aircraft']));
        $this->assertTrue($authorization['can_pay']);

        $operation = app(CharterPaymentOperationService::class)->acquire(
            $context['reservation']->fresh(), $context['flight']->fresh(), $context['client']->id,
            'payment_intent', 1599000, 'USD', ['amount' => 1599000],
        );
        $this->assertTrue($operation['should_call_stripe']);
        $this->assertSame($result?->id, $operation['operation']->payment_id);
        $this->assertSame('stripe', $result->fresh()->provider);
        $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    public function test_repeated_signature_does_not_duplicate_pending_payment_or_change_contract_terms(): void
    {
        $context = $this->makeContext();
        $first = $this->sign($context);
        $before = $context['contract']->fresh()->terms_snapshot;
        $second = $this->sign($context, '/signed/retry.pdf');

        $this->assertSame($first?->id, $second?->id);
        $this->assertSame($before['total_amount'], $context['contract']->fresh()->terms_snapshot['total_amount']);
        $this->assertSame('/signed/first.pdf', $context['contract']->fresh()->signed_pdf_path);
        $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    public function test_paid_payment_and_successful_operation_are_preserved_on_signature_retry(): void
    {
        $context = $this->makeContext();
        $payment = $this->payment($context, 'paid', 'stripe', 'pi-contract-paid');
        $payment->update(['paid_at' => now()]);
        $operation = $this->operation($context, $payment, 'succeeded', 1);
        $context['reservation']->update(['status' => 'confirmed']);
        $context['flight']->update(['payment_status' => 'paid', 'workflow_status' => 'vuelo confirmado']);

        $result = $this->sign($context);

        $this->assertSame($payment->id, $result?->id);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('succeeded', $operation->fresh()->state);
        $this->assertSame('confirmed', $context['reservation']->fresh()->status);
        $this->assertSame('paid', $context['flight']->fresh()->payment_status);
        $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    public function test_signature_preserves_active_and_uncertain_stripe_operations_without_new_payment(): void
    {
        foreach (['creating', 'pending', 'uncertain'] as $state) {
            $context = $this->makeContext();
            $payment = $this->payment($context, 'pending', 'stripe', 'pi-'.$state);
            $operation = $this->operation($context, $payment, $state, 1);
            $key = $operation->stripe_idempotency_key;

            $result = $this->sign($context);

            $this->assertSame($payment->id, $result?->id);
            $this->assertSame($state, $operation->fresh()->state);
            $this->assertSame($key, $operation->fresh()->stripe_idempotency_key);
            $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        }
    }

    public static function terminalStates(): array
    {
        return [
            'cancelled reservation' => ['cancelled', 'reserved', 'contrato pendiente'],
            'cancelled request' => ['pending_payment', 'cancelled', 'cancelada'],
            'expired request' => ['pending_payment', 'expired', 'expirada'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('terminalStates')]
    public function test_signature_evidence_does_not_reactivate_cancelled_or_expired_records(string $reservationStatus, string $requestStatus, string $workflowStatus): void
    {
        $context = $this->makeContext();
        $context['reservation']->update(['status' => $reservationStatus]);
        $context['flight']->update(['status' => $requestStatus, 'workflow_status' => $workflowStatus]);

        $this->sign($context);

        $this->assertSame('completed', $context['contract']->fresh()->docusign_status);
        $this->assertSame($reservationStatus, $context['reservation']->fresh()->status);
        $this->assertSame($requestStatus, $context['flight']->fresh()->status);
        $this->assertSame($workflowStatus, $context['flight']->fresh()->workflow_status);
        $this->assertDatabaseMissing('payments', ['reservation_id' => $context['reservation']->id]);
    }

    public function test_open_financial_exception_blocks_placeholder_creation_and_authorization(): void
    {
        $context = $this->makeContext();
        DB::table('charter_payment_exceptions')->insert([
            'reservation_id' => $context['reservation']->id, 'flight_request_id' => $context['flight']->id,
            'stripe_payment_intent_id' => 'pi-existing-exception', 'amount_minor' => 1599000, 'currency' => 'USD',
            'status' => 'open', 'code' => 'existing_financial_review', 'details' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertNull($this->sign($context));
        $this->assertDatabaseMissing('payments', ['reservation_id' => $context['reservation']->id]);
        $this->assertDatabaseHas('charter_payment_exceptions', [
            'reservation_id' => $context['reservation']->id, 'code' => 'existing_financial_review', 'status' => 'open',
        ]);
    }

    public function test_contract_amount_currency_and_hash_discrepancies_open_review_and_block_payment(): void
    {
        foreach ([
            'amount' => fn (array $terms) => [...$terms, 'total_amount' => '1.00'],
            'currency' => fn (array $terms) => [...$terms, 'currency' => 'MXN'],
            'hash' => fn (array $terms) => [...$terms, 'commercial_snapshot_hash' => str_repeat('0', 64)],
            'itinerary' => fn (array $terms) => [...$terms, 'itinerary' => ['origin' => 'DIFFERENT']],
        ] as $case => $mutate) {
            $context = $this->makeContext();
            $context['contract']->update(['terms_snapshot' => $mutate($context['contract']->terms_snapshot)]);

            $this->sign($context);

            $this->assertSame('completed', $context['contract']->fresh()->docusign_status, $case);
            $this->assertDatabaseHas('charter_payment_exceptions', [
                'reservation_id' => $context['reservation']->id,
                'code' => 'contract_commercial_snapshot_mismatch', 'status' => 'open',
            ]);
            $this->assertDatabaseMissing('payments', ['reservation_id' => $context['reservation']->id]);
        }
    }

    public function test_pending_manual_payment_is_not_counted_as_money_received_and_is_reused(): void
    {
        $context = $this->makeContext();
        $manual = $this->payment($context, 'pending', 'manual', 'PAY-LEGACY-001');
        $result = $this->sign($context);

        $this->assertSame($manual->id, $result?->id);
        $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
        $this->assertSame('pending', $manual->fresh()->status);
        $this->assertSame(0, (int) ($context['flight']->fresh()->payment_status === 'paid'));
    }

    public function test_signed_pdf_is_never_replaced_and_missing_pdf_does_not_erase_signature(): void
    {
        $context = $this->makeContext();
        $context['contract']->update(['signed_pdf_path' => '/signed/immutable.pdf']);
        $this->sign($context, '/signed/replacement.pdf');
        $this->assertSame('/signed/immutable.pdf', $context['contract']->fresh()->signed_pdf_path);

        $other = $this->makeContext();
        $this->sign($other, null);
        $this->assertSame('completed', $other['contract']->fresh()->docusign_status);
        $this->assertNull($other['contract']->fresh()->signed_pdf_path);
        $this->assertSame('pending_retrieval', data_get($other['contract']->fresh()->terms_snapshot, 'docusign.signed_pdf_status'));
    }

    private function sign(array $context, ?string $signedPdfPath = '/signed/first.pdf'): ?Pago
    {
        return app(ContratoReservaServicio::class)->registrarFirma(
            $context['reservation']->fresh(),
            $context['contract']->fresh(),
            $context['client'],
            [...$context['contract']->fresh()->terms_snapshot,
                'docusign' => ['completed_at' => now()->toIso8601String(), 'source' => 'test']],
            $signedPdfPath,
            'completed',
            $context['envelopeId'],
        );
    }

    private function payment(array $context, string $status, string $provider, ?string $intent = null): Pago
    {
        return Pago::query()->create([
            'user_id' => $context['client']->id, 'reservation_id' => $context['reservation']->id,
            'flight_request_id' => $context['flight']->id, 'payment_type' => 'reservation',
            'amount' => '15990.00', 'currency' => 'USD', 'provider' => $provider, 'status' => $status,
            'transaction_reference' => $intent ?? 'PAY-LEGACY-001', 'stripe_payment_intent_id' => $intent,
        ]);
    }

    private function operation(array $context, Pago $payment, string $state, int $generation): CharterPaymentOperation
    {
        return CharterPaymentOperation::query()->create([
            'reservation_id' => $context['reservation']->id, 'flight_request_id' => $context['flight']->id,
            'user_id' => $context['client']->id, 'payment_id' => $payment->id,
            'obligation_fingerprint' => hash('sha256', 'contract-test-'.$context['reservation']->id),
            'channel' => 'payment_intent', 'state' => $state, 'generation' => $generation,
            'stripe_idempotency_key' => 'contract-test-key-'.$context['reservation']->id.'-'.$generation,
            'amount_minor' => 1599000, 'currency' => 'USD', 'request_payload' => [],
        ]);
    }

    private function makeContext(): array
    {
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $providerUser = Usuario::factory()->create(['role' => Usuario::ROLE_PROVIDER, 'status' => 'active']);
        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id, 'company_name' => 'Contract Guard',
            'commercial_name' => 'Contract Guard', 'approval_status' => 'approved',
        ]);
        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id, 'model' => 'Citation Contract',
            'registration' => 'XA-'.strtoupper(substr(uniqid(), -7)), 'capacity' => 6,
            'base_airport' => 'MMMX', 'range_km' => 2500, 'speed_kmh' => 700,
            'hourly_rate' => 5000, 'status' => 'active', 'currency' => 'USD',
        ]);
        $flight = SolicitudVuelo::query()->create([
            'client_id' => $client->id, 'origin' => 'MMMX', 'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(5), 'passengers' => 2, 'trip_type' => 'one_way',
            'assigned_provider_id' => $provider->id, 'assigned_aircraft_id' => $aircraft->id,
            'final_price' => 15990, 'currency' => 'USD', 'status' => 'reserved',
            'workflow_status' => 'contrato pendiente', 'payment_status' => 'pending',
        ]);
        $reservation = Reserva::query()->create([
            'client_id' => $client->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flight->id, 'reservation_code' => 'PV-CONTRACT-'.$flight->id,
            'status' => 'pending_payment', 'total_amount' => '15990.00', 'currency' => 'USD',
        ]);
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing($reservation);
        $envelopeId = 'env-contract-'.$reservation->id;
        $contract = ContratoReserva::query()->create([
            'reservation_id' => $reservation->id, 'contract_code' => 'CTR-CONTRACT-'.$reservation->id,
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => $envelopeId,
            'signer_name' => $client->name, 'signer_email' => $client->email,
            'client_user_id' => 'client_'.$reservation->id,
            'terms_snapshot' => [
                ...$reservation->commercial_snapshot,
                'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash,
                'conditions' => ['Payment due after verified signature.'],
            ],
        ]);

        return compact('client', 'provider', 'aircraft', 'flight', 'reservation', 'contract', 'envelopeId') + [
            'snapshotHash' => $reservation->commercial_snapshot_hash,
        ];
    }
}
