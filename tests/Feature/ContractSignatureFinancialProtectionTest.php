<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Contratos\ContratoReservaServicio;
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
        config([
            'charter_payments.payment_writes_enabled' => true,
            'charter_payments.test_payments_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_contract_fixture',
            'services.stripe.test_publishable' => 'pk_test_contractfixture',
            'services.stripe.test_webhook_secret' => 'whsec_contract_fixture',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);
    }

    public function test_signature_without_docuSign_envelope_cannot_authorize_payment(): void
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

        // This is a local TEST fixture: the completed signature is synthetic and
        // therefore has no external DocuSign envelope identity.
        $context['contract']->forceFill(['docusign_envelope_id' => null])->save();
        $this->assertTrue((bool) $context['contract']->fresh()->is_test);
        $this->assertNotNull($context['contract']->fresh()->completed_at);
        $this->assertNull($context['contract']->fresh()->docusign_envelope_id);

        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldNotReceive('evaluateReservationPaymentAvailability');
        $authorization = (new ReservationPaymentAuthorizationService($availability, app(CommercialSnapshotService::class)))
            ->evaluate($context['reservation']->fresh(['contract', 'payments', 'flightRequest', 'aircraft']));
        $this->assertFalse($authorization['can_pay'], json_encode($authorization));
        $this->assertContains('CONTRACT_NOT_COMPLETED', $authorization['blocking_reasons']);

        $this->assertSame('manual', $result->fresh()->provider);
        $this->assertSame(1, Pago::query()->where('reservation_id', $context['reservation']->id)->count());
    }

    public function test_contract_status_does_not_report_completed_without_verified_envelope_identity(): void
    {
        $context = $this->makeContext();
        $context['contract']->forceFill([
            'status' => 'completed', 'docusign_status' => 'completed',
            'docusign_envelope_id' => null, 'completed_at' => now(),
            'signed_at' => now(), 'signed_by_user_id' => $context['client']->id,
            'signed_pdf_path' => null,
        ])->save();

        $this->withToken(TokenApi::issue($context['client']))
            ->getJson('/api/v1/cliente/contratos/'.$context['contract']->id.'/estado')
            ->assertOk()
            ->assertJsonPath('frontend_state.ui_status', 'generated')
            ->assertJsonPath('frontend_state.ready_for_payment', false)
            ->assertJsonPath('status_summary.is_signed', false)
            ->assertJsonPath('status_summary.payment_enabled', false);
    }

    public function test_stripe_test_mode_keeps_new_commercial_charter_contract_pending_for_docusign(): void
    {
        $context = $this->makeContext();
        $context['contract']->delete();
        $quote = Cotizacion::query()->findOrFail($context['reservation']->quote_id);
        foreach (['provider', 'aircraft', 'flight', 'reservation'] as $key) {
            $context[$key]->forceFill(['is_test' => false])->save();
        }
        $quote->forceFill(['is_test' => false])->save();
        config(['charter_payments.mode' => 'test']);

        $builder = new \ReflectionMethod(\App\Http\Controladores\ReservaControlador::class, 'buildReservationContract');
        $builder->setAccessible(true);
        $contract = $builder->invoke(app(\App\Http\Controladores\ReservaControlador::class), $context['reservation']->fresh(), false);

        $this->assertSame('generated', $contract->status);
        $this->assertNull($contract->docusign_status);
        $this->assertNull($contract->docusign_envelope_id);
        $this->assertNull($contract->signed_at);
        $this->assertNull($contract->completed_at);
        $this->assertFalse((bool) $contract->is_test);

        $availability = Mockery::mock(AircraftAvailabilityService::class);
        $availability->shouldReceive('evaluateReservationPaymentAvailability')->once()->andReturn([
            'can_pay' => true, 'hold_valid' => true, 'reservation_booked' => true,
            'availability' => ['available' => true], 'invalid_reason' => null,
        ]);
        $authorization = (new ReservationPaymentAuthorizationService($availability, app(CommercialSnapshotService::class)))
            ->evaluate($context['reservation']->fresh(['contract', 'payments', 'flightRequest', 'aircraft']));
        $this->assertFalse($authorization['can_pay']);
        $this->assertContains('CONTRACT_NOT_COMPLETED', $authorization['blocking_reasons']);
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
        $testAdmin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $client->id, 'authorized_by' => $testAdmin->id, 'active' => true,
            'reason' => 'Local contract signature Stripe TEST authorization', 'authorized_at' => now(),
        ]);
        $provider = Proveedor::query()->create([
            'user_id' => $providerUser->id, 'company_name' => 'Contract Guard',
            'commercial_name' => 'Contract Guard', 'approval_status' => 'approved',
        ]);
        $provider->forceFill(['is_test' => true])->save();
        $aircraft = Aeronave::query()->create([
            'provider_id' => $provider->id, 'model' => 'Citation Contract',
            'registration' => 'XA-'.strtoupper(substr(uniqid(), -7)), 'capacity' => 6,
            'base_airport' => 'MMMX', 'range_km' => 2500, 'speed_kmh' => 700,
            'hourly_rate' => 5000, 'status' => 'active', 'currency' => 'USD',
        ]);
        $aircraft->forceFill(['is_test' => true])->save();
        $flight = SolicitudVuelo::query()->create([
            'client_id' => $client->id, 'origin' => 'MMMX', 'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(5), 'passengers' => 2, 'trip_type' => 'one_way',
            'assigned_provider_id' => $provider->id, 'assigned_aircraft_id' => $aircraft->id,
            'final_price' => 15990, 'currency' => 'USD', 'status' => 'reserved',
            'workflow_status' => 'contrato pendiente', 'payment_status' => 'pending',
        ]);
        $flight->forceFill(['is_test' => true])->save();
        $quote = Cotizacion::query()->create([
            'flight_request_id' => $flight->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'subtotal' => 15990, 'taxes' => 0, 'fees' => 0, 'total' => 15990,
            'currency' => 'USD', 'status' => 'accepted', 'expires_at' => now()->addDay(),
        ]);
        $quote->forceFill(['is_test' => true])->save();
        $reservation = Reserva::query()->create([
            'client_id' => $client->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flight->id, 'quote_id' => $quote->id, 'reservation_code' => 'PV-CONTRACT-'.$flight->id,
            'status' => 'pending_payment', 'total_amount' => '15990.00', 'currency' => 'USD',
        ]);
        $reservation->forceFill(['is_test' => true])->save();
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing($reservation);
        $envelopeId = 'env-contract-'.$reservation->id;
        $contract = ContratoReserva::query()->create([
            'reservation_id' => $reservation->id, 'contract_code' => 'CTR-CONTRACT-'.$reservation->id,
            'status' => 'sent', 'docusign_status' => 'sent', 'docusign_envelope_id' => $envelopeId,
            'is_test' => true,
            'signer_name' => $client->name, 'signer_email' => $client->email,
            'client_user_id' => 'client_'.$reservation->id,
            'terms_snapshot' => [
                ...$reservation->commercial_snapshot,
                'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash,
                'conditions' => ['Payment due after verified signature.'],
            ],
        ]);
        $contract->forceFill(['is_test' => true])->save();

        return compact('client', 'provider', 'aircraft', 'flight', 'reservation', 'contract', 'envelopeId') + [
            'snapshotHash' => $reservation->commercial_snapshot_hash,
        ];
    }
}
