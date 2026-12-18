<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;

class CharterManualPaymentReceipt extends Model
{
    protected $table = 'charter_manual_payment_receipts';
    protected $guarded = [];
    protected $hidden = ['reference_encrypted', 'reference_hash'];

    protected function casts(): array
    {
        return [
            'reference_encrypted' => 'encrypted',
            'received_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'amount_minor' => 'integer',
        ];
    }
}
