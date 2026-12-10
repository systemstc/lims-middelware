<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessBeIngestionJob;
use App\Services\Lims\LimsIntegrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BeIngestionController extends Controller
{
    /**
     * API 2.2: To push License BE details - API
     * Invoked by SWIFT to push BE details flagged for NOC to PGA (LIMS).
     */
    public function ingestBe(Request $request, LimsIntegrationService $limsService): JsonResponse
    {
        Log::info("API 2.2 - Inbound BE Push received from SWIFT");

        $requestId = $request->input('requestId') ?? $request->input('Request Id');
        $beCount = (int) ($request->input('payloadCount') ?? $request->input('beCount') ?? $request->input('Number of BE count') ?? 0);
        $beDetails = $request->input('allBeData') ?? $request->input('beDetails') ?? $request->input('Array of BE details');

        if (empty($requestId)) {
            return response()->json([
                'statusCode'    => '412',
                'statusMessage' => 'Precondition failed: Mandatory requestId is missing',
            ], 412);
        }

        if (empty($beDetails) || !is_array($beDetails)) {
            return response()->json([
                'statusCode'        => '422',
                'message'           => 'Validation failed: Mandatory BE details missing or invalid.',
                'requestId'         => (string) $requestId,
                'numberOfBeRecords' => 0,
                'successBOE'        => '',
                'failureBOE'        => '',
            ], 422);
        }

        $result = ProcessBeIngestionJob::processRecords(
            (string) $requestId,
            $beCount > 0 ? $beCount : 1,
            $beDetails,
            $limsService
        );

        $actualCount = $beCount > 0 ? $beCount : $result['numberOfBeRecords'];

        return response()->json([
            'statusCode'        => '200',
            'message'           => 'Data updated successfully.',
            'requestId'         => (string) $requestId,
            'numberOfBeRecords' => (int) $actualCount,
            'successBOE'        => implode(',', $result['successBoes']),
            'failureBOE'        => implode(',', $result['failureBoes']),
        ], 200);
    }
}
