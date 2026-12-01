<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'sales_rep_id',
    'tracked_on',
    'ping_count',
    'distance_meters',
    'first_ping_at',
    'last_ping_at',
    'track_polyline',
    'source_revision',
    'processed_at',
])]
class RepDaySummary extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ping_count' => 'integer',
            'distance_meters' => 'integer',
            'first_ping_at' => 'immutable_datetime',
            'last_ping_at' => 'immutable_datetime',
            'source_revision' => 'integer',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<SalesRep, $this>
     */
    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(SalesRep::class);
    }

    /**
     * @return HasMany<RepDaySegment, $this>
     */
    public function segments(): HasMany
    {
        return $this->hasMany(RepDaySegment::class)->orderBy('started_at');
    }
}
