<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * `role` is intentionally not fillable: it can only be set explicitly by
 * trusted server-side code (seeders, future admin tooling), never from
 * request data.
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'rep',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }

    /**
     * Determine whether the user is an administrator.
     */
    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /**
     * Determine whether the user is a sales representative.
     */
    public function isRep(): bool
    {
        return $this->role === UserRole::Rep;
    }

    /**
     * All shifts worked by this user.
     *
     * @return HasMany<Shift, $this>
     */
    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    /**
     * The shift this user is currently working, if any.
     *
     * @return HasOne<Shift, $this>
     */
    public function activeShift(): HasOne
    {
        return $this->hasOne(Shift::class)->whereNull('ended_at');
    }

    /**
     * All GPS readings recorded by this user.
     *
     * @return HasMany<LocationPing, $this>
     */
    public function locationPings(): HasMany
    {
        return $this->hasMany(LocationPing::class);
    }

    /**
     * Processed shift-day summaries for this user.
     *
     * @return HasMany<RepDaySummary, $this>
     */
    public function repDaySummaries(): HasMany
    {
        return $this->hasMany(RepDaySummary::class);
    }

    /**
     * Shift-day data revision counters for this user.
     *
     * @return HasMany<RepDayRevision, $this>
     */
    public function repDayRevisions(): HasMany
    {
        return $this->hasMany(RepDayRevision::class);
    }
}
