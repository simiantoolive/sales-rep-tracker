<?php

namespace App\Http\Controllers;

use App\Models\SalesRep;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SalesRepController extends Controller
{
    /**
     * List the signed-in manager's reps with a link to their most recent tracked day.
     */
    public function index(Request $request): View
    {
        $today = TrackingDay::today()->toDateString();

        $salesReps = SalesRep::query()
            ->managedBy($request->user())
            ->withMax('locationPings as last_ping_at', 'recorded_at')
            ->orderBy('name')
            ->get()
            ->map(fn (SalesRep $salesRep): array => [
                'model' => $salesRep,
                'last_ping' => $salesRep->last_ping_at
                    ? TrackingDay::localTime(CarbonImmutable::parse($salesRep->last_ping_at, 'UTC')->getTimestamp())
                    : null,
            ])
            ->map(fn (array $row): array => [
                ...$row,
                'last_tracked_on' => $row['last_ping']?->toDateString() ?? $today,
            ]);

        return view('sales-reps.index', ['salesReps' => $salesReps]);
    }
}
