<?php

namespace App\Models;

use App\Enums\SegmentType;
use Database\Factories\RepDaySegmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An ordered stop or movement segment belonging to a RepDaySummary.
 *
 * `rep_day_summary_id` is not mass assignable; set it through the owning
 * summary's `repDaySegments()` relationship.
 */
#[Fillable([
    'sequence',
    'type',
    'started_at',
    'ended_at',
    'duration_seconds',
    'latitude',
    'longitude',
    'distance_meters',
    'point_count',
    'path_polyline',
])]
class RepDaySegment extends Model
{
    /** @use HasFactory<RepDaySegmentFactory> */
    use HasFactory;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'distance_meters' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'type' => SegmentType::class,
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'duration_seconds' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'distance_meters' => 'float',
            'point_count' => 'integer',
        ];
    }

    /**
     * The shift-day summary this segment belongs to.
     *
     * @return BelongsTo<RepDaySummary, $this>
     */
    public function repDaySummary(): BelongsTo
    {
        return $this->belongsTo(RepDaySummary::class);
    }
}
