<?php

namespace App\Models;

use App\Enums\ResourceStatus;
use App\Enums\Sport;
use Database\Factories\ResourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Sport $sport
 * @property string $name
 * @property string $resource_number
 * @property string $surface_type
 * @property string $location_type
 * @property bool $has_lighting
 * @property string $hourly_rate
 * @property string|null $evening_rate Charged from BookingPricer::EVENING_STARTS; null means hourly_rate all day.
 * @property string|null $weekend_hourly_rate Charged on Saturday and Sunday; null means the weekday rates all week.
 * @property string|null $weekend_evening_rate Weekend evenings; null means weekend_hourly_rate all day.
 * @property ResourceStatus $status
 * @property array|null $photos
 * @property string|null $description
 * @property array|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable([
    'sport',
    'name',
    'resource_number',
    'surface_type',
    'location_type',
    'has_lighting',
    'hourly_rate',
    'evening_rate',
    'weekend_hourly_rate',
    'weekend_evening_rate',
    'status',
    'photos',
    'description',
    'metadata',
])]
class Resource extends Model
{
    /** @use HasFactory<ResourceFactory> */
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'sport' => Sport::class,
            'has_lighting' => 'boolean',
            'hourly_rate' => 'decimal:2',
            'evening_rate' => 'decimal:2',
            'weekend_hourly_rate' => 'decimal:2',
            'weekend_evening_rate' => 'decimal:2',
            'status' => ResourceStatus::class,
            'photos' => 'array',
            'metadata' => 'array',
        ];
    }

    /** Hourly rate before BookingPricer::EVENING_STARTS. */
    public function dayRate(bool $weekend = false): float
    {
        return $weekend && $this->weekend_hourly_rate !== null
            ? (float) $this->weekend_hourly_rate
            : (float) $this->hourly_rate;
    }

    /** Hourly rate from BookingPricer::EVENING_STARTS: the day rate unless an evening rate is set. */
    public function eveningRate(bool $weekend = false): float
    {
        return $weekend && $this->weekend_hourly_rate !== null
            ? (float) ($this->weekend_evening_rate ?? $this->weekend_hourly_rate)
            : (float) ($this->evening_rate ?? $this->hourly_rate);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(ResourceBooking::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(GameMatch::class, 'court_id');
    }

    public function trainingSessions(): HasMany
    {
        return $this->hasMany(TrainingSession::class, 'court_id');
    }

    public function openPlaySessions(): BelongsToMany
    {
        return $this->belongsToMany(OpenPlaySession::class, 'open_play_session_resource');
    }
}
