<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegContractTemplate;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmptyLegContractTemplateAdminControlador extends ControladorBase
{
    public function __construct(private readonly EmptyLegContractTemplateRegistry $templates) {}

    public function signatoryCandidates(): JsonResponse
    {
        $candidates = Usuario::query()
            ->where('role', Usuario::ROLE_ADMIN)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'status', 'email_verified_at'])
            ->map(fn (Usuario $user): array => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'role' => (string) $user->role,
                'account_status' => (string) $user->status,
                'email_verified' => $user->email_verified_at !== null,
                'email_masked' => $this->maskEmail((string) $user->email),
                'represented_party' => 'SKY GROUP LLC',
            ])->values();

        return $this->ok(['representative_candidates' => $candidates]);
    }

    public function sendRepresentativeVerification(Request $request, Usuario $user): JsonResponse
    {
        abort_unless($user->role === Usuario::ROLE_ADMIN, 404, 'No se encontró una cuenta administrativa candidata.');
        abort_unless($user->status === 'active', 409, 'Solo se puede enviar la verificación a una cuenta activa.');
        abort_if($user->hasVerifiedEmail(), 409, 'El correo de esta cuenta ya está verificado.');

        $user->sendEmailVerificationNotification();
        $this->writeAudit($request, 'admin_email_verification_link_sent', 'auth',
            'Un administrador solicitó un enlace de verificación para una cuenta administrativa candidata.', [
                'entity' => 'users',
                'entity_id' => $user->id,
                'new_values' => ['target_user_id' => (int) $user->id, 'email_verified' => false],
            ]);

        return $this->ok(['message' => 'Enviamos un enlace de verificación al correo registrado de la cuenta.']);
    }

    public function store(Request $request)
    {
        $template = $this->templates->createDraft($request->all(), (int) $request->user()->id);
        $this->writeAudit($request, 'empty_leg_contract_template_created', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success', 'metadata' => ['version' => $template->version]]);

        return $this->ok(['template' => $this->summary($template)], 201);
    }

    /** Create an immutable new draft from an existing template's reviewed content. */
    public function cloneDraft(Request $request, EmptyLegContractTemplate $template): JsonResponse
    {
        $data = $request->validate([
            'version' => [
                'required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('empty_leg_contract_templates', 'version'),
            ],
            'confirm_authority' => [
                $template->view_name === 'pdf.empty_leg_contract_sky_group_draft' ? 'required' : 'sometimes',
                'accepted',
            ],
        ]);
        abort_unless(is_array($template->company_snapshot) && is_array($template->legal_sections), 409, 'template_content_unavailable');

        $draft = $this->templates->createDraft([
            'version' => $data['version'],
            'design' => $template->view_name === 'pdf.empty_leg_contract_sky_group_draft'
                ? 'sky_group_llc_executive' : 'default',
            'company_snapshot' => $template->company_snapshot,
            'legal_sections' => $template->legal_sections,
        ], (int) $request->user()->id);

        $this->writeAudit($request, 'empty_leg_contract_template_cloned', 'empty_legs_contracts', context: [
            'entity' => 'empty_leg_contract_template', 'entity_id' => $draft->id, 'result' => 'success',
            'metadata' => ['source_template_id' => (int) $template->id, 'source_version' => $template->version,
                'version' => $draft->version],
        ]);

        return $this->ok(['template' => $this->summary($draft)], 201);
    }

    public function submit(Request $request, EmptyLegContractTemplate $template)
    {
        $template = $this->templates->submit($template, (int) $request->user()->id);
        $this->writeAudit($request, 'empty_leg_contract_template_submitted', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success']);

        return $this->ok(['template' => $this->summary($template)]);
    }

    public function approve(Request $request, EmptyLegContractTemplate $template)
    {
        $data = $request->validate(['approval_reference' => ['required', 'string', 'min:8', 'max:160']]);
        $template = $this->templates->approve($template, (int) $request->user()->id, $data['approval_reference']);
        $this->writeAudit($request, 'empty_leg_contract_template_approved', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success', 'metadata' => ['version' => $template->version, 'approval_reference' => $template->approval_reference]]);

        return $this->ok(['template' => $this->summary($template)]);
    }

    public function reject(Request $request, EmptyLegContractTemplate $template)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $template = $this->templates->reject($template, (int) $request->user()->id, $data['reason']);
        $this->writeAudit($request, 'empty_leg_contract_template_rejected', 'empty_legs_contracts', context: [
            'entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success',
            'metadata' => ['version' => $template->version, 'reason' => $template->rejection_reason],
        ]);

        return $this->ok(['template' => $this->summary($template)]);
    }

    public function activate(Request $request, EmptyLegContractTemplate $template)
    {
        $data = $request->validate(['scope' => ['required', 'in:test,live']]);
        $template = $this->templates->activate($template, $data['scope']);
        $this->writeAudit($request, 'empty_leg_contract_template_activated', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success', 'metadata' => ['version' => $template->version, 'scope' => $data['scope']]]);

        return $this->ok(['template' => $this->summary($template)]);
    }

    public function retire(Request $request, EmptyLegContractTemplate $template)
    {
        $template = $this->templates->retire($template);
        $this->writeAudit($request, 'empty_leg_contract_template_retired', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success', 'metadata' => ['version' => $template->version]]);

        return $this->ok(['template' => $this->summary($template)]);
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', trim($email), 2), 2, '');
        if ($local === '' || $domain === '') return 'Correo no disponible';
        $visible = mb_substr($local, 0, 1);
        return $visible.str_repeat('•', max(2, min(6, mb_strlen($local) - 1))).'@'.$domain;
    }

    private function summary(EmptyLegContractTemplate $template): array
    {
        return ['id' => $template->id, 'version' => $template->version, 'status' => $template->status, 'view_sha256' => $template->view_sha256, 'legal_content_sha256' => $template->legal_content_sha256, 'submitted_at' => $template->submitted_at?->toIso8601String(), 'approved_at' => $template->approved_at?->toIso8601String(), 'activated_at' => $template->activated_at?->toIso8601String(), 'rejected_at' => $template->rejected_at?->toIso8601String(), 'rejection_reason' => $template->rejection_reason, 'test_activated_at' => $template->test_activated_at?->toIso8601String(), 'live_activated_at' => $template->live_activated_at?->toIso8601String()];
    }
}
