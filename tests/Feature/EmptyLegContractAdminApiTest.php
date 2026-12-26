<?php

namespace Tests\Feature;

use App\Modelos\EmptyLegContractTemplate;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractDocument;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegContractAdminApiTest extends TestCase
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

    public function test_admin_can_list_filter_and_read_template_content_and_history(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $payload = [
            'version' => 'admin-api-'.Str::lower(Str::random(10)),
            'company_snapshot' => ['legal_name' => 'Synthetic provider', 'identification' => 'SYNTHETIC', 'contact' => 'admin-api@example.test'],
            'legal_sections' => [['title' => 'Fixture section', 'body' => 'Synthetic legal content for API verification.']],
        ];
        $token = TokenApi::issue($admin);
        $created = $this->withToken($token)->postJson('/api/v1/admin/empty-leg-contract-templates', $payload)->assertCreated();
        $templateId = (int) $created->json('template.id');

        $this->withToken($token)->getJson('/api/v1/admin/empty-legs/contract-templates?status=draft&per_page=5')
            ->assertOk()->assertJsonPath('templates.data.0.id', $templateId)
            ->assertJsonPath('templates.data.0.product', 'empty_legs')
            ->assertJsonPath('templates.data.0.contractual_available', false)
            ->assertJsonPath('templates.data.0.mode_compatibility.test.template_available', false)
            ->assertJsonPath('templates.data.0.mode_compatibility.live.docusign_signing_available', false)
            ->assertJsonPath('templates.data.0.actions.submit', true)
            ->assertJsonPath('templates.data.0.actions.edit', false);
        $this->withToken($token)->getJson('/api/v1/admin/empty-legs/contract-templates/'.$templateId)
            ->assertOk()->assertJsonPath('template.legal_sections.0.title', 'Fixture section')
            ->assertJsonPath('template.state_history.0.event', 'empty_leg_contract_template_created');
        $this->withToken($token)->getJson('/api/v1/admin/empty-legs/contract-templates/'.$templateId.'/events')
            ->assertOk()->assertJsonPath('events.total', 1);
        $this->withToken($token)->getJson('/api/v1/admin/empty-legs/contracts/summary')->assertOk()
            ->assertJsonStructure(['summary' => ['eligible_reservations_without_contract', 'reservations_pending_settlement', 'contracts_total']]);
        $this->withToken($token)->getJson('/api/v1/admin/empty-leg-contracts/summary')->assertOk()
            ->assertJsonStructure(['summary' => ['contracts_total']]);
    }

    public function test_contract_admin_routes_reject_non_admin_tokens_and_do_not_mutate_templates_on_read(): void
    {
        $client = Usuario::factory()->create(['role' => 'client']);
        $template = EmptyLegContractTemplate::query()->create([
            'version' => 'read-only-'.Str::lower(Str::random(10)), 'status' => 'draft', 'view_name' => 'pdf.empty_leg_contract',
            'view_sha256' => str_repeat('a', 64), 'company_snapshot' => ['legal_name' => 'Synthetic'],
            'legal_sections' => [['title' => 'Fixture', 'body' => 'Fixture only']],
            'legal_content_sha256' => str_repeat('b', 64), 'company_snapshot_sha256' => str_repeat('c', 64),
            'created_by_user_id' => $client->id,
        ]);
        $this->withToken(TokenApi::issue($client))->getJson('/api/v1/admin/empty-legs/contract-templates/'.$template->id)->assertForbidden();
        $this->assertSame('draft', $template->fresh()->status);
        $this->assertSame(0, DB::table('empty_leg_contracts')->count());
    }

    public function test_template_actions_respect_submitter_approval_separation(): void
    {
        $submitter = Usuario::factory()->create(['role' => 'admin']);
        $reviewer = Usuario::factory()->create(['role' => 'admin']);
        $created = $this->withToken(TokenApi::issue($submitter))->postJson('/api/v1/admin/empty-leg-contract-templates', [
            'version' => 'review-separation-'.Str::lower(Str::random(8)),
            'company_snapshot' => ['legal_name' => 'Synthetic provider', 'identification' => 'SYNTHETIC-002', 'contact' => 'review@example.test'],
            'legal_sections' => [['title' => 'Fixture', 'body' => 'Synthetic content only.']],
        ])->assertCreated();
        $templateId = (int) $created->json('template.id');
        $this->withToken(TokenApi::issue($submitter))->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId.'/submit')->assertOk();
        $this->withToken(TokenApi::issue($submitter))->getJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId)
            ->assertOk()->assertJsonPath('template.actions.approve', false);
        $this->withToken(TokenApi::issue($reviewer))->getJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId)
            ->assertOk()->assertJsonPath('template.actions.approve', true);
        $this->withToken(TokenApi::issue($submitter))->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId.'/approve', [
            'approval_reference' => 'separation-fixture-reference',
        ])->assertForbidden();
        $this->withToken(TokenApi::issue($reviewer))->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId.'/approve', [
            'approval_reference' => 'separation-fixture-reference',
        ])->assertOk();
    }

    public function test_admin_booking_detail_exposes_read_only_contract_state_and_provider_scope_is_enforced(): void
    {
        $leg = $this->leg();
        app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, 'Synthetic contract admin API test');
        $publication = $leg->publication()->firstOrFail();
        $client = $this->client();
        $booking = $publication->bookings()->create([
            'folio' => (string) Str::uuid(), 'client_id' => $client->id, 'quantity' => 1, 'status' => 'held',
            'unit_price_minor' => $publication->price_per_seat_minor, 'currency' => $publication->currency,
            'total_minor' => $publication->price_per_seat_minor, 'deposit_percent' => $publication->deposit_percent,
            'deposit_minor' => intdiv($publication->price_per_seat_minor * $publication->deposit_percent + 50, 100),
            'balance_minor' => $publication->price_per_seat_minor - intdiv($publication->price_per_seat_minor * $publication->deposit_percent + 50, 100),
            'expires_at' => now()->addMinutes(10),
        ]);
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $this->withToken(TokenApi::issue($admin))->getJson('/api/v1/admin/empty-leg-bookings/'.$booking->id)
            ->assertOk()->assertJsonPath('contract_state.booking_id', $booking->id)
            ->assertJsonPath('contract_state.actions.generate', false);
        $this->assertSame(0, DB::table('empty_leg_contracts')->where('empty_leg_booking_id', $booking->id)->count());

        $providerUser = $leg->provider->user;
        $this->withToken(TokenApi::issue($providerUser))->getJson('/api/v1/operator/empty-leg-bookings/'.$booking->id.'/contract')
            ->assertOk()->assertJsonPath('contract_state.booking_id', $booking->id)
            ->assertJsonPath('contract_state.actions.view_document', false);
        $otherProvider = $this->provider();
        $otherUser = $otherProvider->user;
        $this->withToken(TokenApi::issue($otherUser))->getJson('/api/v1/operator/empty-leg-bookings/'.$booking->id.'/contract')->assertNotFound();
    }

    public function test_admin_can_filter_read_and_download_only_integrity_valid_contract_documents(): void
    {
        [$booking, $client] = $this->heldBooking();
        $this->settleSynthetic($booking);
        Storage::fake('charter_private');
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $template = $registry->createDraft([
            'version' => 'admin-contract-'.Str::lower(Str::random(8)),
            'company_snapshot' => ['legal_name' => 'Synthetic provider, S.A.', 'identification' => 'SYNTHETIC-001', 'contact' => 'contracts@example.test', 'signer_name' => 'Synthetic Signer'],
            'legal_sections' => [['title' => 'Fixture only', 'body' => 'Synthetic legal copy used only to verify the API.']],
        ], $client->id);
        $template = $registry->submit($template, $client->id);
        $template = $registry->approve($template, $this->client()->id, 'admin-api-test-reference');
        $registry->activate($template);

        $this->withToken(TokenApi::issue($client))->postJson('/api/v1/client/empty-leg-bookings/'.$booking->id.'/contract/generate', [], [
            'Idempotency-Key' => 'admin-api-contract-'.Str::random(12),
        ])->assertCreated();
        $contract = EmptyLegContract::query()->where('empty_leg_booking_id', $booking->id)->firstOrFail();
        $document = EmptyLegContractDocument::query()->where('contract_id', $contract->id)->firstOrFail();
        $this->assertNotNull($document->pdf_private_path);

        $adminToken = TokenApi::issue(Usuario::factory()->create(['role' => 'admin']));
        $this->withToken($adminToken)->getJson('/api/v1/admin/empty-leg-contracts?booking_id='.$booking->id.'&status=document_available&signature_status=not_started&per_page=1')
            ->assertOk()->assertJsonPath('contracts.total', 1)
            ->assertJsonPath('contracts.data.0.booking_id', $booking->id)
            ->assertJsonPath('contracts.data.0.document_available', true);
        $this->withToken($adminToken)->getJson('/api/v1/admin/empty-leg-contracts/'.$contract->id)
            ->assertOk()->assertJsonPath('contract.documents.0.actions.download_document', true);
        $this->withToken($adminToken)->getJson('/api/v1/admin/empty-leg-contracts/'.$contract->id.'/events')
            ->assertOk()->assertJsonPath('events.total', 2);
        $this->withToken($adminToken)->get('/api/v1/admin/empty-leg-contracts/'.$contract->id.'/pdf')
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        Storage::disk('charter_private')->put($document->pdf_private_path, 'tampered synthetic file');
        $this->withToken($adminToken)->getJson('/api/v1/admin/empty-leg-contracts/'.$contract->id)
            ->assertOk()->assertJsonPath('contract.documents.0.document_available', false)
            ->assertJsonPath('contract.documents.0.actions.download_document', false);
        $this->withToken($adminToken)->get('/api/v1/admin/empty-leg-contracts/'.$contract->id.'/pdf')->assertNotFound();
    }

    private function heldBooking(): array
    {
        $client = $this->client();
        $leg = $this->leg();
        app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, 'Synthetic admin contract API test');
        $publication = $leg->publication()->firstOrFail();
        $deposit = intdiv($publication->price_per_seat_minor * $publication->deposit_percent + 50, 100);
        $booking = $publication->bookings()->create([
            'folio' => (string) Str::uuid(), 'client_id' => $client->id, 'quantity' => 1, 'status' => 'held',
            'unit_price_minor' => $publication->price_per_seat_minor, 'currency' => $publication->currency,
            'total_minor' => $publication->price_per_seat_minor, 'deposit_percent' => $publication->deposit_percent,
            'deposit_minor' => $deposit, 'balance_minor' => $publication->price_per_seat_minor - $deposit,
            'expires_at' => now()->addMinutes(20),
        ]);

        return [$booking, $client];
    }

    private function settleSynthetic(EmptyLegBooking $booking): void
    {
        $booking->passengers()->create(['position' => 1, 'full_name' => 'Synthetic passenger']);
        $booking->forceFill([
            'status' => 'confirmed', 'financial_status' => 'paid', 'paid_minor' => $booking->total_minor,
            'deposit_percent' => 100, 'deposit_minor' => $booking->total_minor, 'balance_minor' => 0,
        ])->save();
        $booking->paymentAttempts()->create([
            'uuid' => (string) Str::uuid(), 'purpose' => 'full', 'status' => 'succeeded', 'currency' => $booking->currency,
            'amount_requested_minor' => $booking->total_minor, 'amount_received_minor' => $booking->total_minor,
            'amount_received_currency' => $booking->currency,
            'idempotency_key_hash' => hash('sha256', 'admin-contract-payment-'.$booking->id),
            'request_fingerprint' => hash('sha256', 'admin-contract-request-'.$booking->id),
            'stripe_idempotency_key' => 'empty-leg-admin-contract-'.Str::random(20),
            'stripe_status' => 'succeeded', 'livemode' => false, 'paid_at' => now(),
        ]);
    }
}
