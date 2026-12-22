<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CharterPaymentOperation extends Model
{
    protected $table = 'charter_payment_operations';

    protected $guarded = [];

    protected $hidden = ['client_secret'];

    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'response_payload' => 'array',
            'client_secret' => 'encrypted',
            'livemode' => 'boolean',
            'last_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reserva::class);
    }

    public function flightRequest(): BelongsTo
    {
        return $this->belongsTo(SolicitudVuelo::class, 'flight_request_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Pago::class, 'payment_id');
    }

    public function testAuthorization(): BelongsTo
    {
        return $this->belongsTo(CharterTestPaymentAuthorization::class, 'test_authorization_id');
    }
}
