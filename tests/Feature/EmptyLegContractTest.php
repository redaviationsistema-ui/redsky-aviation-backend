<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\TokenApi;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use App\Servicios\EmptyLegs\EmptyLegService;
use App\Servicios\Contratos\DocuSignServicio;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegContractTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires the isolated PostgreSQL Empty Legs database.');
        }
    }

    public function test_unpaid_booking_reports_blockers_and_does_not_generate_a_contract_on_get(): void
    {
        [$booking, $client] = $this->heldBooking();
        $this->withToken(TokenApi::issue($client));
        $this->getJson($this->url($booking))->assertOk()
            ->assertJsonPath('contract_state.status', 'pending_deposit')
            ->assertJsonPath('contract_state.eligible', false)
            ->assertJsonPath('contract_state.actions.generate', false)
            ->assertJsonFragment(['deposit_not_confirmed'])
            ->assertJsonFragment(['approved_template_unavailable']);
        $this->assertSame(0, DB::table('empty_leg_contracts')->where('empty_leg_booking_id', $booking->id)->count());
        $this->assertSame(0, DB::table('empty_leg_contract_events')->where('empty_leg_booking_id', $booking->id)->count());
    }

    public function test_generation_is_blocked_and_idempotent_without_creating_documents_or_envelopes(): void
    {
        [$booking, $client] = $this->heldBooking();
        $this->withToken(TokenApi::issue($client));
        $url = $this->url($booking).'/generate';
        $attemptCount = EmptyLegPaymentAttempt::query()->count();
        $charterReservations = DB::table('reservations')->count();
        $charterPayments = DB::table('payments')->count();
        $first = $this->postJson($url, [], ['Idempotency-Key' => 'contract-test-generation-1'])->assertStatus(409)
            ->assertJsonPath('code', 'EMPTY_LEG_CONTRACT_UNAVAILABLE')
            ->assertJsonFragment(['approved_template_unavailable']);
        $repeat = $this->postJson($url, [], ['Idempotency-Key' => 'contract-test-generation-1'])->assertStatus(409);
        $this->assertSame($first->json(), $repeat->json());
        $this->assertSame(0, DB::table('empty_leg_contracts')->where('empty_leg_booking_id', $booking->id)->count());
        $this->assertSame(0, DB::table('empty_leg_contract_documents')->whereIn('contract_id', DB::table('empty_leg_contracts')->select('id')->where('empty_leg_booking_id', $booking->id))->count());
        $this->assertSame(1, DB::table('empty_leg_contract_events')->where('empty_leg_booking_id', $booking->id)->count());
        $this->assertSame($attemptCount, EmptyLegPaymentAttempt::query()->count());
        $this->assertSame($charterReservations, DB::table('reservations')->count());
        $this->assertSame($charterPayments, DB::table('payments')->count());
    }

    public function test_document_is_not_downloadable_and_booking_ownership_is_enforced(): void
    {
        [$booking, $client] = $this->heldBooking();
        $this->withToken(TokenApi::issue($client));
        $this->getJson($this->url($booking).'/pdf')->assertNotFound();
        $other = $this->client();
        $this->withToken(TokenApi::issue($other));
        $this->getJson($this->url($booking))->assertNotFound();
        $this->postJson($this->url($booking).'/generate', [], ['Idempotency-Key' => 'foreign-contract-key'])->assertNotFound();
    }

    public function test_fully_settled_booking_still_requires_an_approved_template(): void
    {
        [$booking, $client] = $this->heldBooking();
        $booking->passengers()->create(['position' => 1, 'full_name' => 'Pasajero Sintético']);
        $booking->forceFill(['status' => 'confirmed', 'financial_status' => 'paid', 'paid_minor' => $booking->total_minor, 'deposit_percent' => 100, 'deposit_minor' => $booking->total_minor, 'balance_minor' => 0])->save();
        $booking->paymentAttempts()->create([
            'uuid' => (string) Str::uuid(), 'purpose' => 'full', 'status' => 'succeeded',
            'currency' => $booking->currency, 'amount_requested_minor' => $booking->total_minor,
            'amount_received_minor' => $booking->total_minor, 'amount_received_currency' => $booking->currency,
            'idempotency_key_hash' => hash('sha256', 'contract-synthetic-payment'),
            'request_fingerprint' => hash('sha256', 'contract-synthetic-payment-request'),
            'stripe_idempotency_key' => 'empty-leg-contract-test-'.Str::random(20),
            'stripe_status' => 'succeeded', 'livemode' => false, 'paid_at' => now(),
        ]);

        $state = app(EmptyLegContractService::class)->state($booking->fresh());
        $this->assertContains('approved_template_unavailable', $state['reasons']);
        $this->assertFalse($state['actions']['generate']);
        $this->assertSame('template_pending', $state['status']);
    }

    public function test_cancelled_and_refunded_bookings_are_never_contract_eligible(): void
    {
        [$booking] = $this->heldBooking();
        $booking->forceFill(['status' => 'cancelled', 'financial_status' => 'refunded', 'paid_minor' => 100, 'refunded_minor' => 100])->save();
        $state = app(EmptyLegContractService::class)->state($booking->fresh());
        $this->assertFalse($state['eligible']);
        $this->assertSame('cancelled', $state['status']);
        $this->assertContains('refund_or_financial_review', $state['reasons']);
        $this->assertFalse($state['actions']['generate']);
    }

    public function test_approved_template_generates_after_deposit_and_is_idempotent(): void
    {
        [$booking, $client] = $this->heldBooking();
        $this->payDepositSynthetic($booking);
        Storage::fake('charter_private');
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $template = $registry->createDraft($this->templateData('contract-test-'.Str::lower(Str::random(8))), $client->id);
        $template = $registry->submit($template, $client->id);
        $this->assertSame('pending_approval', $template->status);
        $template = $registry->approve($template, $this->client()->id, 'legal-review-fixture-001');
        $this->assertSame('approved', $template->status);
        $template = $registry->activate($template);
        $this->assertSame('active', $template->status);

        $this->withToken(TokenApi::issue($client));
        $url = $this->url($booking).'/generate';
        $idempotencyKey = 'contract-pdf-'.Str::random(16);
        $response = $this->postJson($url, [], ['Idempotency-Key' => $idempotencyKey])->assertCreated();
        $this->assertTrue((bool) $response->json('contract_state.document_available'), json_encode($response->json()));
        $response->assertJsonPath('contract_state.status', 'document_available')
            ->assertJsonPath('contract_state.template.version', $template->version);
        $document = EmptyLegContractDocument::query()->whereHas('contract', fn ($query) => $query->where('empty_leg_booking_id', $booking->id))->firstOrFail();
        $this->assertSame(1, (int) $document->version);
        $this->assertTrue((bool) $response->json('contract_state.snapshot_integrity'));
        $pdf = Storage::disk('charter_private')->get($document->pdf_private_path);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(hash('sha256', $pdf), $document->pdf_sha256);
        $this->assertSame('Pasajero Sintético', $document->snapshot['passengers'][0]['name']);

        $this->postJson($url, [], ['Idempotency-Key' => $idempotencyKey])->assertCreated()->assertExactJson($response->json());
        $this->assertSame(1, DB::table('empty_leg_contract_documents')->where('contract_id', $document->contract_id)->count());
        $this->assertSame(2, DB::table('empty_leg_contract_events')->where('empty_leg_booking_id', $booking->id)->count());
    }

    public function test_signature_start_requires_owned_booking_and_verified_test_configuration(): void
    {
        [$booking, $client] = $this->heldBooking();
        $this->payDepositSynthetic($booking);
        Storage::fake('charter_private');
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $template = $registry->createDraft($this->templateData('sign-test-'.Str::lower(Str::random(8))), $client->id);
        $template = $registry->submit($template, $client->id);
        $template = $registry->approve($template, $this->client()->id, 'legal-sign-fixture-001');
        $registry->activate($template);
        $this->withToken(TokenApi::issue($client));
        $this->postJson($this->url($booking).'/generate', [], ['Idempotency-Key' => 'signature-contract-'.Str::random(12)])->assertCreated();

        $docuSign = $this->createMock(DocuSignServicio::class);
        $docuSign->method('estaConfiguradoParaTest')->willReturn(false);
        $this->app->instance(DocuSignServicio::class, $docuSign);

        $this->getJson($this->url($booking))->assertOk()
            ->assertJsonPath('contract_state.actions.sign', false)
            ->assertJsonPath('contract_state.signing_reasons.0', 'docusign_test_unavailable')
            ->assertJsonPath('contract_state.eligible', true);
        $this->postJson($this->url($booking).'/signature')->assertStatus(503);
        $other = $this->client();
        $this->withToken(TokenApi::issue($other));
        $this->postJson($this->url($booking).'/signature')->assertNotFound();
    }

    private function payDepositSynthetic(EmptyLegBooking $booking): void
    {
        $booking->passengers()->create(['position' => 1, 'full_name' => 'Pasajero Sintético']);
        $deposit = (int) $booking->deposit_minor;
        $booking->forceFill([
            'status' => 'confirmed', 'financial_status' => 'partially_paid',
            'paid_minor' => $deposit, 'balance_minor' => (int) $booking->total_minor - $deposit,
        ])->save();
        $booking->paymentAttempts()->create([
            'uuid' => (string) Str::uuid(), 'purpose' => 'deposit', 'status' => 'succeeded',
            'currency' => $booking->currency, 'amount_requested_minor' => $deposit,
            'amount_received_minor' => $deposit, 'amount_received_currency' => $booking->currency,
            'idempotency_key_hash' => hash('sha256', 'contract-synthetic-'.$booking->id),
            'request_fingerprint' => hash('sha256', 'contract-synthetic-request-'.$booking->id),
            'stripe_idempotency_key' => 'empty-leg-contract-test-'.Str::random(20),
            'stripe_status' => 'succeeded', 'livemode' => false, 'paid_at' => now(),
        ]);
    }

    private function templateData(string $version): array
    {
        return [
            'version' => $version,
            'company_snapshot' => ['legal_name' => 'Prestador Sintético, S.A. de C.V.', 'identification' => 'RFC-SYNTHETIC-001', 'contact' => 'contacto-sintetico@example.test', 'signer_name' => 'Representante Sintético'],
            'legal_sections' => [['title' => 'Texto de prueba, no jurídico', 'body' => 'Contenido sintético de fixture para probar el flujo de versionado. No representa condiciones aprobadas.']],
        ];
    }

    private function heldBooking(): array
    {
        $client = $this->client();
        $leg = $this->leg();
        app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, 'Contrato sintético de prueba');
        $publication = $leg->publication()->firstOrFail();
        $deposit = intdiv($publication->price_per_seat_minor * $publication->deposit_percent + 50, 100);
        $booking = $publication->bookings()->create([
            'folio' => (string) Str::uuid(), 'client_id' => $client->id,
            'quantity' => 1, 'status' => 'held', 'unit_price_minor' => $publication->price_per_seat_minor,
            'currency' => $publication->currency, 'total_minor' => $publication->price_per_seat_minor,
            'deposit_percent' => $publication->deposit_percent, 'deposit_minor' => $deposit,
            'balance_minor' => $publication->price_per_seat_minor - $deposit, 'expires_at' => now()->addMinutes(20),
        ]);

        return [$booking, $client];
    }

    private function url(EmptyLegBooking $booking): string
    {
        return '/api/v1/client/empty-leg-bookings/'.$booking->id.'/contract';
    }
}
