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
        Log::info("TransmitArnJob: Pushing " . count($this->arnItems) . " ARNs to SWIFT (Flag: {$this->flag})");

        try {
            $response = $arnClient->pushArns(
                $this->requestId,
                $this->transmissionDate,
                $this->arnItems,
                $this->flag
            );

            if ($response['status'] === 200) {
                $arns = array_column($this->arnItems, 'arn');
                SwiftBeItem::whereIn('arn', $arns)->update([
                    'status'        => 'ARN_PUSHED',
                    'arn_pushed_at' => now(),
                ]);
                Log::info("TransmitArnJob: Successfully confirmed ARN Push by SWIFT for Request: {$this->requestId}");
            } else {
                Log::error("TransmitArnJob: SWIFT returned error status: {$response['status']}");
                throw new \Exception("SWIFT ARN Push failed with status {$response['status']}");
            }
        } catch (Throwable $e) {
            Log::error("TransmitArnJob Exception: " . $e->getMessage());
            throw $e; // Triggers automatic queue retry
        }
    }
}
