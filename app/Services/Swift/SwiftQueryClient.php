<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftQueryClient extends BaseSwiftClient
{
    /**
     * API 2.11: Query Push API
     * Posts clarification queries raised by lab officers in LIMS against an ARN to SWIFT.
     */
    public function pushQueries(string $requestId, string $transmissionDate, array $queries): array
    {
        $url = config('swift.endpoints.query_push');

        $normalizedQueries = array_map(function (array $q): array {
            if (!isset($q['pgaQueryIdentifier']) && isset($q['queryIdentifier'])) {
                $q['pgaQueryIdentifier'] = $q['queryIdentifier'];
            }
            if (!empty($q['boeDate'])) {
                $q['boeDate'] = date('Y-m-d', strtotime((string) $q['boeDate']));
            }
            return $q;
        }, $queries);

        $payload = [
            'requestId'        => $requestId,
            'transmissionDate' => $transmissionDate,
            'payloadCount'     => count($normalizedQueries),
            'queries'          => $normalizedQueries,
        ];

        Log::info("Calling SWIFT API 2.11 (Query Push) for Request: {$requestId}, Count: " . count($queries));
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }
}
