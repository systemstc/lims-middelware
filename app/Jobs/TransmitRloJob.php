<?php

namespace App\Jobs;

use App\Models\SwiftReleaseOrder;
use App\Services\Swift\SwiftRloClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class TransmitRloJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $requestId;
    public string $transmissionDate;
    public array $releaseOrders;
    public string $flag;

    public int $tries = 3;
    public int $backoff = 30;

    public function __construct(string $requestId, string $transmissionDate, array $releaseOrders, string $flag = 'F')
    {
        $this->requestId = $requestId;
        $this->transmissionDate = $transmissionDate;
        $this->releaseOrders = $releaseOrders;
        $this->flag = $flag;
    }

    public function handle(SwiftRloClient $rloClient): void
    {
        Log::info("TransmitRloJob: Pushing " . count($this->releaseOrders) . " RLOs to SWIFT (Flag: {$this->flag})");

        try {
            $response = $rloClient->pushReleaseOrder(
                $this->requestId,
                $this->transmissionDate,
                $this->releaseOrders,
                $this->flag
            );

            if ($response['status'] === 200) {
                $arns = array_column($this->releaseOrders, 'arn');
                SwiftReleaseOrder::whereIn('arn', $arns)->update([
                    'status' => 'TRANSMITTED',
                ]);
                Log::info("TransmitRloJob: Successfully confirmed RLO Push by SWIFT for Request: {$this->requestId}");
            } else {
                Log::error("TransmitRloJob: SWIFT returned error status: {$response['status']}");
                throw new \Exception("SWIFT RLO Push failed with status {$response['status']}");
            }
        } catch (Throwable $e) {
            Log::error("TransmitRloJob Exception: " . $e->getMessage());
            throw $e;
        }
    }
}
