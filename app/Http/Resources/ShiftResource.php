<?php

namespace App\Http\Resources;

use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Shift
 */
class ShiftResource extends JsonResource
{
    /**
     * Transform the resource into an array. Timestamps are ISO 8601 in UTC.
     *
     * @return array{id: int, user_id: int, started_at: string, ended_at: string|null, is_active: bool}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'started_at' => $this->started_at->utc()->toIso8601ZuluString(),
            'ended_at' => $this->ended_at?->utc()->toIso8601ZuluString(),
            'is_active' => $this->isActive(),
        ];
    }
}
