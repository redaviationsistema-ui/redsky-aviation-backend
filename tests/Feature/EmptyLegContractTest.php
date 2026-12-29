<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractEvent;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\TokenApi;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegContractSignatureVerifier;
use App\Servicios\EmptyLegs\EmptyLegDocuSignService;
use App\Servicios\EmptyLegs\EmptyLegDocuSignProfileResolver;
use App\Servicios\Contratos\ContratoPdfServicio;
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
            'stripe_status' => 'succeeded', 'livemode' => true, 'paid_at' => now(),
            'financial_scope' => 'live', 'stripe_mode' => 'live',
        ]);

        $state = app(EmptyLegContractService::class)->state($booking);
        $this->assertContains('approved_template_unavailable', $state['reasons']);
        $this->assertFalse($state['actions']['generate']);
        $this->assertSame('template_pending', $state['status']);
    }

    public function test_test_booking_without_explicit_authorization_has_no_fallback_template(): void
    {
        $booking = new EmptyLegBooking([
            'status' => 'held',
            'financial_status' => 'unpaid',
            'quantity' => 1,
            'total_minor' => 100,
            'deposit_minor' => 50,
        ]);
        $booking->forceFill(['is_test' => true]);

        $state = app(EmptyLegContractService::class)->state($booking);

        $this->assertContains('test_booking_contracts_disabled', $state['reasons']);
        $this->assertContains('approved_template_unavailable', $state['reasons']);
        $this->assertNull($state['template']['version']);
        $this->assertFalse($state['actions']['generate']);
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
        $template = $registry->activate($template, 'live');
        $this->assertSame('active', $template->status);

        $this->withToken(TokenApi::issue($client));
        $url = $this->url($booking).'/generate';
        $idempotencyKey = 'contract-pdf-'.Str::random(16);
        $response = $this->postJson($url, [], ['Idempotency-Key' => $idempotencyKey])->assertCreated();
        $this->assertTrue((bool) $response->json('contract_state.document_available'), json_encode($response->json()));
        $response->assertJsonPath('contract_state.status', 'document_available')
            ->assertJsonPath('contract_state.template.version', $template->version);
        $response->assertJsonPath('contract_state.document_snapshot.booking.folio', $booking->folio)
            ->assertJsonPath('contract_state.document_snapshot.economics.currency', $booking->currency)
            ->assertJsonPath('contract_state.document_snapshot.economics.deposit_percent', $booking->deposit_percent)
            ->assertJsonPath('contract_state.document_snapshot.route.duration_minutes', 120)
            ->assertJsonPath('contract_state.document_snapshot.document.environment', 'live');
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
        $registry->activate($template, 'live');
        $this->withToken(TokenApi::issue($client));
        $this->postJson($this->url($booking).'/generate', [], ['Idempotency-Key' => 'signature-contract-'.Str::random(12)])->assertCreated();

        $docuSign = $this->createMock(DocuSignServicio::class);
        $docuSign->method('estaConfiguradoParaTest')->willReturn(false);
        $profiles = $this->createMock(EmptyLegDocuSignProfileResolver::class);
        $profiles->method('forBooking')->willReturn($docuSign);
        $profiles->method('isReadyForBooking')->willReturn(false);
        $profiles->method('unavailableReason')->willReturn('docusign_live_unavailable');
        $this->app->instance(EmptyLegDocuSignProfileResolver::class, $profiles);

        $this->getJson($this->url($booking))->assertOk()
            ->assertJsonPath('contract_state.actions.sign', false)
            ->assertJsonPath('contract_state.signing_reasons.0', 'docusign_live_unavailable')
            ->assertJsonPath('contract_state.eligible', true);
        $this->postJson($this->url($booking).'/signature')->assertStatus(503);
        $other = $this->client();
        $this->withToken(TokenApi::issue($other));
        $this->postJson($this->url($booking).'/signature')->assertNotFound();
    }

    public function test_multi_signer_verification_requires_every_role_and_signed_pdf_integrity(): void
    {
        [$booking] = $this->heldBooking();
        Storage::fake('charter_private');
        $contractSnapshot = ['signature' => ['required_roles' => ['client', 'representative']]];
        $contract = EmptyLegContract::query()->create([
            'empty_leg_booking_id' => $booking->id, 'contract_uuid' => (string) Str::uuid(), 'status' => 'signed',
            'template_version' => 'synthetic-sky-v1', 'current_document_version' => 1,
            'snapshot' => $contractSnapshot, 'signed_at' => now(),
        ]);
        $documentSnapshot = ['signature' => ['signers' => [
            ['recipient_id' => '1', 'role' => 'client'], ['recipient_id' => '2', 'role' => 'representative'],
        ]]];
        $documentPath = 'contracts/empty-legs/'.$contract->contract_uuid.'/v1/signed.pdf';
        $pdf = "%PDF-1.7\nfixture\n%%EOF";
        Storage::disk('charter_private')->put($documentPath, $pdf);
        $document = EmptyLegContractDocument::query()->create([
            'contract_id' => $contract->id, 'version' => 1, 'template_version' => $contract->template_version,
            'snapshot' => $documentSnapshot,
            'snapshot_sha256' => hash('sha256', json_encode($documentSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'docusign_envelope_id' => 'synthetic-envelope-id', 'signer_user_id' => $booking->client_id,
            'signature_status' => 'completed', 'signed_at' => now(), 'signed_pdf_private_path' => $documentPath,
            'signed_pdf_sha256' => hash('sha256', $pdf),
        ]);
        $booking->setRelation('contract', $contract->setRelation('documents', collect([$document])));
        $verifier = app(EmptyLegContractSignatureVerifier::class);

        $this->assertFalse($verifier->isVerified($booking), 'A signed status without the verified two-role webhook evidence must not unlock payment.');
        EmptyLegContractEvent::query()->create([
            'contract_id' => $contract->id, 'empty_leg_booking_id' => $booking->id,
            'event' => 'signature_verified', 'from_status' => 'sent_for_signature', 'to_status' => 'signed',
            'metadata' => ['document_version' => 1, 'required_roles' => ['client', 'representative'],
                'all_required_signers_completed' => true,
                'signers' => [['role' => 'client', 'status' => 'completed'], ['role' => 'representative', 'status' => 'completed']]],
        ]);
        $this->assertTrue($verifier->isVerified($booking));
        Storage::disk('charter_private')->put($documentPath, "%PDF-1.7\nmodified\n%%EOF");
        $this->assertFalse($verifier->isVerified($booking), 'A changed signed PDF must block payment confirmation.');
    }

    public function test_partial_multi_signer_webhook_is_idempotent_and_never_marks_contract_signed(): void
    {
        [$booking] = $this->heldBooking();
        $manifest = $this->syntheticSkySignerManifest($booking->client_id);
        [$contract, $document] = $this->createSyntheticSignatureDocument($booking, $manifest);
        $docuSign = $this->createMock(DocuSignServicio::class);
        $docuSign->method('estaConfiguradoParaLive')->willReturn(true);
        $docuSign->method('obtenerEstadoEnvelope')->willReturnOnConsecutiveCalls('completed', 'completed', 'sent');
        $docuSign->method('verificarEnvelopeEmptyLegsCompletado')->willReturn(false);
        $docuSign->method('estadosDestinatariosEmptyLegs')->willReturn([
            ['recipient_id' => '1', 'status' => 'completed'], ['recipient_id' => '2', 'status' => 'sent'],
        ]);
        $profiles = $this->createMock(EmptyLegDocuSignProfileResolver::class);
        $profiles->method('forBooking')->willReturn($docuSign);
        $profiles->method('isReadyForBooking')->willReturn(true);
        $handler = new EmptyLegDocuSignService($profiles, app(EmptyLegContractService::class), app(ContratoPdfServicio::class));

        $payload = ['event' => 'recipient-completed', 'data' => ['recipientId' => '1']];
        $first = $handler->handle('synthetic-envelope-'.$document->id, 'recipient_completed', $payload, 'live');
        $eventCount = DB::table('empty_leg_contract_events')->where('contract_id', $contract->id)->count();
        $repeat = $handler->handle('synthetic-envelope-'.$document->id, 'recipient_completed', $payload, 'live');
        $stale = $handler->handle('synthetic-envelope-'.$document->id, 'sent', ['event' => 'envelope-sent'], 'live');

        $this->assertTrue($first['partial']);
        $this->assertTrue($repeat['partial']);
        $this->assertTrue($stale['stale_event_ignored']);
        $this->assertSame('sent_for_signature', $contract->fresh()->status);
        $this->assertSame('signing', $document->fresh()->signature_status);
        $this->assertSame($eventCount, DB::table('empty_leg_contract_events')->where('contract_id', $contract->id)->count());
        $progress = data_get(EmptyLegContractEvent::query()->where('contract_id', $contract->id)->latest('created_at')->value('metadata'), 'signer_progress');
        $this->assertSame('client_signed', $progress['client']);
        $this->assertSame('representative_pending_signature', $progress['representative']);
        $this->assertFalse(app(EmptyLegContractSignatureVerifier::class)->isVerified($booking->fresh()));
    }

    public function test_verified_docusign_decline_and_void_events_are_terminal_without_settling(): void
    {
        foreach ([['declined', 'declined'], ['voided', 'voided']] as [$remoteStatus, $expected]) {
            [$booking] = $this->heldBooking();
            $manifest = $this->syntheticSkySignerManifest($booking->client_id);
            [$contract, $document] = $this->createSyntheticSignatureDocument($booking, $manifest);
            $docuSign = $this->createMock(DocuSignServicio::class);
            $docuSign->method('obtenerEstadoEnvelope')->willReturn($remoteStatus);
            $docuSign->method('estadosDestinatariosEmptyLegs')->willReturn([
                ['recipient_id' => '1', 'status' => 'completed'], ['recipient_id' => '2', 'status' => $remoteStatus],
            ]);
            $profiles = $this->createMock(EmptyLegDocuSignProfileResolver::class);
            $profiles->method('forBooking')->willReturn($docuSign);
            $profiles->method('unavailableReason')->willReturn(null);
            $handler = new EmptyLegDocuSignService($profiles, app(EmptyLegContractService::class), app(ContratoPdfServicio::class));

            $result = $handler->handle('synthetic-envelope-'.$document->id, $expected,
                ['event' => 'envelope-'.$expected, 'configurationId' => 'synthetic-config'], 'live');

            $this->assertFalse($result['signature_verified']);
            $this->assertSame($expected, $document->fresh()->signature_status);
            $this->assertSame($expected, $contract->fresh()->status);
            $this->assertFalse(app(EmptyLegContractSignatureVerifier::class)->isVerified($booking->fresh()));
        }
    }

    public function test_invalid_signed_pdf_is_rejected_even_when_docuSign_reports_all_signers_complete(): void
    {
        [$booking] = $this->heldBooking();
        [$contract, $document] = $this->createSyntheticSignatureDocument($booking,
            [['role' => 'client', 'recipient_id' => '1', 'routing_order' => '1', 'user_id' => $booking->client_id,
                'name' => 'Client', 'email' => $booking->client->email, 'embedded' => true]]);
        $docuSign = $this->createMock(DocuSignServicio::class);
        $docuSign->method('obtenerEstadoEnvelope')->willReturn('completed');
        $docuSign->method('verificarEnvelopeCompletado')->willReturn(true);
        $docuSign->method('descargarPdfCombinado')->willReturn('not-a-pdf');
        $profiles = $this->createMock(EmptyLegDocuSignProfileResolver::class);
        $profiles->method('forBooking')->willReturn($docuSign);
        $profiles->method('unavailableReason')->willReturn(null);
        $handler = new EmptyLegDocuSignService($profiles, app(EmptyLegContractService::class), app(ContratoPdfServicio::class));

        try {
            $handler->handle('synthetic-envelope-'.$document->id, 'completed', ['event' => 'envelope-completed'], 'live');
            $this->fail('An invalid PDF must not complete the contract.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(502, $exception->getStatusCode());
        }

        $this->assertSame('sent_for_signature', $contract->fresh()->status);
        $this->assertNull($document->fresh()->signed_pdf_private_path);
        $this->assertFalse(app(EmptyLegContractSignatureVerifier::class)->isVerified($booking->fresh()));
    }

    public function test_completed_old_document_version_is_archived_but_cannot_sign_the_current_contract(): void
    {
        [$booking] = $this->heldBooking();
        $manifest = $this->syntheticSkySignerManifest($booking->client_id);
        [$contract, $document] = $this->createSyntheticSignatureDocument($booking, $manifest, currentVersion: 2);
        Storage::fake('charter_private');
        $pdf = "%PDF-1.7\nsynthetic signed document\n%%EOF";
        $docuSign = $this->createMock(DocuSignServicio::class);
        $docuSign->method('estaConfiguradoParaLive')->willReturn(true);
        $docuSign->method('obtenerEstadoEnvelope')->willReturn('completed');
        $docuSign->method('verificarEnvelopeEmptyLegsCompletado')->willReturn(true);
        $docuSign->expects($this->once())->method('descargarPdfCombinado')->willReturn($pdf);
        $profiles = $this->createMock(EmptyLegDocuSignProfileResolver::class);
        $profiles->method('forBooking')->willReturn($docuSign);
        $profiles->method('isReadyForBooking')->willReturn(true);
        $handler = new EmptyLegDocuSignService($profiles, app(EmptyLegContractService::class), app(ContratoPdfServicio::class));

        $result = $handler->handle('synthetic-envelope-'.$document->id, 'completed', ['event' => 'envelope-completed'], 'live');

        $this->assertFalse($result['signature_verified']);
        $this->assertSame('sent_for_signature', $contract->fresh()->status);
        $this->assertSame(2, (int) $contract->fresh()->current_document_version);
        $this->assertSame('completed', $document->fresh()->signature_status);
        $this->assertSame('stale_signature_ignored', EmptyLegContractEvent::query()->where('contract_id', $contract->id)->latest('created_at')->value('event'));
        $this->assertFalse(app(EmptyLegContractSignatureVerifier::class)->isVerified($booking->fresh()));
    }

    public function test_docusign_profiles_are_independent_and_fail_closed_by_persisted_scope(): void
    {
        config()->set('services.docusign.integration_key', 'charter-key');
        config()->set('services.docusign.user_id', 'charter-user');
        config()->set('services.docusign.account_id', 'charter-account');
        config()->set('services.docusign.private_key', '');
        config()->set('services.docusign.private_key_path', 'missing-charter-key.pem');
        config()->set('services.empty_leg_docusign.test.enabled', false);
        config()->set('services.empty_leg_docusign.test.integration_key', 'empty-leg-test-key');
        config()->set('services.empty_leg_docusign.test.user_id', 'empty-leg-test-user');
        config()->set('services.empty_leg_docusign.test.account_id', 'empty-leg-test-account');
        config()->set('services.empty_leg_docusign.test.private_key', '');
        config()->set('services.empty_leg_docusign.test.private_key_path', 'missing-test-key.pem');
        config()->set('services.empty_leg_docusign.live.enabled', false);

        $booking = new EmptyLegBooking(['is_test' => true]);
        $booking->forceFill(['is_test' => true]);
        $resolver = app(EmptyLegDocuSignProfileResolver::class);
        $test = $resolver->forBooking($booking);
        $charter = app(DocuSignServicio::class);

        $this->assertFalse($test->estaConfiguradoParaTest());
        $this->assertSame('https://demo.docusign.net/restapi', config('services.empty_leg_docusign.test.base_path'));
        $this->assertSame('charter-key', config('services.docusign.integration_key'));
        $this->assertFalse($resolver->forScope('live')->estaConfiguradoParaLive());
        $this->assertSame('services.docusign', (new \ReflectionClass($charter))->getProperty('configurationPath')->getValue($charter));

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privateKey));
        config()->set('services.empty_leg_docusign.test.enabled', true);
        config()->set('services.empty_leg_docusign.test.private_key', $privateKey);
        config()->set('services.empty_leg_docusign.test.private_key_path', '');
        config()->set('services.empty_leg_docusign.test.webhook_secret', '');
        $this->assertSame('docusign_test_webhook_unavailable', $resolver->unavailableReason($booking));
        config()->set('services.empty_leg_docusign.test.webhook_secret', 'synthetic-hmac-secret');
        $this->assertTrue($resolver->isReadyForBooking($booking), 'Complete TEST settings may be validated without making a network call.');
        config()->set('services.empty_leg_docusign.live.enabled', true);
        config()->set('services.empty_leg_docusign.live.integration_key', 'live-key');
        config()->set('services.empty_leg_docusign.live.user_id', 'live-user');
        config()->set('services.empty_leg_docusign.live.account_id', 'live-account');
        config()->set('services.empty_leg_docusign.live.private_key', $privateKey);
        config()->set('services.empty_leg_docusign.live.private_key_path', '');
        config()->set('services.empty_leg_docusign.live.base_path', 'https://demo.docusign.net/restapi');
        config()->set('services.empty_leg_docusign.live.oauth_base_path', 'account-d.docusign.com');
        config()->set('services.empty_leg_docusign.live.webhook_secret', 'live-hmac-secret');
        $liveBooking = new EmptyLegBooking(['is_test' => false]);
        $this->assertSame('docusign_live_unavailable', $resolver->unavailableReason($liveBooking), 'LIVE must reject Demo endpoints.');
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
            'stripe_status' => 'succeeded', 'livemode' => true, 'paid_at' => now(),
            'financial_scope' => 'live', 'stripe_mode' => 'live',
        ]);
    }

    private function syntheticSkySignerManifest(int $clientId): array
    {
        return [
            ['role' => 'client', 'recipient_id' => '1', 'routing_order' => '1', 'user_id' => $clientId,
                'name' => 'Cliente TEST', 'email' => 'client@example.test', 'embedded' => true,
                'anchor' => '/sig_empty_leg_client/', 'date_anchor' => '/date_empty_leg_client/'],
            ['role' => 'representative', 'recipient_id' => '2', 'routing_order' => '2', 'user_id' => 999,
                'name' => 'Representante TEST', 'email' => 'representative@example.test', 'embedded' => false,
                'anchor' => '/sig_empty_leg_representative/', 'date_anchor' => '/date_empty_leg_representative/'],
        ];
    }

    private function createSyntheticSignatureDocument(EmptyLegBooking $booking, array $manifest, int $currentVersion = 1): array
    {
        $snapshot = ['document' => ['template_version' => 'sky-signature-test-v1'],
            'signature' => ['required_roles' => ['client', 'representative'], 'signers' => $manifest]];
        $contract = EmptyLegContract::query()->create([
            'empty_leg_booking_id' => $booking->id, 'contract_uuid' => (string) Str::uuid(), 'status' => 'sent_for_signature',
            'template_version' => 'sky-signature-test-v1', 'current_document_version' => $currentVersion,
            'snapshot' => $snapshot, 'sent_for_signature_at' => now(),
        ]);
        $document = EmptyLegContractDocument::query()->create([
            'contract_id' => $contract->id, 'version' => 1, 'template_version' => 'sky-signature-test-v1',
            'snapshot' => $snapshot, 'snapshot_sha256' => $this->canonicalFixtureHash($snapshot),
            'pdf_private_path' => 'contracts/empty-legs/synthetic.pdf', 'pdf_sha256' => hash('sha256', '%PDF-synthetic'),
            'document_name' => 'Synthetic SKY Group contract', 'signature_anchor' => '/sig_empty_leg_client/',
            'signer_user_id' => $booking->client_id, 'signature_status' => 'sent',
        ]);
        $document->forceFill(['docusign_envelope_id' => 'synthetic-envelope-'.$document->id])->save();

        return [$contract, $document];
    }

    private function canonicalFixtureHash(array $value): string
    {
        $canonicalize = function (array $items) use (&$canonicalize): array {
            foreach ($items as $key => $item) if (is_array($item)) $items[$key] = $canonicalize($item);
            if (! array_is_list($items)) ksort($items, SORT_STRING);
            return $items;
        };

        return hash('sha256', json_encode($canonicalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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
