<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegTermsVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class EmptyLegTermsRegistry
{
    public function createDraft(array $data, int $actorId): EmptyLegTermsVersion
    {
        Validator::make($data, [
            'version' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/'],
            'content' => ['required', 'string', 'min:100', 'max:100000'],
        ])->validate();

        return EmptyLegTermsVersion::query()->create([
            'version' => $data['version'], 'content' => $data['content'],
            'content_sha256' => hash('sha256', $data['content']), 'status' => 'draft',
            'created_by_user_id' => $actorId,
        ]);
    }

    public function submit(EmptyLegTermsVersion $terms, int $actorId): EmptyLegTermsVersion
    {
        return DB::transaction(function () use ($terms, $actorId): EmptyLegTermsVersion {
            $locked = EmptyLegTermsVersion::query()->lockForUpdate()->findOrFail($terms->id);
            abort_unless($locked->status === 'draft'
                && hash_equals((string) $locked->content_sha256, hash('sha256', (string) $locked->content)), 409, 'terms_not_valid_draft');
            $locked->forceFill(['status' => 'pending_approval', 'created_by_user_id' => $locked->created_by_user_id ?: $actorId, 'submitted_at' => now('UTC')])->save();

            return $locked->fresh();
        }, 3);
    }

    public function approve(EmptyLegTermsVersion $terms, int $actorId, string $reference): EmptyLegTermsVersion
    {
        Validator::make(['reference' => $reference], ['reference' => ['required', 'string', 'min:8', 'max:160']])->validate();

        return DB::transaction(function () use ($terms, $actorId, $reference): EmptyLegTermsVersion {
            $locked = EmptyLegTermsVersion::query()->lockForUpdate()->findOrFail($terms->id);
            abort_unless($locked->status === 'pending_approval' && $locked->submitted_at, 409, 'terms_not_pending_approval');
            abort_unless((int) $locked->created_by_user_id !== $actorId, 403, 'terms_submitter_cannot_approve');
            abort_unless(hash_equals((string) $locked->content_sha256, hash('sha256', (string) $locked->content)), 409, 'terms_integrity_invalid');
            $locked->forceFill([
                'status' => 'approved', 'approved_by_user_id' => $actorId,
                'approval_reference' => trim($reference), 'approved_at' => now('UTC'),
            ])->save();

            return $locked->fresh();
        }, 3);
    }

    public function activate(EmptyLegTermsVersion $terms): EmptyLegTermsVersion
    {
        return DB::transaction(function () use ($terms): EmptyLegTermsVersion {
            $locked = EmptyLegTermsVersion::query()->lockForUpdate()->findOrFail($terms->id);
            abort_unless($locked->status === 'approved' && $locked->approved_at && filled($locked->approval_reference), 409, 'terms_not_approved');
            abort_unless(hash_equals((string) $locked->content_sha256, hash('sha256', (string) $locked->content)), 409, 'terms_integrity_invalid');
            EmptyLegTermsVersion::query()->where('status', 'active')->lockForUpdate()->update([
                'status' => 'retired', 'retired_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $locked->forceFill(['status' => 'active', 'activated_at' => now('UTC')])->save();

            return $locked->fresh();
        }, 3);
    }

    public function retire(EmptyLegTermsVersion $terms): EmptyLegTermsVersion
    {
        return DB::transaction(function () use ($terms): EmptyLegTermsVersion {
            $locked = EmptyLegTermsVersion::query()->lockForUpdate()->findOrFail($terms->id);
            abort_unless(in_array($locked->status, ['active', 'approved'], true), 409, 'terms_not_retirable');
            $locked->forceFill(['status' => 'retired', 'retired_at' => now('UTC')])->save();

            return $locked->fresh();
        }, 3);
    }
}
