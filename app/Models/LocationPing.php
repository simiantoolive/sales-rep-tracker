<?php

namespace App\Models;

use Database\Factories\LocationPingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single GPS reading captured by a rep's phone during a shift.
 *
 * `user_id` and `shift_id` are not mass assignable; they must be set
 * explicitly from trusted server-side context. Duplicate retries are
 * identified by (user_id, reading_id), never by timestamps.
 */
#[Fillable(['reading_id', 'latitude', 'longitude', 'recorded_at', 'received_at', 'accuracy_meters', 'speed_mps'])]
class LocationPing extends Model
{
    /** @use HasFactory<LocationPingFactory> */
    use HasFactory;

    /**
     * `received_at` is the server receipt time; there are no created/updated columns.
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_meters' => 'float',
            'speed_mps' => 'float',
            'recorded_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
        ];
    }

    /**
     * The rep who recorded this reading.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The shift during which this reading was recorded.
     *
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
