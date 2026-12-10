<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessBeIngestionJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BeIngestionController extends Controller
{
    /**
     * API 2.2: To push License BE details - API
     * Invoked by SWIFT to push BE details flagged for NOC to PGA (LIMS).
     */
    public function ingestBe(Request $request): JsonResponse
    {
        Log::info("API 2.2 - Inbound BE Push received from SWIFT");

        $requestId = $request->input('requestId') ?? $request->input('Request Id');
        $beCount = (int) ($request->input('payloadCount') ?? $request->input('beCount') ?? $request->input('Number of BE count') ?? 1);
        $beDetails = $request->input('allBeData') ?? $request->input('beDetails') ?? $request->input('Array of BE details') ?? $request->all();

        if (empty($requestId)) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition failed: Mandatory requestId is missing',
            ], 412);
        }

        // Asynchronously process the BE details in queue worker to keep response sub-second
        dispatch(new ProcessBeIngestionJob($requestId, $beCount, (array) $beDetails));

        return response()->json([
            'statusCode'     => 1,
            'statusMessage'  => 'Success',
            'beRecordsCount' => $beCount,
        ], 200);
    }
}
