<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftRloClient extends BaseSwiftClient
{
    /**
     * API 2.13: To push the Release Order (NOC / Test Report)
     * Transmits lab test results, parameters, and NOC status to SWIFT for customs clearance.
     */
    public function pushReleaseOrder(string $requestId, string $transmissionDate, array $releaseOrders, string $flag = 'F'): array
    {
        $url = config('swift.endpoints.rlo_push');
        $payload = [
            'requestId'        => $requestId,
            'transmissionDate' => $transmissionDate,
            'payloadCount'     => count($releaseOrders),
            'flag'             => $flag,
            'releaseOrder'     => $releaseOrders,
        ];

        Log::info("Calling SWIFT API 2.13 (RLO Push) for Request: {$requestId}, Count: " . count($releaseOrders));
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }
}
