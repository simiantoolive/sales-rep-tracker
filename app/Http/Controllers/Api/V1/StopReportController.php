<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StopReportRequest;
use App\Http\Resources\StopResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Tracking\StopReportService;
use Illuminate\Http\JsonResponse;

class StopReportController extends Controller
{
    /**
     * Return qualifying stops and shift routes for a representative on a business date.
     */
    public function __invoke(
        StopReportRequest $request,
        User $user,
        StopReportService $service,
    ): JsonResponse {
        $date = $request->string('date')->toString();
        $report = $service->forRepOnDate($user, $date);

        return response()->json([
            'data' => [
                'rep' => new UserResource($report['rep']),
                'date' => $report['date'],
                'timezone' => $report['timezone'],
                'stops' => StopResource::collection($report['stops']),
                'routes' => array_map(static fn (array $route): array => [
                    'shift_id' => $route['shift_id'],
                    'started_at' => $route['started_at']->utc()->toIso8601ZuluString(),
                    'ended_at' => $route['ended_at']?->utc()->toIso8601ZuluString(),
                    'track_polyline' => $route['track_polyline'],
                    'ping_count' => $route['ping_count'],
                    'distance_meters' => $route['distance_meters'],
                    'source' => $route['source'],
                ], $report['routes']),
            ],
        ]);
    }
}
