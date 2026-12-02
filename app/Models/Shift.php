<?php

namespace App\Models;

use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rep's working shift. `user_id` is never mass assignable; it is set
 * through the owning user's `shifts()` relationship.
 */
#[Fillable(['started_at', 'ended_at'])]
class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    /**
     * The rep who worked this shift.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * GPS readings recorded during this shift.
     *
     * @return HasMany<LocationPing, $this>
     */
    public function locationPings(): HasMany
    {
        return $this->hasMany(LocationPing::class);
    }

    /**
     * Processed daily summaries for this shift (one per business date).
     *
     * @return HasMany<RepDaySummary, $this>
     */
    public function repDaySummaries(): HasMany
    {
        return $this->hasMany(RepDaySummary::class);
    }

    /**
     * Daily data revision counters for this shift (one per business date).
     *
     * @return HasMany<RepDayRevision, $this>
     */
    public function repDayRevisions(): HasMany
    {
        return $this->hasMany(RepDayRevision::class);
    }

    /**
     * Limit the query to shifts that have not ended.
     *
     * @param  Builder<Shift>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /**
     * Determine whether the shift is still running.
     */
    public function isActive(): bool
    {
        return $this->ended_at === null;
    }
}
