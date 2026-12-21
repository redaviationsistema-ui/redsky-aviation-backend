<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegContractTemplate;
use App\Servicios\EmptyLegs\EmptyLegContractTemplateRegistry;
use Illuminate\Http\Request;

class EmptyLegContractTemplateAdminControlador extends ControladorBase
{
    public function __construct(private readonly EmptyLegContractTemplateRegistry $templates) {}

    public function store(Request $request)
    {
        $template = $this->templates->createDraft($request->all(), (int) $request->user()->id);
        $this->writeAudit($request, 'empty_leg_contract_template_created', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success', 'metadata' => ['version' => $template->version]]);

        return $this->ok(['template' => $this->summary($template)], 201);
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

    public function activate(Request $request, EmptyLegContractTemplate $template)
    {
        $template = $this->templates->activate($template);
        $this->writeAudit($request, 'empty_leg_contract_template_activated', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success', 'metadata' => ['version' => $template->version]]);

        return $this->ok(['template' => $this->summary($template)]);
    }

    public function retire(Request $request, EmptyLegContractTemplate $template)
    {
        $template = $this->templates->retire($template);
        $this->writeAudit($request, 'empty_leg_contract_template_retired', 'empty_legs_contracts', context: ['entity' => 'empty_leg_contract_template', 'entity_id' => $template->id, 'result' => 'success', 'metadata' => ['version' => $template->version]]);

        return $this->ok(['template' => $this->summary($template)]);
    }

    private function summary(EmptyLegContractTemplate $template): array
    {
        return ['id' => $template->id, 'version' => $template->version, 'status' => $template->status, 'view_sha256' => $template->view_sha256, 'legal_content_sha256' => $template->legal_content_sha256, 'submitted_at' => $template->submitted_at?->toIso8601String(), 'approved_at' => $template->approved_at?->toIso8601String(), 'activated_at' => $template->activated_at?->toIso8601String()];
    }
}
