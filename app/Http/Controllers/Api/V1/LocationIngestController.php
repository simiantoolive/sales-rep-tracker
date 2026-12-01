<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLocationPingsRequest;
use App\Models\SalesRep;
use App\Services\Tracking\LocationIngestor;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class LocationIngestController extends Controller
{
    /**
     * Store a batch of pings from a rep's device. Re-sending a batch is safe.
     */
    public function __invoke(StoreLocationPingsRequest $request, SalesRep $salesRep, LocationIngestor $ingestor): JsonResponse
    {
        $result = $ingestor->ingest($salesRep, $request->validated('pings'));

        return response()->json(['data' => $result], Response::HTTP_CREATED);
    }
}
