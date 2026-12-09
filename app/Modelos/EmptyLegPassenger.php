<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegPassenger extends Model
{
    protected $fillable = ['position', 'full_name'];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['full_name' => 'encrypted'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EmptyLegBooking::class);
    }
}
