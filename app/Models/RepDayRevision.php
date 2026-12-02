<?php

namespace App\Models;

use Database\Factories\RepDayRevisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tracks the data version for one shift on one business date.
 *
 * `user_id` and `shift_id` are not mass assignable; they must be set
 * explicitly from trusted server-side context.
 */
#[Fillable(['tracked_on', 'revision'])]
class RepDayRevision extends Model
{
    /** @use HasFactory<RepDayRevisionFactory> */
    use HasFactory;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'revision' => 0,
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
            'revision' => 'integer',
        ];
    }

    /**
     * The rep who owns the shift for this revision counter.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The shift tracked by this revision counter.
     *
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
