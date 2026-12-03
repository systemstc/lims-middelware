<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Models\SwiftQuery;
use App\Models\SwiftQueryReply;
use App\Services\Storage\DocumentOffloadService;
use App\Services\Lims\LimsIntegrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class QueryReplyController extends Controller
{
    protected DocumentOffloadService $storageService;
    protected LimsIntegrationService $limsService;

    public function __construct(DocumentOffloadService $storageService, LimsIntegrationService $limsService)
    {
        $this->storageService = $storageService;
        $this->limsService = $limsService;
    }

    /**
     * API 2.12: Query Reply push API
     * SWIFT pushes query reply and uploaded documents from user to PGA.
     */
    public function ingestQueryReply(Request $request): JsonResponse
    {
        Log::info("API 2.12 - Inbound Query Reply received from SWIFT");

        $replies = $request->all();
        $responseArray = [];

        // Normalize if payload wrapped under an array or single object
        if (!is_array($replies) || (isset($replies['queryIdentifier']))) {
            $replies = [$replies];
        }

        foreach ($replies as $item) {
            $queryIdentifier = $item['queryIdentifier'] ?? null;
            $arn = $item['arn'] ?? null;
            $responseDesc = $item['queryResponseDescription'] ?? '';
            $docList = $item['documentDetails'] ?? [];

            if (!$queryIdentifier) {
                continue;
            }

            // Save attached documents to disk storage
            $savedDocPaths = [];
            if (is_array($docList)) {
                foreach ($docList as $doc) {
                    if (is_array($doc) && !empty($doc['documents'])) {
                        $irn = $doc['irnNum'] ?? ('QR_' . uniqid());
                        $docType = $doc['docType'] ?? 'reply_doc';
                        $stored = $this->storageService->storeBase64Document($doc['documents'], $irn, $docType);
                        $savedDocPaths[] = $stored['file_path'];
                    }
                }
            }

            // Record the reply in database
            $queryReply = SwiftQueryReply::create([
                'query_identifier'           => $queryIdentifier,
                'arn'                        => $arn,
                'query_response_description' => $responseDesc,
                'attached_document_paths'    => $savedDocPaths,
                'received_at'                => now(),
            ]);

            // Mark query record as REPLIED
            SwiftQuery::where('query_identifier', $queryIdentifier)->update(['status' => 'REPLIED']);

            // Notify LIMS
            $this->limsService->syncQueryReplyToLims($queryReply);

            $responseArray[] = [
                'queryId' => $queryIdentifier,
            ];
        }

        return response()->json($responseArray, 200);
    }
}
