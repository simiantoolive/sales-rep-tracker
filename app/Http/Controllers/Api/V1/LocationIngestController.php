<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLocationPingsRequest;
use App\Models\Device;
use App\Services\Tracking\LocationIngestor;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class LocationIngestController extends Controller
{
    /**
     * Store a batch of pings from the authenticated device. The rep is derived
     * from the device's assignment, never from the request. Re-sending a batch is safe.
     */
    public function __invoke(StoreLocationPingsRequest $request, LocationIngestor $ingestor): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();

        $result = $ingestor->ingest($device->salesRep, $request->validated('pings'));

        return response()->json(['data' => $result], Response::HTTP_CREATED);
    }
}
