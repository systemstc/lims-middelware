<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftBeClient extends BaseSwiftClient
{
    /**
     * API 2.3: BE Reconciliation API
     * Identifies missing BE records from SWIFT based on request ID and transmission date.
     */
    public function reconcileBe(string $requestId, string $transmissionDate): array
    {
        $url = config('swift.endpoints.be_reconcile');
        $payload = [
            'requestId'        => $requestId,
            'transmissionDate' => $transmissionDate,
        ];

        Log::info("Calling SWIFT API 2.3 (BE Recon) for Request: {$requestId}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }

    /**
     * API 2.4: To push missing BE Numbers API
     * Requests SWIFT to re-push specific missing BE records.
     */
    public function pushMissingBe(string $uniqueId, string $boeNo, string $boeDate, string $siteId): array
    {
        $url = config('swift.endpoints.be_repush_missing');
        $payload = [
            'uniqueId' => $uniqueId,
            'boeNo'    => $boeNo,
            'boeDate'  => $boeDate,
            'siteId'   => $siteId,
        ];

        Log::info("Calling SWIFT API 2.4 (Repush Missing BE) for BOE: {$boeNo}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }
}
