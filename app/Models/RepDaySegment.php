<?php

namespace App\Models;

use App\Enums\SegmentType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'rep_day_summary_id',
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
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SegmentType::class,
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'duration_seconds' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'distance_meters' => 'integer',
            'point_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<RepDaySummary, $this>
     */
    public function summary(): BelongsTo
    {
        return $this->belongsTo(RepDaySummary::class, 'rep_day_summary_id');
    }
}
