<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmptyLegTermsAcceptance extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'booking_id', 'user_id', 'terms_version_id', 'terms_sha256',
        'accepted_at', 'acceptance_method', 'idempotency_key_hash', 'evidence', 'created_at',
    ];

    protected function casts(): array
    {
        return ['accepted_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'evidence' => 'array'];
    }

    protected function performUpdate(\Illuminate\Database\Eloquent\Builder $query): bool
    {
        throw new LogicException('Terms acceptance evidence is append-only.');
    }

    protected function performDeleteOnModel(): void
    {
        throw new LogicException('Terms acceptance evidence is append-only.');
    }

    public function booking(): BelongsTo { return $this->belongsTo(EmptyLegBooking::class, 'booking_id'); }
    public function user(): BelongsTo { return $this->belongsTo(Usuario::class, 'user_id'); }
    public function termsVersion(): BelongsTo { return $this->belongsTo(EmptyLegTermsVersion::class, 'terms_version_id'); }
}
