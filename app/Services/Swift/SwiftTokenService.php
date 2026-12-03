<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Exception;

class SwiftTokenService
{
    /**
     * API 2.1: Token Generation API
     * Obtains or retrieves cached OAuth2 Bearer token for authenticating calls to SWIFT.
     */
    public function getValidBearerToken(): string
    {
        $cacheKey = 'swift_bearer_token_' . config('swift.outbound.username');

        return Cache::remember($cacheKey, 3300, function () {
            $tokenUrl  = config('swift.endpoints.token');
            $username  = config('swift.outbound.username');
            $password  = config('swift.outbound.password');
            $basicAuth = config('swift.outbound.basic_auth');

            Log::info("Requesting new Bearer Token from SWIFT WSO2 Token API for user: {$username}");

            $request = Http::withoutVerifying()
                ->asForm()
                ->timeout(config('swift.outbound.timeout', 30));

            if (!empty($basicAuth)) {
                $request = $request->withHeaders([
                    'Authorization' => $basicAuth,
                ]);
            }

            $response = $request->post($tokenUrl, [
                'grant_type' => 'password',
                'username'   => $username,
                'password'   => $password,
            ]);

            if ($response->failed()) {
                Log::error("SWIFT Token Generation Failed. Status: {$response->status()}, Body: {$response->body()}");
                throw new Exception("SWIFT Authentication failed: {$response->body()}", $response->status());
            }

            $tokenData = $response->json();
            $accessToken = $tokenData['access_token'] ?? null;

            if (!$accessToken) {
                throw new Exception("Invalid response from SWIFT Token API: access_token not found in " . $response->body());
            }

            return $accessToken;
        });
    }

    /**
     * Clear cached token in case of 401 Unauthorized response from SWIFT.
     */
    public function invalidateToken(): void
    {
        $cacheKey = 'swift_bearer_token_' . config('swift.outbound.username');
        Cache::forget($cacheKey);
    }
}
