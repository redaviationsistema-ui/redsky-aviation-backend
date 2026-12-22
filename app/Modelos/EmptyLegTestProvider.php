<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegTestProvider extends Model
{
    protected $fillable = ['provider_id', 'authorized_by', 'active', 'reason'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function provider(): BelongsTo { return $this->belongsTo(Proveedor::class, 'provider_id'); }
    public function authorizer(): BelongsTo { return $this->belongsTo(Usuario::class, 'authorized_by'); }
}
