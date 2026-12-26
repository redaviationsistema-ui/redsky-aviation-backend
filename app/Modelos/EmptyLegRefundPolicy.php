<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegRefundPolicy extends Model
{
    protected $fillable = [
        'version', 'trigger', 'refund_percent', 'status', 'created_by_user_id',
        'approved_by_user_id', 'approval_reference', 'submitted_at', 'approved_at',
        'activated_at', 'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'refund_percent' => 'integer', 'submitted_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime', 'activated_at' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'created_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'approved_by_user_id');
    }
}
