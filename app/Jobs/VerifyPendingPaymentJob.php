<?php

namespace App\Jobs;

use App\Models\SwiftPayment;
use App\Services\Swift\SwiftPaymentClient;
use App\Services\Lims\LimsIntegrationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class VerifyPendingPaymentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $transactionId;

    public function __construct(string $transactionId)
    {
        $this->transactionId = $transactionId;
    }

    public function handle(SwiftPaymentClient $paymentClient, LimsIntegrationService $limsService): void
    {
        Log::info("VerifyPendingPaymentJob: Calling Double-Verification API 2.19 for Txn: {$this->transactionId}");

        $response = $paymentClient->doubleVerifyPayment($this->transactionId);

        if ($response['status'] === 200 && !empty($response['body'])) {
            $data = $response['body'];
            $status = strtoupper($data['Payment Status'] ?? $data['paymentStatus'] ?? 'PENDING');

            $payment = SwiftPayment::where('transaction_id', $this->transactionId)->first();

            if ($payment) {
                $payment->update([
                    'payment_status' => $status,
                ]);

                if ($status === 'SUCCESS') {
                    $limsService->syncPaymentToLims($payment);
                }
            }
        }
    }
}
