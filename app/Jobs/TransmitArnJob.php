<?php

namespace App\Jobs;

use App\Models\SwiftBeItem;
use App\Services\Swift\SwiftArnClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class TransmitArnJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $requestId;
    public string $transmissionDate;
    public array $arnItems;
    public string $flag;

    public int $tries = 3;
    public int $backoff = 30; // Retry after 30 seconds

    public function __construct(string $requestId, string $transmissionDate, array $arnItems, string $flag = 'F')
    {
        $this->requestId = $requestId;
        $this->transmissionDate = $transmissionDate;
        $this->arnItems = $arnItems;
        $this->flag = $flag;
    }

    public function handle(SwiftArnClient $arnClient): void
    {
        Log::info("TransmitArnJob: Pushing " . count($this->arnItems) . " ARNs to SWIFT", [
            'requestId' => $this->requestId,
            'flag'      => $this->flag,
        ]);

        try {
            $response = $arnClient->pushArns(
                $this->requestId,
                $this->transmissionDate,
                $this->arnItems,
                $this->flag
            );

            $status = $response['status'] ?? 0;
            $body = $response['body'] ?? null;

            if ($status !== 200) {
                Log::error("TransmitArnJob: SWIFT returned HTTP error", [
                    'requestId' => $this->requestId,
                    'status'    => $status,
                ]);
                throw new \Exception("SWIFT ARN Push failed with HTTP status {$status}");
            }

            // Distinguish transport HTTP 200 from business-level rejection in response body
            if (!is_array($body)) {
                Log::error("TransmitArnJob: Malformed/non-JSON response body from SWIFT", [
                    'requestId' => $this->requestId,
                ]);
                throw new \Exception("SWIFT ARN Push returned malformed JSON response");
            }

            $statusCode = $body['statusCode'] ?? null;
            $hasErrors = !empty($body['errors']) || !empty($body['errorCode']);
            $isRejected = $hasErrors || ($statusCode !== null && in_array((string) $statusCode, ['0', 'F', 'FAIL', 'ERROR'], true));

            if ($isRejected) {
                $msg = $body['statusMessage'] ?? ($body['errors'][0] ?? 'Business-level rejection');
                Log::error("TransmitArnJob: SWIFT rejected ARN push in response body", [
                    'requestId'  => $this->requestId,
                    'statusCode' => $statusCode,
                    'message'    => $msg,
                ]);
                throw new \Exception("SWIFT ARN Push rejected: {$msg}");
            }

            $arns = array_column($this->arnItems, 'arn');
            SwiftBeItem::whereIn('arn', $arns)->update([
                'status'        => 'ARN_PUSHED',
                'arn_pushed_at' => now(),
            ]);

            Log::info("TransmitArnJob: Successfully confirmed ARN Push by SWIFT", [
                'requestId' => $this->requestId,
                'arnCount'  => count($arns),
            ]);
        } catch (Throwable $e) {
            Log::error("TransmitArnJob Exception: " . $e->getMessage(), [
                'requestId' => $this->requestId,
            ]);
            throw $e; // Triggers automatic queue retry
        }
    }
}
