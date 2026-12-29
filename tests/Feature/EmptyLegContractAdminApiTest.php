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
use App\Servicios\EmptyLegs\EmptyLegContractSignatoryResolver;
use App\Servicios\Contratos\DocuSignServicio;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
            ->assertJsonPath('templates.data.0.docusign_profiles.test.enabled', false)
            ->assertJsonPath('templates.data.0.docusign_profiles.test.connectivity', 'not_checked')
            ->assertJsonPath('templates.data.0.docusign_profiles.live.enabled', false)
            ->assertJsonMissingPath('templates.data.0.docusign_profiles.test.account_id')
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

    public function test_sky_group_draft_preview_renders_pdf_without_creating_a_customer_contract(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $representative = Usuario::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
        $token = TokenApi::issue($admin);
        $contractsBefore = DB::table('empty_leg_contracts')->count();
        $documentsBefore = DB::table('empty_leg_contract_documents')->count();
        $created = $this->withToken($token)->postJson('/api/v1/admin/empty-leg-contract-templates', [
            'version' => 'sky-preview-'.Str::lower(Str::random(10)),
            'design' => 'sky_group_llc_executive',
            'company_snapshot' => [
                'legal_name' => 'SKY GROUP LLC', 'identification' => 'TEST ONLY', 'contact' => 'preview@example.test',
                'authorized_representative_user_id' => $representative->id,
                'signature_order' => 'representative_first',
                'authorized_representative_authority_confirmed' => true,
                'authorized_representative_authority_reference' => 'PODER-TEST-2026',
            ],
            'legal_sections' => [['title' => 'Fixture clause', 'body' => 'Synthetic fixture content only for the draft preview test.']],
        ])->assertCreated()->assertJsonPath('template.status', 'draft');

        $templateId = (int) $created->json('template.id');
        $preview = $this->withToken($token)->get('/api/v1/admin/empty-leg-contract-templates/'.$templateId.'/preview');
        $preview->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $preview->getContent());
        $this->assertSame('draft', EmptyLegContractTemplate::query()->findOrFail($templateId)->status);
        $this->assertSame($contractsBefore, DB::table('empty_leg_contracts')->count());
        $this->assertSame($documentsBefore, DB::table('empty_leg_contract_documents')->count());
    }

    public function test_admin_can_clone_template_content_into_a_new_draft_without_changing_source(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $representative = Usuario::factory()->create([
            'role' => 'admin', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $token = TokenApi::issue($admin);
        $sourceResponse = $this->withToken($token)->postJson('/api/v1/admin/empty-leg-contract-templates', [
            'version' => '1.0.1-clone-source-'.Str::lower(Str::random(6)),
            'design' => 'sky_group_llc_executive',
            'company_snapshot' => [
                'legal_name' => 'SKY GROUP LLC', 'identification' => 'Verified identity', 'contact' => 'legal@example.test',
                'authorized_representative_user_id' => $representative->id,
                'signature_order' => 'representative_first',
                'authorized_representative_authority_confirmed' => true,
                'authorized_representative_authority_reference' => 'AUTHORITY-CLONE-2026',
            ],
            'legal_sections' => [['title' => 'Reviewed clause', 'body' => 'Reviewed clause content copied into a new version draft.']],
        ])->assertCreated();
        $sourceId = (int) $sourceResponse->json('template.id');
        $source = EmptyLegContractTemplate::query()->findOrFail($sourceId);
        $before = $source->getAttributes();

        $clone = $this->withToken($token)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$sourceId.'/clone', [
            'version' => '1.0.2',
            'confirm_authority' => true,
        ])->assertCreated()->assertJsonPath('template.status', 'draft');
        $draft = EmptyLegContractTemplate::query()->findOrFail((int) $clone->json('template.id'));
        $this->assertNotSame($sourceId, (int) $draft->id);
        foreach ([
            'legal_name', 'identification', 'contact', 'authorized_representative_user_id',
            'signature_order', 'authorized_representative_authority_confirmed',
            'authorized_representative_authority_reference',
        ] as $key) {
            $this->assertSame(data_get($source->company_snapshot, $key), data_get($draft->company_snapshot, $key));
        }
        $this->assertSame($source->legal_sections, $draft->legal_sections);
        $this->assertSame('pdf.empty_leg_contract_sky_group_draft', $draft->view_name);
        $this->assertNotEmpty($draft->view_sha256);
        $this->assertNotEmpty($draft->company_snapshot_sha256);
        $this->assertSame($before, $source->fresh()->getAttributes());
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'empty_leg_contract_template_cloned',
            'module' => 'empty_legs_contracts',
            'entity_id' => $draft->id,
        ]);

        $this->withToken($token)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$draft->id.'/submit')
            ->assertOk()->assertJsonPath('template.status', 'pending_approval');
        $this->withToken($token)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$draft->id.'/approve', [
            'approval_reference' => 'same-admin-must-not-approve',
        ])->assertForbidden();
        $reviewer = Usuario::factory()->create(['role' => 'admin']);
        $reviewerToken = TokenApi::issue($reviewer);
        $this->withToken($reviewerToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$draft->id.'/approve', [
            'approval_reference' => 'reviewed-template-1.0.2',
        ])->assertOk()->assertJsonPath('template.status', 'approved');
        $this->withToken($reviewerToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$draft->id.'/activate', [
            'scope' => 'test',
        ])->assertOk()->assertJsonStructure(['template' => ['test_activated_at']]);
        $activated = $draft->fresh();
        $this->assertNotNull($activated->test_activated_at);
        $this->assertNull($activated->live_activated_at);
    }

    public function test_sky_group_signers_resolve_from_the_template_and_booking_without_fixed_email_values(): void
    {
        $client = Usuario::factory()->create(['role' => 'client', 'email' => 'dynamic-client@example.test']);
        $representative = Usuario::factory()->create([
            'role' => 'admin', 'status' => 'active', 'email' => 'dynamic-representative@example.test', 'email_verified_at' => now(),
        ]);
        $booking = new EmptyLegBooking();
        $booking->setRelation('client', $client);
        $template = new EmptyLegContractTemplate([
            'view_name' => 'pdf.empty_leg_contract_sky_group_draft',
            'company_snapshot' => [
                'authorized_representative_user_id' => $representative->id,
                'signature_order' => 'representative_first',
                'authorized_representative_authority_confirmed' => true,
                'authorized_representative_authority_reference' => 'AUTHORITY-TEST-2026',
                'authorized_representative_authority_confirmed_by_user_id' => $representative->id,
                'authorized_representative_authority_confirmed_at' => now()->toIso8601String(),
            ],
        ]);

        $signatures = app(EmptyLegContractSignatoryResolver::class)->forBooking($booking, $template);

        $this->assertSame(['representative', 'client'], $signatures['order']);
        $this->assertSame($representative->email, $signatures['signers'][0]['email']);
        $this->assertSame((int) $representative->id, $signatures['signers'][0]['user_id']);
        $this->assertSame($client->email, $signatures['signers'][1]['email']);
        $this->assertSame('/sig_empty_leg_representative/', $signatures['signers'][0]['anchor']);
        $this->assertSame('/date_empty_leg_representative/', $signatures['signers'][0]['date_anchor']);
    }

    public function test_template_fingerprints_are_stable_when_json_object_key_order_changes(): void
    {
        $author = Usuario::factory()->create(['role' => 'admin']);
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $company = [
            'legal_name' => 'Synthetic Legal Entity',
            'identification' => 'Synthetic registration',
            'contact' => 'synthetic@example.test',
        ];
        $sections = [[
            'title' => 'Synthetic clause',
            'body' => 'Synthetic contractual text used to verify stable fingerprint serialization.',
        ]];
        $first = $registry->createDraft([
            'version' => 'fingerprint-'.Str::lower(Str::random(10)),
            'company_snapshot' => $company,
            'legal_sections' => $sections,
        ], (int) $author->id);
        $second = $registry->createDraft([
            'version' => 'fingerprint-'.Str::lower(Str::random(10)),
            'company_snapshot' => array_reverse($company, true),
            'legal_sections' => $sections,
        ], (int) $author->id);
        $registry->submit($first, (int) $author->id);
        $registry->submit($second, (int) $author->id);

        self::assertSame($first->fresh()->company_snapshot_sha256, $second->fresh()->company_snapshot_sha256);
        self::assertSame($first->fresh()->legal_content_sha256, $second->fresh()->legal_content_sha256);
        self::assertSame($first->fresh()->view_sha256, $second->fresh()->view_sha256);
    }

    public function test_admin_can_review_representative_candidates_without_automatically_assigning_one(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $eligible = Usuario::factory()->create([
            'name' => 'Representative Candidate TEST', 'role' => 'admin', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $ineligible = Usuario::factory()->create([
            'name' => 'Inactive Candidate TEST', 'role' => 'admin', 'status' => 'blocked', 'email_verified_at' => null,
        ]);
        $templateCount = EmptyLegContractTemplate::query()->count();

        $response = $this->withToken(TokenApi::issue($admin))
            ->getJson('/api/v1/admin/empty-leg-contract-templates/signatory-candidates')
            ->assertOk();
        $candidates = collect($response->json('representative_candidates'))->keyBy('id');
        $this->assertTrue($candidates[$eligible->id]['email_verified']);
        $this->assertSame('active', $candidates[$eligible->id]['account_status']);
        $this->assertFalse($candidates[$ineligible->id]['email_verified']);
        $this->assertSame('blocked', $candidates[$ineligible->id]['account_status']);
        $this->assertSame($templateCount, EmptyLegContractTemplate::query()->count());
    }

    public function test_admin_can_send_audited_verification_link_to_active_unverified_representative_candidate(): void
    {
        Notification::fake();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $candidate = Usuario::factory()->unverified()->create(['role' => 'admin', 'status' => 'active']);

        $this->withToken(TokenApi::issue($admin))
            ->postJson('/api/v1/admin/empty-leg-contract-templates/signatory-candidates/'.$candidate->id.'/verification-notification')
            ->assertOk()
            ->assertJsonPath('message', 'Enviamos un enlace de verificación al correo registrado de la cuenta.');

        Notification::assertSentTo($candidate, \App\Notifications\Auth\VerifyEmailNotification::class);
        $this->assertNull($candidate->fresh()->email_verified_at);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'admin_email_verification_link_sent',
            'module' => 'auth',
            'entity_id' => $candidate->id,
        ]);
    }

    public function test_admin_cannot_send_representative_verification_to_inactive_or_non_admin_accounts(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $inactiveAdmin = Usuario::factory()->unverified()->create(['role' => 'admin', 'status' => 'blocked']);
        $client = Usuario::factory()->unverified()->create(['role' => 'client', 'status' => 'active']);
        $token = TokenApi::issue($admin);

        $this->withToken($token)
            ->postJson('/api/v1/admin/empty-leg-contract-templates/signatory-candidates/'.$inactiveAdmin->id.'/verification-notification')
            ->assertStatus(409);
        $this->withToken($token)
            ->postJson('/api/v1/admin/empty-leg-contract-templates/signatory-candidates/'.$client->id.'/verification-notification')
            ->assertNotFound();
    }

    public function test_candidate_directory_reflects_signed_email_verification_after_refresh(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $candidate = Usuario::factory()->unverified()->create(['role' => 'admin', 'status' => 'active']);
        $token = TokenApi::issue($admin);

        $before = $this->withToken($token)
            ->getJson('/api/v1/admin/empty-leg-contract-templates/signatory-candidates')
            ->assertOk();
        $beforeCandidate = collect($before->json('representative_candidates'))->firstWhere('id', $candidate->id);
        $this->assertFalse($beforeCandidate['email_verified']);

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $candidate->id,
            'hash' => sha1($candidate->email),
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('verified', true);

        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/empty-leg-contract-templates/signatory-candidates')
            ->assertOk();
        $refreshed = collect($response->json('representative_candidates'))->firstWhere('id', $candidate->id);
        $this->assertTrue($refreshed['email_verified']);
    }

    public function test_sky_group_draft_requires_a_selected_representative_and_explicit_authority_review(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $version = 'sky-authority-required-'.Str::lower(Str::random(8));

        $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/empty-leg-contract-templates', [
            'version' => $version,
            'design' => 'sky_group_llc_executive',
            'company_snapshot' => ['legal_name' => 'SKY GROUP LLC', 'identification' => 'TEST ONLY', 'contact' => 'preview@example.test'],
            'legal_sections' => [['title' => 'Fixture clause', 'body' => 'Synthetic fixture content only for authority validation.']],
        ])->assertUnprocessable();

        $this->assertFalse(EmptyLegContractTemplate::query()->where('version', $version)->exists());
    }

    public function test_sky_group_signer_resolution_fails_closed_when_representative_is_not_approved_in_template(): void
    {
        $template = new EmptyLegContractTemplate([
            'view_name' => 'pdf.empty_leg_contract_sky_group_draft', 'company_snapshot' => [],
        ]);

        try {
            app(EmptyLegContractSignatoryResolver::class)->representativeForTemplate($template);
            $this->fail('A SKY GROUP template without a configured representative must not activate.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_empty_leg_docusign_manifest_requires_two_distinct_roles_and_correct_anchor_pairs(): void
    {
        $manifest = [
            ['role' => 'representative', 'recipient_id' => '2', 'routing_order' => '2', 'user_id' => 91, 'name' => 'Rep TEST',
                'email' => 'rep@example.test', 'embedded' => false, 'anchor' => '/sig_empty_leg_representative/', 'date_anchor' => '/date_empty_leg_representative/'],
            ['role' => 'client', 'recipient_id' => '1', 'routing_order' => '1', 'user_id' => 92, 'name' => 'Client TEST',
                'email' => 'client@example.test', 'embedded' => true, 'anchor' => '/sig_empty_leg_client/', 'date_anchor' => '/date_empty_leg_client/'],
        ];
        $service = app(DocuSignServicio::class);

        $this->assertSame($manifest, $service->validarManifestFirmantesEmptyLegs($manifest));
        $invalid = $manifest;
        $invalid[0]['date_anchor'] = '/date_empty_leg_client/';
        try {
            $service->validarManifestFirmantesEmptyLegs($invalid);
            $this->fail('A signer may not receive another role\'s signature date tab.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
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

    public function test_rejected_template_requires_reason_is_audited_and_cannot_be_resubmitted(): void
    {
        $submitter = Usuario::factory()->create(['role' => 'admin']);
        $reviewer = Usuario::factory()->create(['role' => 'admin']);
        $created = $this->withToken(TokenApi::issue($submitter))->postJson('/api/v1/admin/empty-leg-contract-templates', [
            'version' => 'reject-'.Str::lower(Str::random(8)),
            'company_snapshot' => ['legal_name' => 'Synthetic provider', 'identification' => 'SYNTHETIC-REJECT', 'contact' => 'reject@example.test'],
            'legal_sections' => [['title' => 'Fixture', 'body' => 'Synthetic content used only for a rejection transition test.']],
        ])->assertCreated();
        $templateId = (int) $created->json('template.id');
        $submitterToken = TokenApi::issue($submitter);
        $reviewerToken = TokenApi::issue($reviewer);
        $this->withToken($submitterToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId.'/submit')->assertOk();
        $this->withToken($reviewerToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId.'/reject', ['reason' => 'Synthetic review rejection reason.'])
            ->assertOk()->assertJsonPath('template.status', 'rejected')
            ->assertJsonPath('template.rejection_reason', 'Synthetic review rejection reason.');

        $rejected = EmptyLegContractTemplate::query()->findOrFail($templateId);
        $this->assertSame((int) $reviewer->id, (int) $rejected->rejected_by_user_id);
        $this->assertNotNull($rejected->rejected_at);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $reviewer->id,
            'action' => 'empty_leg_contract_template_rejected',
            'module' => 'empty_legs_contracts',
            'entity_id' => $templateId,
        ]);
        $this->withToken($submitterToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateId.'/submit')->assertStatus(409);
        $this->assertSame('rejected', $rejected->fresh()->status);
    }

    public function test_template_activation_is_scoped_independently_to_test_and_live(): void
    {
        $submitter = Usuario::factory()->create(['role' => 'admin']);
        $reviewer = Usuario::factory()->create(['role' => 'admin']);
        $submitterToken = TokenApi::issue($submitter);
        $reviewerToken = TokenApi::issue($reviewer);
        $templateIds = [];

        foreach (['test-scope-', 'live-scope-'] as $prefix) {
            $created = $this->withToken($submitterToken)->postJson('/api/v1/admin/empty-leg-contract-templates', [
                'version' => $prefix.Str::lower(Str::random(8)),
                'company_snapshot' => ['legal_name' => 'Synthetic provider', 'identification' => 'SYNTHETIC-SCOPE', 'contact' => 'scope@example.test'],
                'legal_sections' => [['title' => 'Fixture', 'body' => 'Synthetic content used only for scoped activation testing.']],
            ])->assertCreated();
            $id = (int) $created->json('template.id');
            $templateIds[] = $id;
            $this->withToken($submitterToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$id.'/submit')->assertOk();
            $this->withToken($reviewerToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$id.'/approve', [
                'approval_reference' => 'synthetic-scope-'.Str::lower(Str::random(8)),
            ])->assertOk();
        }

        $testActivation = $this->withToken($reviewerToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateIds[0].'/activate', ['scope' => 'test'])->assertOk();
        $this->assertIsString($testActivation->json('template.test_activated_at'));
        $registry = app(EmptyLegContractTemplateRegistry::class);
        $this->assertSame($templateIds[0], (int) $registry->active('test')?->id);
        $this->assertNull($registry->active('live'));

        $liveActivation = $this->withToken($reviewerToken)->postJson('/api/v1/admin/empty-leg-contract-templates/'.$templateIds[1].'/activate', ['scope' => 'live'])->assertOk();
        $this->assertIsString($liveActivation->json('template.live_activated_at'));
        $this->assertSame($templateIds[0], (int) $registry->active('test')?->id);
        $this->assertSame($templateIds[1], (int) $registry->active('live')?->id);
        $this->assertNull(EmptyLegContractTemplate::query()->whereNotNull('test_activated_at')->whereNotNull('live_activated_at')->first());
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
        $registry->activate($template, 'live');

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
            'stripe_status' => 'succeeded', 'livemode' => true, 'paid_at' => now(),
            'financial_scope' => 'live', 'stripe_mode' => 'live',
        ]);
    }
}
