<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftInvoiceClient extends BaseSwiftClient
{
    /**
     * API 2.22: Invoice Push API
     * PGA pushes the test invoice PDF / byte array to SWIFT.
     */
    public function pushInvoice(string $arn, string $transactionId, string $base64Invoice): array
    {
        $url = config('swift.endpoints.invoice_push');
        $payload = [
            'arn'             => $arn,
            'transactionId'   => $transactionId,
            'invoiceDocument' => $base64Invoice,
        ];

        Log::info("Calling SWIFT API 2.22 (Invoice Push) for ARN: {$arn}, Txn: {$transactionId}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }
}
