<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLegTermsVersion;
use App\Servicios\EmptyLegs\EmptyLegTermsRegistry;
use Illuminate\Http\Request;

final class EmptyLegTermsAdminControlador extends ControladorBase
{
    public function index()
    {
        return $this->ok(['terms_versions' => EmptyLegTermsVersion::query()->latest('id')->limit(100)->get()->map(fn ($terms) => $this->summary($terms))]);
    }

    public function store(Request $request, EmptyLegTermsRegistry $registry)
    {
        $terms = $registry->createDraft($request->all(), (int) $request->user()->id);
        $this->writeAudit($request, 'empty_leg_terms_version_created', 'empty_legs_contracts', context: [
            'entity' => 'empty_leg_terms_version', 'entity_id' => $terms->id, 'result' => 'success', 'metadata' => ['version' => $terms->version],
        ]);

        return $this->ok(['terms' => $this->summary($terms)], 201);
    }

    public function submit(Request $request, EmptyLegTermsVersion $terms, EmptyLegTermsRegistry $registry)
    {
        $terms = $registry->submit($terms, (int) $request->user()->id);
        $this->audit($request, 'submitted', $terms);

        return $this->ok(['terms' => $this->summary($terms)]);
    }

    public function approve(Request $request, EmptyLegTermsVersion $terms, EmptyLegTermsRegistry $registry)
    {
        $data = $request->validate(['approval_reference' => ['required', 'string', 'min:8', 'max:160']]);
        $terms = $registry->approve($terms, (int) $request->user()->id, $data['approval_reference']);
        $this->audit($request, 'approved', $terms);

        return $this->ok(['terms' => $this->summary($terms)]);
    }

    public function activate(Request $request, EmptyLegTermsVersion $terms, EmptyLegTermsRegistry $registry)
    {
        $terms = $registry->activate($terms);
        $this->audit($request, 'activated', $terms);

        return $this->ok(['terms' => $this->summary($terms)]);
    }

    public function retire(Request $request, EmptyLegTermsVersion $terms, EmptyLegTermsRegistry $registry)
    {
        $terms = $registry->retire($terms);
        $this->audit($request, 'retired', $terms);

        return $this->ok(['terms' => $this->summary($terms)]);
    }

    private function audit(Request $request, string $action, EmptyLegTermsVersion $terms): void
    {
        $this->writeAudit($request, 'empty_leg_terms_version_'.$action, 'empty_legs_contracts', context: [
            'entity' => 'empty_leg_terms_version', 'entity_id' => $terms->id, 'result' => 'success',
            'metadata' => ['version' => $terms->version, 'status' => $terms->status, 'content_sha256' => $terms->content_sha256],
        ]);
    }

    private function summary(EmptyLegTermsVersion $terms): array
    {
        return [
            'id' => (int) $terms->id, 'version' => $terms->version, 'status' => $terms->status,
            'content_sha256' => $terms->content_sha256, 'approval_reference' => $terms->approval_reference,
            'created_by_user_id' => $terms->created_by_user_id, 'approved_by_user_id' => $terms->approved_by_user_id,
            'submitted_at' => $terms->submitted_at?->toIso8601String(), 'approved_at' => $terms->approved_at?->toIso8601String(),
            'activated_at' => $terms->activated_at?->toIso8601String(), 'retired_at' => $terms->retired_at?->toIso8601String(),
        ];
    }
}
