<?php

namespace App\Services\Swift;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

abstract class BaseSwiftClient
{
    protected SwiftTokenService $tokenService;

    public function __construct(SwiftTokenService $tokenService)
    {
        $this->tokenService = $tokenService;
    }

    /**
     * Send an authenticated POST request to SWIFT
     * with Bearer token and Client ID.
     */
    protected function postJson(string $url, array $payload): Response
    {
        $scope = str_contains($url, '/filing/') ? 'filing' : 'swift';
        $token = $this->tokenService->getValidBearerToken($scope);
        if (str_contains($url, 'suppdocs-')) {
            $clientId = config('swift.outbound.doc_client_id') ?: config('swift.outbound.client_id');
        } else {
            $clientId = $scope === 'filing'
                ? config('swift.outbound.filing_client_id', 'TXCOM')
                : config('swift.outbound.client_id');
        }
        $timeout = config('swift.outbound.timeout', 30);
        $retryTimes = config('swift.outbound.retry.times', 3);
        $retrySleep = config('swift.outbound.retry.sleep', 1000);

        $response = Http::withoutVerifying()
            ->acceptJson()
            ->asJson()
            ->timeout($timeout)
            ->retry($retryTimes, $retrySleep, function ($exception, $request) {
                return $exception instanceof \Illuminate\Http\Client\ConnectionException;
            }, false)
            ->withHeaders([
                'Authorization' => "Bearer {$token}",
                'client_id'     => $clientId,
                'clientId'      => $clientId,
            ])
            ->post($url, $payload);

        // If token expired on SWIFT side (401), refresh and retry once.
        if ($response->status() === 401) {
            Log::warning(
                "Received 401 Unauthorized from SWIFT ({$scope}). Invalidating cached token and retrying once."
            );

            $this->tokenService->invalidateToken($scope);
            sleep(1);
            $newToken = $this->tokenService->getValidBearerToken($scope);

            $response = Http::withoutVerifying()
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->withHeaders([
                    'Authorization' => "Bearer {$newToken}",
                    'client_id'     => $clientId,
                    'clientId'      => $clientId,
                ])
                ->post($url, $payload);
        }

        $response->throw();

        return $response;
    }
}
