<?php

namespace App\Http\Controllers\Reports;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Tracking\StopReportService;
use App\Support\Geo\Polyline;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class StopReportPageController extends Controller
{
    /**
     * Display the Stop Report page using the shared StopReportService.
     */
    public function __invoke(Request $request, StopReportService $service): View
    {
        $timezone = TrackingDay::businessTimezone();
        $reps = User::query()
            ->where('role', UserRole::Rep)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $defaultDate = CarbonImmutable::now($timezone)->subDay()->toDateString();
        $selectedDate = (string) $request->query('date', $defaultDate);
        $selectedRepId = $request->query('rep', $reps->first()?->id);

        $validationError = null;
        $report = null;
        $mapRoutes = [];
        $mapStops = [];
        $selectedRep = null;

        if ($reps->isNotEmpty()) {
            $validator = Validator::make(
                ['rep' => $selectedRepId, 'date' => $selectedDate],
                [
                    'rep' => ['required', 'integer'],
                    'date' => ['required', 'date_format:Y-m-d'],
                ],
            );

            if ($validator->fails()) {
                $validationError = $validator->errors()->first();
            } else {
                $selectedRep = $reps->firstWhere('id', (int) $selectedRepId);

                if ($selectedRep === null) {
                    $validationError = 'The selected user is not a valid sales representative.';
                } else {
                    $report = $service->forRepOnDate($selectedRep, $selectedDate);

                    foreach ($report['routes'] as $route) {
                        $coords = $route['track_polyline'] !== null
                            ? Polyline::decode($route['track_polyline'])
                            : [];

                        $mapRoutes[] = [
                            'shift_id' => $route['shift_id'],
                            'coordinates' => $coords,
                            'distance_meters' => $route['distance_meters'],
                            'ping_count' => $route['ping_count'],
                            'source' => $route['source'],
                        ];
                    }

                    foreach ($report['stops'] as $index => $stop) {
                        $mapStops[] = [
                            'number' => $index + 1,
                            'shift_id' => $stop['shift_id'],
                            'latitude' => $stop['latitude'],
                            'longitude' => $stop['longitude'],
                            'arrived_local' => $stop['arrived_at']->setTimezone($timezone)->format('H:i:s'),
                            'departed_local' => $stop['departed_at']->setTimezone($timezone)->format('H:i:s'),
                            'duration_seconds' => $stop['duration_seconds'],
                            'point_count' => $stop['point_count'],
                        ];
                    }
                }
            }
        }

        return view('reports.stops', [
            'reps' => $reps,
            'selectedRep' => $selectedRep,
            'selectedRepId' => $selectedRepId,
            'selectedDate' => $selectedDate,
            'timezone' => $timezone,
            'validationError' => $validationError,
            'report' => $report,
            'mapRoutes' => $mapRoutes,
            'mapStops' => $mapStops,
            'isDemoData' => $selectedRep !== null && str_ends_with($selectedRep->email, '@example.test'),
        ]);
    }
}
