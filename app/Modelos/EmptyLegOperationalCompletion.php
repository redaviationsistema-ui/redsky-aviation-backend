<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;

class EmptyLegOperationalCompletion extends Model
{
    protected $table = 'empty_leg_operational_completions';

    protected $fillable = ['empty_leg_id', 'completed_by_user_id', 'completion_note', 'completed_at'];

    protected function casts(): array
    {
        return ['completed_at' => 'immutable_datetime'];
    }
}
