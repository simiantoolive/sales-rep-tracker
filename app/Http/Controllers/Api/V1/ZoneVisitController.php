<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ZoneVisitRequest;
use App\Http\Resources\ZoneVisitResource;
use App\Services\Tracking\ZoneVisitCalculator;
use App\Support\TrackingDay;
use Illuminate\Http\JsonResponse;

class ZoneVisitController extends Controller
{
    /**
     * Return representatives who entered the requested polygon on a business date
     * along with their total estimated time inside it.
     */
    public function __invoke(
        ZoneVisitRequest $request,
        ZoneVisitCalculator $calculator,
    ): JsonResponse {
        $date = $request->string('date')->toString();
        $polygon = $request->parsedPolygon();
        $visits = $calculator->calculate($date, $polygon);

        return response()->json([
            'data' => [
                'date' => $date,
                'timezone' => TrackingDay::businessTimezone(),
                'polygon' => $polygon,
                'visitors' => ZoneVisitResource::collection($visits),
            ],
        ]);
    }
}
