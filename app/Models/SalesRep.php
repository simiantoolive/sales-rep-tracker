<?php

namespace App\Models;

use Database\Factories\SalesRepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'employee_code', 'device_id'])]
class SalesRep extends Model
{
    /** @use HasFactory<SalesRepFactory> */
    use HasFactory;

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
}
