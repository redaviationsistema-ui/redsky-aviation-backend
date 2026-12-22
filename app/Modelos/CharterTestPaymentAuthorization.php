<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CharterTestPaymentAuthorization extends Model
{
    protected $table = 'charter_test_payment_authorizations';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'authorized_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo { return $this->belongsTo(Usuario::class, 'user_id'); }
    public function authorizer(): BelongsTo { return $this->belongsTo(Usuario::class, 'authorized_by'); }
    public function revoker(): BelongsTo { return $this->belongsTo(Usuario::class, 'revoked_by'); }
}
