<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessDocumentIngestionJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DocumentIngestionController extends Controller
{
    /**
     * API 2.5: Document Push API
     * SWIFT pushes supporting documents, invoices, and test memos as base64 byte arrays.
     */
    public function ingestDocuments(Request $request): JsonResponse
    {
        Log::info("API 2.5 - Inbound Document Push received from SWIFT");

        $requestId = $request->input('requestId');
        $allSuppDocs = $request->input('allSuppDoc', []);

        if (empty($requestId) || empty($allSuppDocs)) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition failed: Mandatory requestId or allSuppDoc missing',
            ], 412);
        }

        // Offload base64 streaming & saving to background job to prevent memory bloat
        dispatch(new ProcessDocumentIngestionJob($requestId, $allSuppDocs));

        return response()->json([
            'statusCode'    => "1",
            'statusMessage' => " Success ",
        ], 200);
    }
}
