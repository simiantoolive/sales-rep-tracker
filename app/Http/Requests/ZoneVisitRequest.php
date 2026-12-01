<?php

namespace App\Http\Requests;

use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Accepts a zone as "lat,lng;lat,lng;lat,lng" (at least three vertices).
 */
class ZoneVisitRequest extends FormRequest
{
    private const MAX_VERTICES = 200;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $polygon = $this->query('polygon');

        if (! is_string($polygon) || trim($polygon) === '') {
            return;
        }

        $vertices = array_map(function (string $pair): array {
            $parts = array_map('trim', explode(',', $pair));

            return [
                'lat' => count($parts) === 2 ? $parts[0] : null,
                'lng' => count($parts) === 2 ? $parts[1] : null,
            ];
        }, array_values(array_filter(array_map('trim', explode(';', $polygon)), fn (string $pair): bool => $pair !== '')));

        $this->merge(['vertices' => $vertices]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'polygon' => ['required', 'string'],
            'vertices' => ['required', 'array', 'min:3', 'max:'.self::MAX_VERTICES],
            'vertices.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'vertices.*.lng' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'vertices.min' => 'The polygon must have at least :min vertices.',
            'vertices.max' => 'The polygon may not have more than :max vertices.',
            'vertices.*.lat.required' => 'Each polygon vertex must be written as "lat,lng".',
            'vertices.*.lng.required' => 'Each polygon vertex must be written as "lat,lng".',
            'vertices.*.lat.between' => 'Polygon latitudes must be between -90 and 90.',
            'vertices.*.lng.between' => 'Polygon longitudes must be between -180 and 180.',
        ];
    }

    public function day(): CarbonImmutable
    {
        return TrackingDay::parse($this->validated('date'));
    }

    /**
     * @return list<array{lat: float, lng: float}>
     */
    public function polygon(): array
    {
        return array_map(
            fn (array $vertex): array => ['lat' => (float) $vertex['lat'], 'lng' => (float) $vertex['lng']],
            $this->validated('vertices'),
        );
    }
}
