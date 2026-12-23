<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $provider_id
 * @property int|null $test_source_aircraft_id
 * @property string|null $model
 * @property string|null $manufacturer
 * @property string|null $category
 * @property int|null $capacity
 * @property string|null $base_airport
 * @property int|null $base_airport_id
 * @property int|null $range_km
 * @property int|null $speed_kmh
 * @property string|null $currency
 * @property string|null $status
 * @property mixed $hourly_rate
 * @property mixed $airport_expenses_usd
 * @property mixed $minimum_hours
 * @property mixed $minimum_route_price
 * @property mixed $climb_descent_minutes
 * @property mixed $operational_cost
 * @property mixed $repositioning_fee
 * @property mixed $overnight_fee
 * @property-read \App\Modelos\Proveedor|null $provider
 * @property-read \App\Modelos\Aeropuerto|null $baseAirport
 */
class Aeronave extends Model
{
    public const CLIMB_DESCENT_SOURCE_MANUAL = 'manual';

    public const CLIMB_DESCENT_SOURCE_CATEGORY_DEFAULT = 'category_default';

    public const CLIMB_DESCENT_SOURCE_PROFILE_DB = 'profile_db';

    public const CLIMB_DESCENT_SOURCE_GLOBAL_DEFAULT = 'global_default';

    public const CLIMB_DESCENT_SOURCE_LEGACY_UNKNOWN = 'legacy_unknown';

    protected $table = 'aircraft';

    private bool $baseAirportResolved = false;

    private ?string $resolvedBaseAirportCodeCache = null;

    use HasFactory;

    protected static function newFactory()
    {
        return \Database\Factories\AeronaveFactory::new();
    }

    protected $fillable = [
        'provider_id',
        'model',
        'manufacturer',
        'category',
        'model_year',
        'registration',
        'capacity',
        'base_airport',
        'base_airport_id',
        'range_km',
        'speed_kmh',
        'coverage',
        'amenities',
        'hourly_rate',
        'airport_expenses_usd',
        'minimum_hours',
        'minimum_route_price',
        'climb_descent_minutes',
        'climb_descent_source',
        'operational_cost',
        'fuel_burn_gph',
        'engine_reserve_rate',
        'insurance_rate',
        'maintenance_rate',
        'crew_rate',
        'repositioning_fee',
        'overnight_fee',
        'currency',
        'status',
        'is_active',
        'operational_status',
        'validation_status',
        'activated_at',
        'approved_at',
        'billing_status',
        'billing_plan_id',
        'subscription_status',
        'subscription_started_at',
        'subscription_ends_at',
        'last_payment_at',
        'security_filter',
        'security_score',
        'airworthiness_status',
        'last_maintenance_at',
        'engine_run_at',
        'captain_training_at',
        'lodging_location',
        'client_fbo',
        'dispatch_center',
        'dispatch_notes',
        'security_notes',
    ];

    protected function casts(): array
    {
        return [
            'is_test' => 'boolean',
            'model_year' => 'integer',
            'capacity' => 'integer',
            'range_km' => 'integer',
            'speed_kmh' => 'integer',
            'hourly_rate' => 'decimal:2',
            'airport_expenses_usd' => 'decimal:2',
            'minimum_hours' => 'decimal:2',
            'minimum_route_price' => 'decimal:2',
            'climb_descent_minutes' => 'integer',
            'climb_descent_source' => 'string',
            'operational_cost' => 'decimal:2',
            'fuel_burn_gph' => 'decimal:2',
            'engine_reserve_rate' => 'decimal:2',
            'insurance_rate' => 'decimal:2',
            'maintenance_rate' => 'decimal:2',
            'crew_rate' => 'decimal:2',
            'repositioning_fee' => 'decimal:2',
            'overnight_fee' => 'decimal:2',
            'billing_plan_id' => 'integer',
            'security_score' => 'integer',
            'is_active' => 'boolean',
            'approved_at' => 'datetime',
            'activated_at' => 'datetime',
            'subscription_started_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
            'last_payment_at' => 'datetime',
            'last_maintenance_at' => 'date',
            'engine_run_at' => 'date',
            'captain_training_at' => 'date',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'provider_id');
    }

    public function baseAirport(): BelongsTo
    {
        return $this->belongsTo(Aeropuerto::class, 'base_airport_id');
    }

    public function testSourceAircraft(): BelongsTo
    {
        return $this->belongsTo(self::class, 'test_source_aircraft_id');
    }

    public function availability(): HasMany
    {
        return $this->hasMany(DisponibilidadAeronave::class, 'aircraft_id');
    }

    public function availabilityBlocks(): HasMany
    {
        return $this->hasMany(AircraftAvailabilityBlock::class, 'aircraft_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ImagenAeronave::class, 'aircraft_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DocumentoAeronave::class, 'aircraft_id');
    }

    public function suscripcionesAeronave(): HasMany
    {
        return $this->hasMany(SuscripcionAeronave::class, 'aircraft_id');
    }

    public function resolvedBaseAirportCode(): ?string
    {
        if ($this->baseAirportResolved) {
            return $this->resolvedBaseAirportCodeCache;
        }

        $this->baseAirportResolved = true;

        if ($this->relationLoaded('baseAirport')) {
            $relationCode = strtoupper(trim((string) ($this->baseAirport?->icao ?: $this->baseAirport?->iata ?: '')));
            if ($relationCode !== '') {
                return $this->resolvedBaseAirportCodeCache = $relationCode;
            }
        }

        $directCode = strtoupper(trim((string) ($this->base_airport ?? '')));
        if ($directCode !== '') {
            return $this->resolvedBaseAirportCodeCache = $directCode;
        }

        return $this->resolvedBaseAirportCodeCache = null;
    }

    public function isAdministrativelyApproved(): bool
    {
        if ($this->approved_at !== null) {
            return true;
        }

        $explicitStatus = $this->resolvedApprovalStatus();

        return in_array($explicitStatus, ['approved', 'aprobada', 'aprobado', 'active'], true);
    }

    public function hasActiveBillingSubscription(): bool
    {
        $subscriptionStatus = self::normalizeStatusValue($this->subscription_status);
        $billingStatus = self::normalizeStatusValue($this->billing_status);

        return in_array($subscriptionStatus, ['active', 'trialing'], true)
            || $billingStatus === 'active';
    }

    public function resolvedReviewStatus(): string
    {
        return $this->isAdministrativelyApproved() ? 'approved' : 'pending_review';
    }

    public function resolvedApprovalStatus(): string
    {
        $status = self::normalizeStatusValue($this->getAttribute('validation_status'));
        if ($status !== '') {
            return $status;
        }

        $status = self::normalizeStatusValue($this->getAttribute('approval_status'));
        if ($status !== '') {
            return $status;
        }

        return $this->approved_at !== null ? 'approved' : 'pending_review';
    }

    public function isOperationallyActive(): bool
    {
        if (array_key_exists('is_active', $this->getAttributes()) && $this->getAttribute('is_active') !== null) {
            return (bool) $this->getAttribute('is_active');
        }

        $operationalStatus = self::normalizeStatusValue($this->getAttribute('operational_status'));
        if ($operationalStatus !== '') {
            return in_array($operationalStatus, ['active', 'activa'], true);
        }

        return self::normalizeStatusValue($this->status) === 'active';
    }

    public function resolvedOperationalStatus(): string
    {
        $operationalStatus = self::normalizeStatusValue($this->getAttribute('operational_status'));
        if ($operationalStatus !== '') {
            return $operationalStatus;
        }

        if (array_key_exists('is_active', $this->getAttributes()) && $this->getAttribute('is_active') !== null) {
            return $this->getAttribute('is_active') ? 'active' : 'inactive';
        }

        $status = self::normalizeStatusValue($this->status);
        if (in_array($status, ['active', 'inactive', 'blocked'], true)) {
            return $status;
        }

        return 'inactive';
    }

    private static function normalizeStatusValue(mixed $value): string
    {
        return strtolower(trim((string) $value));
    }
}
