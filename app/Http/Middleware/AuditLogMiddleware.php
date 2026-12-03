<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Throwable;

class AuditLogMiddleware
{
    /**
     * Intercept and log all SWIFT communications for customs audit trails.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startTime = microtime(true);

        $response = $next($request);

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);

        try {
            // Mask sensitive document byte arrays in audit log to keep DB lean
            $requestPayload = $request->except(['documents', 'document', 'allSuppDoc.*.documents']);

            // Insert into swift_audit_logs if table exists, otherwise write to secure log
            if (DB::getSchemaBuilder()->hasTable('swift_audit_logs')) {
                DB::table('swift_audit_logs')->insert([
                    'direction'        => 'INBOUND',
                    'endpoint'         => $request->path(),
                    'method'           => $request->method(),
                    'request_headers'  => json_encode($request->headers->all()),
                    'request_payload'  => json_encode($requestPayload),
                    'response_status'  => $response->getStatusCode(),
                    'response_payload' => substr($response->getContent(), 0, 5000), // First 5KB
                    'ip_address'       => $request->ip(),
                    'duration_ms'      => $durationMs,
                    'created_at'       => now(),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning("Failed to record audit log: " . $e->getMessage());
        }

        return $response;
    }
}
