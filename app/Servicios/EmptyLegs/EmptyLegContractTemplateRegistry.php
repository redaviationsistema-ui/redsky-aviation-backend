<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegContractTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class EmptyLegContractTemplateRegistry
{
    public function active(string $scope = 'live'): ?EmptyLegContractTemplate
    {
        abort_unless(in_array($scope, ['test', 'live'], true), 404, 'contract_template_scope_invalid');
        $column = $scope === 'test' ? 'test_activated_at' : 'live_activated_at';
        $template = EmptyLegContractTemplate::query()->whereNotNull($column)->orderByDesc($column)->first();
        if (! $template || ! $template->approved_at || ! $template->approval_reference) {
            return null;
        }

        if (! $this->integrityValid($template)) return null;
        if ($template->view_name === 'pdf.empty_leg_contract_sky_group_draft'
            && ! app(EmptyLegContractSignatoryResolver::class)->representativeConfigured($template)) return null;

        return $template;
    }

    public function createDraft(array $data, int $actorId): EmptyLegContractTemplate
    {
        $viewName = ($data['design'] ?? null) === 'sky_group_llc_executive'
            ? 'pdf.empty_leg_contract_sky_group_draft'
            : 'pdf.empty_leg_contract';
        $isSkyGroupDraft = $viewName === 'pdf.empty_leg_contract_sky_group_draft';
        Validator::make($data, [
            'version' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/'],
            'design' => ['sometimes', 'in:default,sky_group_llc_executive'],
            'company_snapshot' => ['required', 'array'],
            'company_snapshot.legal_name' => ['required', 'string', 'max:200'],
            'company_snapshot.identification' => ['required', 'string', 'max:120'],
            'company_snapshot.contact' => ['required', 'string', 'max:300'],
            'company_snapshot.authorized_representative_user_id' => [$isSkyGroupDraft ? 'required' : 'nullable', 'integer', 'exists:users,id'],
            'company_snapshot.signature_order' => [$isSkyGroupDraft ? 'required' : 'nullable', 'in:client_first,representative_first'],
            'company_snapshot.authorized_representative_authority_confirmed' => [$isSkyGroupDraft ? 'required' : 'sometimes', 'accepted'],
            'company_snapshot.authorized_representative_authority_reference' => [$isSkyGroupDraft ? 'required' : 'sometimes', 'string', 'min:8', 'max:160'],
            'legal_sections' => ['required', 'array', 'min:1'],
            'legal_sections.*.title' => ['required', 'string', 'max:160'],
            'legal_sections.*.body' => ['required', 'string', 'min:20', 'max:12000'],
        ])->validate();
        if ($isSkyGroupDraft) {
            $data['company_snapshot']['authorized_representative_authority_confirmed_by_user_id'] = $actorId;
            $data['company_snapshot']['authorized_representative_authority_confirmed_at'] = now()->toIso8601String();
        }
        $path = resource_path('views/'.str_replace('.', '/', $viewName).'.blade.php');
        abort_unless(is_file($path), 500, 'empty_leg_contract_view_missing');

        return EmptyLegContractTemplate::query()->create([
            'version' => $data['version'], 'status' => 'draft', 'view_name' => $viewName,
            'view_sha256' => hash_file('sha256', $path), 'company_snapshot' => $data['company_snapshot'],
            'company_snapshot_sha256' => $this->canonicalHash($data['company_snapshot']),
            'legal_sections' => array_values($data['legal_sections']), 'created_by_user_id' => $actorId,
        ]);
    }

    public function submit(EmptyLegContractTemplate $template, int $actorId): EmptyLegContractTemplate
    {
        return DB::transaction(function () use ($template, $actorId) {
            $locked = EmptyLegContractTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_unless($locked->status === 'draft', 409, 'template_not_draft');
            $locked->forceFill([
                'status' => 'pending_approval', 'submitted_by_user_id' => $actorId,
                'submitted_at' => now(), 'legal_content_sha256' => $this->legalHash($locked->legal_sections),
            ])->save();

            return $locked->fresh();
        }, 3);
    }

    public function approve(EmptyLegContractTemplate $template, int $actorId, string $reference): EmptyLegContractTemplate
    {
        Validator::make(['reference' => $reference], ['reference' => ['required', 'string', 'min:8', 'max:160']])->validate();

        return DB::transaction(function () use ($template, $actorId, $reference) {
            $locked = EmptyLegContractTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_unless($locked->status === 'pending_approval' && $locked->submitted_at, 409, 'template_not_pending_approval');
            abort_unless((int) $locked->submitted_by_user_id !== $actorId, 403, 'template_submitter_cannot_approve');
            abort_unless($this->integrityValid($locked), 409, 'template_integrity_invalid');
            $locked->forceFill(['status' => 'approved', 'approved_by_user_id' => $actorId, 'approval_reference' => trim($reference), 'approved_at' => now()])->save();

            return $locked->fresh();
        }, 3);
    }

    public function reject(EmptyLegContractTemplate $template, int $actorId, string $reason): EmptyLegContractTemplate
    {
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:10', 'max:2000']])->validate();

        return DB::transaction(function () use ($template, $actorId, $reason) {
            $locked = EmptyLegContractTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_unless($locked->status === 'pending_approval' && $locked->submitted_at, 409, 'template_not_pending_approval');
            abort_unless((int) $locked->submitted_by_user_id !== $actorId, 403, 'template_submitter_cannot_reject');
            abort_unless($this->integrityValid($locked), 409, 'template_integrity_invalid');
            $locked->forceFill(['status' => 'rejected', 'rejected_by_user_id' => $actorId, 'rejected_at' => now(), 'rejection_reason' => trim($reason)])->save();

            return $locked->fresh();
        }, 3);
    }

    public function activate(EmptyLegContractTemplate $template, string $scope): EmptyLegContractTemplate
    {
        abort_unless(in_array($scope, ['test', 'live'], true), 422, 'contract_template_scope_invalid');
        return DB::transaction(function () use ($template, $scope) {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(20261226, ?)', [$scope === 'test' ? 1 : 2]);
            }
            $locked = EmptyLegContractTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_unless(in_array($locked->status, ['approved', 'active'], true) && $locked->approved_at && $locked->approval_reference, 409, 'template_not_approved');
            abort_unless($this->integrityValid($locked), 409, 'template_integrity_invalid');
            if ($locked->view_name === 'pdf.empty_leg_contract_sky_group_draft') {
                app(EmptyLegContractSignatoryResolver::class)->representativeForTemplate($locked);
            }
            $scopeColumn = $scope === 'test' ? 'test_activated_at' : 'live_activated_at';
            EmptyLegContractTemplate::query()->whereNotNull($scopeColumn)->lockForUpdate()->get()->each(function (EmptyLegContractTemplate $previous) use ($scopeColumn): void {
                $otherScopeActive = $scopeColumn === 'test_activated_at'
                    ? $previous->live_activated_at !== null
                    : $previous->test_activated_at !== null;
                $previous->forceFill([$scopeColumn => null, 'status' => $otherScopeActive ? 'active' : 'approved'])->save();
            });
            $locked->forceFill(['status' => 'active', 'activated_at' => $locked->activated_at ?? now(), $scopeColumn => now()])->save();

            return $locked->fresh();
        }, 3);
    }

    public function retire(EmptyLegContractTemplate $template): EmptyLegContractTemplate
    {
        return DB::transaction(function () use ($template) {
            $locked = EmptyLegContractTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_unless(in_array($locked->status, ['active', 'approved'], true), 409, 'template_not_retirable');
            $locked->forceFill(['status' => 'retired', 'retired_at' => now(), 'test_activated_at' => null, 'live_activated_at' => null])->save();

            return $locked->fresh();
        }, 3);
    }

    private function legalHash(array $sections): string
    {
        return $this->canonicalHash($sections);
    }

    private function canonicalHash(array $value): string
    {
        $canonicalize = function (array $items) use (&$canonicalize): array {
            foreach ($items as $key => $item) {
                if (is_array($item)) {
                    $items[$key] = $canonicalize($item);
                }
            }
            if (! array_is_list($items)) {
                ksort($items, SORT_STRING);
            }

            return $items;
        };

        return hash('sha256', json_encode($canonicalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Resolve the exact immutable renderer bound to the approved fingerprint. */
    public function viewNameFor(EmptyLegContractTemplate $template): ?string
    {
        $expected = (string) $template->view_sha256;
        if (! preg_match('/^[a-f0-9]{64}$/D', $expected)) return null;

        $artifactKind = match ((string) $template->view_name) {
            'pdf.empty_leg_contract' => 'default',
            'pdf.empty_leg_contract_sky_group_draft' => 'sky_group_executive',
            default => null,
        };
        if ($artifactKind !== null) {
            $artifactName = 'pdf.empty_leg_contract_artifacts.'.$artifactKind.'.'.$expected;
            $artifactPath = resource_path('views/'.str_replace('.', '/', $artifactName).'.blade.php');
            if (is_file($artifactPath) && hash_equals($expected, hash_file('sha256', $artifactPath))) {
                return $artifactName;
            }
        }

        $currentPath = resource_path('views/'.str_replace('.', '/', (string) $template->view_name).'.blade.php');
        if (is_file($currentPath) && hash_equals($expected, hash_file('sha256', $currentPath))) {
            return (string) $template->view_name;
        }

        return null;
    }

    public function integrityValid(EmptyLegContractTemplate $template): bool
    {
        if ($this->viewNameFor($template) === null) {
            return false;
        }
        if (! is_array($template->legal_sections) || $template->legal_sections === [] || ! $template->legal_content_sha256) {
            return false;
        }
        if (! hash_equals($template->legal_content_sha256, $this->legalHash($template->legal_sections))) {
            return false;
        }

        return $template->company_snapshot_sha256 !== null
            && hash_equals($template->company_snapshot_sha256, $this->canonicalHash($template->company_snapshot ?? []));
    }
}
