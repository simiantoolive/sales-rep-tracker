<?php

namespace App\Http\Requests;

use App\Models\Device;
use App\Rules\WithinWorkingShift;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Throwable;

/**
 * The whole batch is validated before anything is written: one invalid or
 * out-of-shift ping rejects the batch with a 422 that names every offender.
 */
class StoreLocationPingsRequest extends FormRequest
{
    /**
     * Only an authenticated device holding the upload ability may send pings.
     */
    public function authorize(): bool
    {
        $device = $this->user();

        return $device instanceof Device
            && $device->tokenCan(Device::ABILITY_UPLOAD_LOCATIONS);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'pings' => ['required', 'list', 'min:1', 'max:'.config('tracking.ingest_max_batch')],
            'pings.*' => ['required', 'array'],
            'pings.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'pings.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'pings.*.recorded_at' => [
                'required',
                'date',
                'before_or_equal:'.now()->addMinutes(5)->toIso8601String(),
                new WithinWorkingShift,
            ],
            'pings.*.accuracy_meters' => ['nullable', 'numeric', 'min:0'],
            'pings.*.speed_mps' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * Two pings in one batch for the same second but different coordinates are
     * contradictory; reject them instead of silently keeping one.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $seen = [];

                foreach ($this->input('pings', []) as $index => $ping) {
                    try {
                        $second = CarbonImmutable::parse($ping['recorded_at'])->utc()->format(TrackingDay::STORAGE_FORMAT);
                    } catch (Throwable) {
                        continue;
                    }

                    $coordinates = [round((float) $ping['latitude'], 6), round((float) $ping['longitude'], 6)];

                    if (isset($seen[$second]) && $seen[$second]['coordinates'] !== $coordinates) {
                        $validator->errors()->add(
                            "pings.{$index}.recorded_at",
                            "The pings.{$index}.recorded_at field has the same second as pings.{$seen[$second]['index']} but different coordinates.",
                        );
                    }

                    $seen[$second] ??= ['index' => $index, 'coordinates' => $coordinates];
                }
            },
        ];
    }
}
