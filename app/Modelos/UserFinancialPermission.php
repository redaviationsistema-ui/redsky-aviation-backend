<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserFinancialPermission extends Model
{
    protected $fillable = [
        'user_id', 'financial_permission_id', 'granted_by_user_id', 'reason', 'granted_at', 'is_active',
        'revoked_by_user_id', 'revoked_reason', 'revoked_at',
    ];

    protected function casts(): array
    {
        return ['granted_at' => 'datetime', 'revoked_at' => 'datetime', 'is_active' => 'boolean'];
    }

    public function user(): BelongsTo { return $this->belongsTo(Usuario::class, 'user_id'); }
    public function permission(): BelongsTo { return $this->belongsTo(FinancialPermission::class, 'financial_permission_id'); }
    public function grantedBy(): BelongsTo { return $this->belongsTo(Usuario::class, 'granted_by_user_id'); }
    public function revokedBy(): BelongsTo { return $this->belongsTo(Usuario::class, 'revoked_by_user_id'); }
}
