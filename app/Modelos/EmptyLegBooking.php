<?php

namespace App\Modelos;

use App\Enumeraciones\EmptyLegBookingStatus as Status;
use App\Enumeraciones\EmptyLegFinancialStatus as FinancialStatus;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EmptyLegBooking extends Model
{
    protected $fillable = [
        'folio', 'client_id', 'quantity', 'status', 'unit_price_minor', 'currency',
        'total_minor', 'deposit_percent', 'deposit_minor', 'balance_minor', 'expires_at',
        'paid_minor', 'refunded_minor', 'financial_status', 'balance_due_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'status' => Status::class,
            'expires_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'financial_status' => FinancialStatus::class,
            'paid_minor' => 'integer',
            'refunded_minor' => 'integer',
            'balance_due_at' => 'immutable_datetime',
            'is_test' => 'boolean',
        ];
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(EmptyLegPublication::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function passengers(): HasMany
    {
        return $this->hasMany(EmptyLegPassenger::class, 'booking_id')->orderBy('position');
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(EmptyLegPaymentAttempt::class, 'booking_id');
    }

    public function financialExceptions(): HasMany
    {
        return $this->hasMany(EmptyLegFinancialException::class, 'booking_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(EmptyLegRefund::class, 'booking_id');
    }

    public function contract(): HasOne
    {
        return $this->hasOne(EmptyLegContract::class, 'empty_leg_booking_id');
    }

    public function termsAcceptances(): HasMany
    {
        return $this->hasMany(EmptyLegTermsAcceptance::class, 'booking_id');
    }

    public function effectiveStatus(DateTimeInterface $now): Status
    {
        return $this->status === Status::Held && $this->expires_at <= $now ? Status::Expired : $this->status;
    }

    public function scopeExpiring(Builder $query, DateTimeInterface $now): Builder
    {
        return $query->where('status', Status::Held->value)->where('expires_at', '<=', $now->format('Y-m-d H:i:sP'));
    }
}
