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
     * The manager's reps who entered the zone during the shift on the given day,
     * with an estimate of the time spent inside.
     */
    public function __invoke(ZoneVisitRequest $request, ZoneVisitCalculator $calculator): AnonymousResourceCollection
    {
        $day = $request->day();
        $polygon = $request->polygon();

        return ZoneVisitResource::collection($calculator->visits($polygon, $day, $request->user()))->additional([
            'meta' => [
                'date' => $day->toDateString(),
                'timezone' => TrackingDay::timezone(),
                'shift' => TrackingDay::shiftLabel(),
                'polygon' => $polygon,
                'max_gap_minutes' => (int) config('tracking.zone_max_gap_minutes'),
                'estimation' => 'Time inside is estimated from consecutive GPS samples: intervals with both samples inside count fully, intervals crossing the boundary count half, and every interval is capped at max_gap_minutes. Visits that fall entirely between two samples cannot be observed.',
            ],
        ]);
    }
}
