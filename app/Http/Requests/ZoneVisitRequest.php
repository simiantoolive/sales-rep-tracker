<?php

namespace App\Http\Requests;

use App\Support\Geo\GeoMath;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Accepts a zone as "lat,lng;lat,lng;lat,lng" (at least three distinct vertices,
 * non-zero area, no self-intersections, not crossing the antimeridian).
 */
class ZoneVisitRequest extends FormRequest
{
    private const MAX_VERTICES = 200;

    private const MAX_POLYGON_LENGTH = 10000;

    /**
     * Authorization is enforced by route middleware (manager ability + policy).
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $polygon = $this->query('polygon');

        if (! is_string($polygon) || trim($polygon) === '' || strlen($polygon) > self::MAX_POLYGON_LENGTH) {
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
            'polygon' => ['required', 'string', 'max:'.self::MAX_POLYGON_LENGTH],
            'vertices' => ['required_with:polygon', 'array', 'min:3', 'max:'.(self::MAX_VERTICES + 1)],
            'vertices.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'vertices.*.lng' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * Geometry checks that only make sense once every vertex is valid.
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

                $polygon = $this->polygon();
                $box = GeoMath::boundingBox($polygon);

                if (count($polygon) < 3) {
                    $validator->errors()->add('polygon', 'The polygon must have at least 3 distinct vertices.');
                } elseif (count($polygon) > self::MAX_VERTICES) {
                    $validator->errors()->add('polygon', 'The polygon may not have more than '.self::MAX_VERTICES.' vertices.');
                } elseif ($box['max_lng'] - $box['min_lng'] >= 180) {
                    $validator->errors()->add('polygon', 'The polygon may not span 180° of longitude or more (antimeridian zones are not supported).');
                } elseif (GeoMath::isSelfIntersecting($polygon)) {
                    $validator->errors()->add('polygon', 'The polygon edges may not cross or touch each other.');
                } elseif (GeoMath::planarArea($polygon) < 1e-12) {
                    $validator->errors()->add('polygon', 'The polygon must enclose an area; its vertices are collinear.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'vertices.required_with' => 'The polygon must be written as "lat,lng;lat,lng;lat,lng".',
            'vertices.min' => 'The polygon must have at least :min vertices.',
            'vertices.max' => 'The polygon may not have more than '.self::MAX_VERTICES.' vertices.',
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
     * Normalized vertices (no consecutive duplicates, no explicit closing vertex).
     *
     * @return list<array{lat: float, lng: float}>
     */
    public function polygon(): array
    {
        return GeoMath::normalizePolygon(array_map(
            fn (array $vertex): array => ['lat' => (float) $vertex['lat'], 'lng' => (float) $vertex['lng']],
            $this->input('vertices', []),
        ));
    }
}
