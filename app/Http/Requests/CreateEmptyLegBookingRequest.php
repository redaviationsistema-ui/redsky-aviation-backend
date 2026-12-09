<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateEmptyLegBookingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'between:1,32767'],
            'idempotency_key' => ['required', 'string', 'max:128', 'regex:/^[!-~]+$/D'],
            'client_id' => ['missing'], 'provider_id' => ['missing'], 'status' => ['missing'],
            'currency' => ['missing'], 'price_per_seat_minor' => ['missing'], 'unit_price_minor' => ['missing'],
            'deposit_percent' => ['missing'], 'expires_at' => ['missing'],
            'total_minor' => ['missing'], 'deposit_minor' => ['missing'], 'balance_minor' => ['missing'],
        ];
    }

    public function validationData(): array
    {
        return array_replace(parent::validationData(), [
            'idempotency_key' => trim((string) $this->header('Idempotency-Key')),
        ]);
    }
}
