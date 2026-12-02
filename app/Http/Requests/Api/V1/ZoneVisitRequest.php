<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Geo\GeoMath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;

/**
 * Validates Zone Report requests.
 *
 * Documented polygon input format:
 *   `polygon` query parameter is a JSON-encoded array of `[lat, lng]` numeric pairs,
 *   e.g. `[[12.973,77.593],[12.973,77.598],[12.978,77.598],[12.978,77.593]]`.
 *   Closing vertex (repeating the first vertex at the end) is accepted and stripped
 *   into an open ring for geometry calculations.
 */
class ZoneVisitRequest extends FormRequest
{
    /**
     * Parsed open polygon ring populated during validation.
     *
     * @var list<array{0: float, 1: float}>
     */
    private array $parsedRing = [];

    /**
     * Only administrators may view Zone Reports.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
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
        ];
    }

    /**
     * Parse and validate the polygon geometry.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('polygon')) {
                    return;
                }

                $raw = $this->string('polygon')->toString();

                try {
                    $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $validator->errors()->add('polygon', 'The polygon must be valid JSON array of [lat, lng] coordinate pairs.');

                    return;
                }

                if (! is_array($decoded) || ! array_is_list($decoded)) {
                    $validator->errors()->add('polygon', 'The polygon must be a JSON array of [lat, lng] coordinate pairs.');

                    return;
                }

                $maxVertices = (int) config('tracking.zones.max_vertices', 50);
                $ring = [];

                foreach ($decoded as $index => $pair) {
                    if (
                        ! is_array($pair)
                        || ! array_is_list($pair)
                        || count($pair) !== 2
                        || ! is_numeric($pair[0])
                        || ! is_numeric($pair[1])
                    ) {
                        $validator->errors()->add('polygon', "Vertex {$index} must be a [lat, lng] pair of numbers.");

                        return;
                    }

                    $lat = (float) $pair[0];
                    $lng = (float) $pair[1];

                    if (! is_finite($lat) || $lat < -90.0 || $lat > 90.0) {
                        $validator->errors()->add('polygon', "Vertex {$index} latitude must be between -90 and 90.");

                        return;
                    }

                    if (! is_finite($lng) || $lng < -180.0 || $lng > 180.0) {
                        $validator->errors()->add('polygon', "Vertex {$index} longitude must be between -180 and 180.");

                        return;
                    }

                    $ring[] = [$lat, $lng];
                }

                // Strip optional closing vertex if it repeats the first vertex.
                if (count($ring) >= 2) {
                    $first = $ring[0];
                    $last = $ring[count($ring) - 1];
                    if (abs($first[0] - $last[0]) < 1e-10 && abs($first[1] - $last[1]) < 1e-10) {
                        array_pop($ring);
                    }
                }

                if (count($ring) < 3) {
                    $validator->errors()->add('polygon', 'The polygon must have at least 3 distinct vertices.');

                    return;
                }

                if (count($ring) > $maxVertices) {
                    $validator->errors()->add('polygon', "The polygon may not have more than {$maxVertices} vertices.");

                    return;
                }

                if (! GeoMath::isSimplePolygon($ring)) {
                    $validator->errors()->add('polygon', 'The polygon must be a non-degenerate, non-self-intersecting shape.');

                    return;
                }

                $this->parsedRing = $ring;
            },
        ];
    }

    /**
     * Return the validated open polygon ring of [lat, lng] vertices.
     *
     * @return list<array{0: float, 1: float}>
     */
    public function parsedPolygon(): array
    {
        return $this->parsedRing;
    }
}
