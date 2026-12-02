<?php

namespace App\Models;

use Database\Factories\RepDaySummaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Processed summary for one shift on one business date.
 *
 * `user_id` and `shift_id` are not mass assignable; they must be set
 * explicitly from trusted server-side context.
 */
#[Fillable([
    'tracked_on',
    'ping_count',
    'distance_meters',
    'first_ping_at',
    'last_ping_at',
    'track_polyline',
    'is_stale',
    'source_revision',
    'processed_at',
])]
class RepDaySummary extends Model
{
    /** @use HasFactory<RepDaySummaryFactory> */
    use HasFactory;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'ping_count' => 0,
        'distance_meters' => 0,
        'is_stale' => true,
        'source_revision' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tracked_on' => 'immutable_date',
            'ping_count' => 'integer',
            'distance_meters' => 'float',
            'first_ping_at' => 'immutable_datetime',
            'last_ping_at' => 'immutable_datetime',
            'is_stale' => 'boolean',
            'source_revision' => 'integer',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /**
     * The rep who owns the shift for this summary.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The shift summarised for this business date.
     *
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * Ordered stop/movement segments within this summary.
     *
     * @return HasMany<RepDaySegment, $this>
     */
    public function repDaySegments(): HasMany
    {
        return $this->hasMany(RepDaySegment::class)->orderBy('sequence');
    }
}
