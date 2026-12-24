<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftInvoiceClient extends BaseSwiftClient
{
    /**
     * API 2.19: Invoice Push API (nocGstInvoiceArray)
     * PGA pushes the uploaded GST invoice PDF (Base64) with payment status to SWIFT.
     */
    public function pushInvoice(
        string $arn,
        string $uniqueTransactionId,
        string $base64Invoice,
        string $boeNo = '',
        string $paymentTransactionStatus = 'Success'
    ): array {
        $url = config('swift.endpoints.invoice_push');
        $cleanArn = trim($arn);
        $payload = [
            'uniqueTransactionId'      => $uniqueTransactionId,
            'boeNo'                    => trim($boeNo),
            'arn'                      => $cleanArn,
            'paymentTransactionStatus' => $paymentTransactionStatus,
            'gstInvoiceByteArray'      => $base64Invoice,
        ];

        Log::info("Calling SWIFT API 2.19 (Invoice Push) for ARN: {$cleanArn}, Txn: {$uniqueTransactionId}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }
}
