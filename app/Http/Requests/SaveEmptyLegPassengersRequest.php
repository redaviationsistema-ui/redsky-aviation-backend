<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveEmptyLegPassengersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'passengers' => ['present', 'array', 'list', 'max:32767'],
            'passengers.*' => ['required', 'array:full_name'],
            'passengers.*.full_name' => ['required', 'string', 'max:160'],
        ];
    }
}
