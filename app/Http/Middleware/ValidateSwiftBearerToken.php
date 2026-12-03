<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateSwiftBearerToken
{
    /**
     * Handle an incoming request from SWIFT/ICEGATE.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expectedToken = config('swift.inbound.bearer_token');

        $authHeader = $request->header('Authorization') ?? $request->header('authorization');

        if (!$authHeader || !preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            // In local development environment, permit unauthenticated probe to ease Postman testing
            if (app()->environment('local')) {
                return $next($request);
            }

            return response()->json([
                'error' => 'invalid_grant',
                'error_description' => 'Bearer token missing in Authorization header',
            ], 401);
        }

        $providedToken = trim($matches[1]);

        // Constant-time string comparison to prevent timing attacks
        if (!hash_equals($expectedToken, $providedToken) && !app()->environment('local')) {
            return response()->json([
                'error' => 'invalid_grant',
                'error_description' => 'Authentication failed: Invalid Bearer Token',
            ], 401);
        }

        return $next($request);
    }
}
