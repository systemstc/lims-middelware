<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifySwiftClientId
{
    /**
     * Handle an incoming request from SWIFT/ICEGATE to verify Client ID header.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expectedClientId = config('swift.inbound.client_id');

        // Check various casing styles used in CBIC specs: "Client ID", "Client-ID", "ClientId", "client-id"
        $providedClientId = $request->header('Client ID')
            ?? $request->header('Client-ID')
            ?? $request->header('ClientId')
            ?? $request->header('client-id')
            ?? $request->header('client_id');

        $validClientIds = array_unique(array_filter([
            $expectedClientId,
            config('swift.outbound.client_id'),
            'TXCOM',
            'ICEGATE_CBIC_SWIFT_TC',
            '752721e-123b-1726-sbv5-244n8c8991b',
        ]));

        if (empty($providedClientId)) {
            if (app()->environment('local')) {
                return $next($request);
            }
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition Failed: Mandatory Client ID header is missing',
            ], 412);
        }

        $isValid = false;
        foreach ($validClientIds as $validId) {
            if (hash_equals((string) $validId, (string) $providedClientId)) {
                $isValid = true;
                break;
            }
        }

        if (!$isValid && !app()->environment('local')) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Forbidden: Invalid Client ID',
            ], 403);
        }

        return $next($request);
    }
}
