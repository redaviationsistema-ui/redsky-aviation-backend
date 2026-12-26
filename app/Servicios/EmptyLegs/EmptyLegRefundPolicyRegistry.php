<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegRefundPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class EmptyLegRefundPolicyRegistry
{
    public const TRIGGER = 'contract_rejected_before_signature';

    public function createDraft(array $data, int $actorId): EmptyLegRefundPolicy
    {
        Validator::make($data, [
            'version' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/'],
            'refund_percent' => ['required', 'integer', 'min:0', 'max:100'],
        ])->validate();

        return EmptyLegRefundPolicy::query()->create([
            'version' => $data['version'], 'trigger' => self::TRIGGER,
            'refund_percent' => (int) $data['refund_percent'], 'status' => 'draft',
            'created_by_user_id' => $actorId,
        ]);
    }

    public function submit(EmptyLegRefundPolicy $policy): EmptyLegRefundPolicy
    {
        return DB::transaction(function () use ($policy): EmptyLegRefundPolicy {
            $locked = EmptyLegRefundPolicy::query()->lockForUpdate()->findOrFail($policy->id);
            abort_unless($locked->status === 'draft', 409, 'refund_policy_not_draft');
            $locked->forceFill(['status' => 'pending_approval', 'submitted_at' => now('UTC')])->save();

            return $locked->fresh();
        }, 3);
    }

    public function approve(EmptyLegRefundPolicy $policy, int $actorId, string $reference): EmptyLegRefundPolicy
    {
        Validator::make(['reference' => $reference], ['reference' => ['required', 'string', 'min:8', 'max:160']])->validate();

        return DB::transaction(function () use ($policy, $actorId, $reference): EmptyLegRefundPolicy {
            $locked = EmptyLegRefundPolicy::query()->lockForUpdate()->findOrFail($policy->id);
            abort_unless($locked->status === 'pending_approval' && $locked->submitted_at, 409, 'refund_policy_not_pending_approval');
            abort_unless((int) $locked->created_by_user_id !== $actorId, 403, 'refund_policy_submitter_cannot_approve');
            $locked->forceFill([
                'status' => 'approved', 'approved_by_user_id' => $actorId,
                'approval_reference' => trim($reference), 'approved_at' => now('UTC'),
            ])->save();

            return $locked->fresh();
        }, 3);
    }

    public function activate(EmptyLegRefundPolicy $policy): EmptyLegRefundPolicy
    {
        return DB::transaction(function () use ($policy): EmptyLegRefundPolicy {
            $locked = EmptyLegRefundPolicy::query()->lockForUpdate()->findOrFail($policy->id);
            abort_unless($locked->status === 'approved' && $locked->approved_at && filled($locked->approval_reference), 409, 'refund_policy_not_approved');
            EmptyLegRefundPolicy::query()->where('trigger', self::TRIGGER)->where('status', 'active')->lockForUpdate()->get()
                ->each(fn (EmptyLegRefundPolicy $active) => $active->forceFill(['status' => 'retired', 'retired_at' => now('UTC')])->save());
            $locked->forceFill(['status' => 'active', 'activated_at' => now('UTC')])->save();

            return $locked->fresh();
        }, 3);
    }

    public function retire(EmptyLegRefundPolicy $policy): EmptyLegRefundPolicy
    {
        return DB::transaction(function () use ($policy): EmptyLegRefundPolicy {
            $locked = EmptyLegRefundPolicy::query()->lockForUpdate()->findOrFail($policy->id);
            abort_unless(in_array($locked->status, ['active', 'approved'], true), 409, 'refund_policy_not_retirable');
            $locked->forceFill(['status' => 'retired', 'retired_at' => now('UTC')])->save();

            return $locked->fresh();
        }, 3);
    }
}
