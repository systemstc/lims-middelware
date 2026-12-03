<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftDocClient extends BaseSwiftClient
{
    /**
     * API 2.6: Document Reconciliation API
     * Fetches list of IRNs sent by SWIFT for a given BE to identify missing documents.
     */
    public function reconcileDocuments(string $requestId, string $boeNo, string $boeDate, string $siteId): array
    {
        $url = config('swift.endpoints.doc_reconcile');
        $payload = [
            'requestId' => $requestId,
            'boeNo'     => $boeNo,
            'boeDate'   => $boeDate,
            'siteId'    => $siteId,
        ];

        Log::info("Calling SWIFT API 2.6 (Doc Recon) for BOE: {$boeNo}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }

    /**
     * API 2.7: To push missing Documents API
     * Requests SWIFT to re-push specific missing documents by IRN.
     */
    public function pushMissingDocuments(string $boeNo, string $boeDate, string $siteId, array $irnList): array
    {
        $url = config('swift.endpoints.doc_repush_missing');
        $payload = [
            'boeNo'   => $boeNo,
            'boeDate' => $boeDate,
            'siteId'  => $siteId,
            'irn'     => $irnList,
        ];

        Log::info("Calling SWIFT API 2.7 (Repush Missing Docs) for BOE: {$boeNo}, IRNs: " . implode(',', $irnList));
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }
}
