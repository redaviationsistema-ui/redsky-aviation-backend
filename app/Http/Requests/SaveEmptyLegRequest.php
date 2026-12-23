<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveEmptyLegRequest extends FormRequest
{
    public function rules(): array
    {
        $presence = $this->isMethod('POST') ? 'required' : 'sometimes';
        $instant = ['required', 'date', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.v\Z,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.u\Z'];

        $aircraftReferenceId = $this->isMethod('POST')
            ? ['sometimes', 'required_without:aircraft_id', 'integer', 'min:1', Rule::prohibitedIf($this->filled('aircraft_id'))]
            : ['missing'];

        return [
            'aircraft_id' => [$this->isMethod('POST') ? 'required_without:aircraft_reference_id' : 'sometimes', 'nullable', 'integer', 'min:1', Rule::prohibitedIf($this->filled('aircraft_reference_id'))],
            'aircraft_reference_id' => $aircraftReferenceId,
            'origin_airport_id' => [$presence, 'required', 'integer', 'min:1'],
            'destination_airport_id' => [$presence, 'required', 'integer', 'min:1'],
            'origin_timezone' => ['sometimes', 'nullable', 'string', 'max:100', Rule::in([...\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), 'UTC'])],
            'destination_timezone' => ['sometimes', 'nullable', 'string', 'max:100', Rule::in([...\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), 'UTC'])],
            'departure_at' => [$presence, ...$instant],
            'arrival_at' => [$presence, ...$instant],
            'booking_deadline_at' => [$presence, ...$instant],
            'offered_seats' => [$presence, 'required', 'integer', 'between:1,32767'],
            'price_per_seat_minor' => [$presence, 'required', 'integer', 'between:1,9007199254740991'],
            'currency' => [$presence, 'required', 'regex:/^[A-Z]{3}$/D'],
            'deposit_percent' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'provider_id' => ['missing'],
            'status' => ['missing'],
        ];
    }
}
