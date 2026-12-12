<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateEmptyLegPaymentIntentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'purpose' => ['required', 'string', Rule::in(['deposit', 'balance', 'full'])],
            'amount' => ['prohibited'],
            'currency' => ['prohibited'],
        ];
    }
}
