<?php

namespace App\Http\Controllers;

use App\Enums\SegmentType;
use App\Models\SalesRep;
use App\Services\Tracking\DayReportService;
use App\Support\TrackingDay;
use Carbon\CarbonInterval;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SalesRepDayController extends Controller
{
    /**
     * Timeline and map of a rep's day.
     */
    public function __invoke(Request $request, SalesRep $salesRep, DayReportService $dayReports): View
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $day = isset($validated['date']) ? TrackingDay::parse($validated['date']) : TrackingDay::today();
        $analysis = $dayReports->forDay($salesRep, $day);

        $timeline = array_map(fn (array $segment): array => [
            'type' => $segment['type']->value,
            'from' => TrackingDay::localTime($segment['started_at'])->format('H:i'),
            'to' => TrackingDay::localTime($segment['ended_at'])->format('H:i'),
            'duration' => CarbonInterval::seconds($segment['duration_seconds'])->cascade()->forHumans(['short' => true]),
            'distance_meters' => $segment['distance_meters'],
            'lat' => $segment['lat'],
            'lng' => $segment['lng'],
            'path' => $segment['path'],
        ], $analysis->segments);

        return view('sales-reps.day', [
            'salesRep' => $salesRep,
            'day' => $day,
            'previousDate' => $day->subDay()->toDateString(),
            'nextDate' => $day->addDay()->toDateString(),
            'analysis' => $analysis,
            'stopCount' => count($analysis->stops()),
            'timeline' => $timeline,
            'firstPing' => $analysis->firstPingAt ? TrackingDay::localTime($analysis->firstPingAt)->format('H:i') : null,
            'lastPing' => $analysis->lastPingAt ? TrackingDay::localTime($analysis->lastPingAt)->format('H:i') : null,
            'stopType' => SegmentType::Stop->value,
        ]);
    }
}
