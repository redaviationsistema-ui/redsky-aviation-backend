<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegContractTemplate extends Model
{
    protected $fillable = [
        'version', 'status', 'view_name', 'view_sha256', 'company_snapshot', 'legal_sections',
        'legal_content_sha256', 'company_snapshot_sha256', 'created_by_user_id', 'submitted_by_user_id', 'approved_by_user_id',
        'approval_reference', 'submitted_at', 'approved_at', 'activated_at', 'retired_at',
        'rejected_by_user_id', 'rejected_at', 'rejection_reason', 'test_activated_at', 'live_activated_at',
    ];

    protected function casts(): array
    {
        return [
            'company_snapshot' => 'array', 'legal_sections' => 'array',
            'submitted_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime', 'retired_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime', 'test_activated_at' => 'immutable_datetime',
            'live_activated_at' => 'immutable_datetime',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'created_by_user_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'submitted_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'approved_by_user_id');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'rejected_by_user_id');
    }
}
