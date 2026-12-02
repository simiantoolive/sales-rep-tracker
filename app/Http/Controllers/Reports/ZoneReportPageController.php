<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ZoneReportPageController extends Controller
{
    /**
     * Display the interactive Zone Report page backed by the Zone Report API.
     */
    public function __invoke(Request $request): View
    {
        $timezone = TrackingDay::businessTimezone();
        $defaultDate = CarbonImmutable::now($timezone)->subDay()->toDateString();

        return view('reports.zones', [
            'selectedDate' => (string) $request->query('date', $defaultDate),
            'timezone' => $timezone,
            'apiUrl' => route('api.v1.zones.visits'),
            'maxVertices' => (int) config('tracking.zones.max_vertices', 50),
            'demoZone' => [
                [12.973000, 77.593000],
                [12.973000, 77.598000],
                [12.978000, 77.598000],
                [12.978000, 77.593000],
            ],
        ]);
    }
}
