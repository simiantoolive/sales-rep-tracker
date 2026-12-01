<?php

namespace App\Http\Controllers;

use App\Models\SalesRep;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\View\View;

class SalesRepController extends Controller
{
    /**
     * List reps with a link to their most recent tracked day.
     */
    public function index(): View
    {
        $today = TrackingDay::today()->toDateString();

        $salesReps = SalesRep::query()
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
