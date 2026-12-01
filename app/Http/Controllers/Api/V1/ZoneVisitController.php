<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ZoneVisitRequest;
use App\Http\Resources\ZoneVisitResource;
use App\Services\Tracking\ZoneVisitCalculator;
use App\Support\TrackingDay;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ZoneVisitController extends Controller
{
    /**
     * Reps who entered the zone on the given day, with the total time spent inside.
     */
    public function __invoke(ZoneVisitRequest $request, ZoneVisitCalculator $calculator): AnonymousResourceCollection
    {
        $day = $request->day();
        $polygon = $request->polygon();

        return ZoneVisitResource::collection($calculator->visits($polygon, $day))->additional([
            'meta' => [
                'date' => $day->toDateString(),
                'timezone' => TrackingDay::timezone(),
                'polygon' => $polygon,
            ],
        ]);
    }
}
