<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftPaymentClient extends BaseSwiftClient
{
    /**
     * API 2.17: Payment Details Push
     * PGA pushes lab testing fee amount and payment link to SWIFT dashboard.
     */
    public function pushPaymentDetails(
        string $arn,
        float $amount,
        string $paymentLink,
        string $boeNo = '',
        string $paymentPurpose = 'For clearing the payment details from PGA',
        string $applicationStatus = 'Approved for the payment of Item',
        array $paymentDetailsArray = []
    ): array {
        $url = config('swift.endpoints.payment_details');
        $amountStr = (string) $amount;

        $items = !empty($paymentDetailsArray)
            ? array_values(array_map(function (array $item) use ($amountStr): array {
                return [
                    'hsnCode'            => (string) ($item['hsnCode'] ?? $item['hsn_code'] ?? ''),
                    'productDescription' => (string) ($item['productDescription'] ?? $item['product_description'] ?? 'Textile Sample Testing Fee'),
                    'noOfSample'         => (string) ($item['noOfSample'] ?? $item['no_of_sample'] ?? '1'),
                    'totalAmount'        => (string) ($item['totalAmount'] ?? $item['total_amount'] ?? $amountStr),
                ];
            }, $paymentDetailsArray))
            : [[
                'hsnCode'            => '',
                'productDescription' => 'Textile Sample Testing Fee',
                'noOfSample'         => '1',
                'totalAmount'        => $amountStr,
            ]];

        $payload = [
            'boeNo'               => $boeNo,
            'arn'                 => $arn,
            'paymentAmount'       => $amountStr,
            'paymentPurpose'      => $paymentPurpose,
            'applicationStatus'   => $applicationStatus,
            'paymentDetailsArray' => $items,
        ];

        if ($paymentLink !== '') {
            $payload['paymentLink'] = $paymentLink;
        }

        Log::info("Calling SWIFT API 2.17 (Payment Details Push) for ARN: {$arn}, BE: {$boeNo}, Amount: {$amountStr}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }

    /**
     * API 2.19: Re-verification / Double verification API
     * Calls aggregator API to verify transaction status when callback is delayed.
     */
    public function doubleVerifyPayment(string $transactionId): array
    {
        $url = config('swift.endpoints.payment_double_verify');
        $payload = [
            'transactionId' => $transactionId,
        ];

        Log::info("Calling SWIFT API 2.19 (Double Verify) for Txn: {$transactionId}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }

    /**
     * API 2.20: To pull transaction details
     * Pulls transaction status from SWIFT based on ARN.
     */
    public function pullTransactionDetails(string $arn): array
    {
        $url = config('swift.endpoints.payment_pull');
        $payload = [
            'arn' => $arn,
        ];

        Log::info("Calling SWIFT API 2.20 (Pull Txn Details) for ARN: {$arn}");
        $response = $this->postJson($url, $payload);

        return [
            'status' => $response->status(),
            'body'   => $response->json(),
        ];
    }
}
