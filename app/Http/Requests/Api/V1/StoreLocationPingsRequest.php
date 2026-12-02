<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreLocationPingsRequest extends FormRequest
{
    /**
     * Only the rep who owns the route's shift may upload locations to it.
     */
    public function authorize(): bool
    {
        $shift = $this->route('shift');

        return $shift instanceof Shift
            && ($this->user()?->can('uploadLocations', $shift) ?? false);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $maxBatch = (int) config('tracking.ingest.max_batch_size', 500);

        return [
            'readings' => ['required', 'array', 'min:1', "max:{$maxBatch}"],
            'readings.*.reading_id' => ['required', 'uuid'],
            'readings.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'readings.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'readings.*.recorded_at' => ['required', 'date'],
            'readings.*.accuracy_meters' => ['nullable', 'numeric', 'min:0'],
            'readings.*.speed_mps' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * Validate that every reading's `recorded_at` falls within the shift window.
     *
     * Delayed uploads for completed shifts are accepted as long as each reading's
     * `recorded_at` lies within `[shift.started_at, shift.ended_at]`.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $shift = $this->route('shift');
                if (! $shift instanceof Shift) {
                    return;
                }

                $shiftStart = $shift->started_at->utc();
                $maxFutureSkew = (int) config('tracking.ingest.max_future_skew_seconds', 300);
                $upperBound = $shift->ended_at !== null
                    ? $shift->ended_at->utc()
                    : CarbonImmutable::now('UTC')->addSeconds($maxFutureSkew);

                /** @var list<array<string, mixed>> $readings */
                $readings = $this->input('readings', []);

                foreach ($readings as $index => $reading) {
                    $recordedAt = CarbonImmutable::parse((string) $reading['recorded_at'])->utc();

                    if ($recordedAt->lt($shiftStart)) {
                        $validator->errors()->add(
                            "readings.{$index}.recorded_at",
                            'The recorded_at timestamp must not precede the shift start time.',
                        );

                        continue;
                    }

                    if ($recordedAt->gt($upperBound)) {
                        $message = $shift->ended_at !== null
                            ? 'The recorded_at timestamp must not be after the shift end time.'
                            : 'The recorded_at timestamp must not be in the future.';

                        $validator->errors()->add("readings.{$index}.recorded_at", $message);
                    }
                }
            },
        ];
    }
}
