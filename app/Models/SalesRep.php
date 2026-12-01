<?php

namespace App\Models;

use Database\Factories\SalesRepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'employee_code', 'manager_id'])]
class SalesRep extends Model
{
    /** @use HasFactory<SalesRepFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'manager_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * @return HasMany<LocationPing, $this>
     */
    public function locationPings(): HasMany
    {
        return $this->hasMany(LocationPing::class);
    }

    /**
     * @return HasMany<RepDaySummary, $this>
     */
    public function daySummaries(): HasMany
    {
        return $this->hasMany(RepDaySummary::class);
    }

    /**
     * Reps the given manager is allowed to see.
     *
     * @param  Builder<SalesRep>  $query
     */
    public function scopeManagedBy(Builder $query, User $manager): void
    {
        $query->where('manager_id', $manager->id);
    }
}
