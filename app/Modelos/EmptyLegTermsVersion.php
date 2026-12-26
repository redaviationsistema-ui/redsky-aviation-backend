<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmptyLegTermsVersion extends Model
{
    protected $fillable = [
        'version', 'content', 'content_sha256', 'status', 'created_by_user_id',
        'approved_by_user_id', 'approval_reference', 'submitted_at', 'approved_at',
        'activated_at', 'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime', 'retired_at' => 'immutable_datetime',
        ];
    }

    public function createdBy(): BelongsTo { return $this->belongsTo(Usuario::class, 'created_by_user_id'); }
    public function approvedBy(): BelongsTo { return $this->belongsTo(Usuario::class, 'approved_by_user_id'); }
    public function acceptances(): HasMany { return $this->hasMany(EmptyLegTermsAcceptance::class, 'terms_version_id'); }
}
