<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StopReportRequest;
use App\Http\Resources\StopResource;
use App\Models\SalesRep;
use App\Services\Tracking\DayReportService;
use App\Services\Tracking\StopDetector;
use App\Support\TrackingDay;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StopReportController extends Controller
{
    /**
     * Places where the rep stayed put (within the stop radius) for the minimum duration or longer.
     */
    public function __invoke(
        StopReportRequest $request,
        SalesRep $salesRep,
        DayReportService $dayReports,
        StopDetector $stopDetector,
    ): AnonymousResourceCollection {
        $day = $request->day();
        $analysis = $dayReports->forDay($salesRep, $day);

        return StopResource::collection($analysis->stops())->additional([
            'meta' => [
                'sales_rep' => [
                    'id' => $salesRep->id,
                    'name' => $salesRep->name,
                    'employee_code' => $salesRep->employee_code,
                ],
                'date' => $day->toDateString(),
                'timezone' => TrackingDay::timezone(),
                'shift' => TrackingDay::shiftLabel(),
                'criteria' => [
                    'radius_meters' => $stopDetector->radiusMeters(),
                    'min_duration_minutes' => $stopDetector->minDurationMinutes(),
                ],
                'ping_count' => $analysis->pingCount,
                'source' => $analysis->source,
            ],
        ]);
    }
}
