<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegTestAccount extends Model
{
    protected $fillable = ['user_id', 'authorized_by', 'active', 'reason'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function user(): BelongsTo { return $this->belongsTo(Usuario::class, 'user_id'); }
    public function authorizer(): BelongsTo { return $this->belongsTo(Usuario::class, 'authorized_by'); }
}
