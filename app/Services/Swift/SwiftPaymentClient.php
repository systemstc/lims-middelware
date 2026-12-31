<?php

namespace App\Services\Swift;

use Illuminate\Support\Facades\Log;

class SwiftPaymentClient extends BaseSwiftClient
{
    /**
     * API 2.16: Payment Details Push (nocPaymentDetails)
     * PGA pushes lab testing fee details to SWIFT (payment link is issued later in API 2.17).
     */
    public function pushPaymentDetails(
        string $arn,
        float $amount,
        string $boeNo = '',
        string $paymentPurpose = 'For clearing the payment details from PGA',
        string $applicationStatus = 'Approved for the payment of Item',
        array $paymentDetailsArray = [],
        ?float $baseAmount = null,
        ?float $gstAmount = null,
        string $region = ''
    ): array {
        $url = config('swift.endpoints.payment_details');
        $cleanArn = trim($arn);
        $amountStr = number_format($amount, 2, '.', '');

        $items = !empty($paymentDetailsArray)
            ? array_values(array_map(function (array $item) use ($amountStr): array {
                $itemTotal = isset($item['totalAmount']) || isset($item['total_amount'])
                    ? number_format((float) ($item['totalAmount'] ?? $item['total_amount']), 2, '.', '')
                    : $amountStr;

                return [
                    'hsnCode'            => (string) ($item['hsnCode'] ?? $item['hsn_code'] ?? ''),
                    'productDescription' => (string) ($item['productDescription'] ?? $item['product_description'] ?? 'Textile Sample Testing Fee'),
                    'noOfSample'         => (string) ($item['noOfSample'] ?? $item['no_of_sample'] ?? '1'),
                    'totalAmount'        => $itemTotal,
                ];
            }, $paymentDetailsArray))
            : [[
                'hsnCode'            => '',
                'productDescription' => 'Textile Sample Testing Fee',
                'noOfSample'         => '1',
                'totalAmount'        => $amountStr,
            ]];

        $payload = [
            'boeNo'               => trim($boeNo),
            'arn'                 => $cleanArn,
            'paymentAmount'       => $amountStr,
            'paymentPurpose'      => $paymentPurpose,
            'applicationStatus'   => $applicationStatus,
            'paymentDetailsArray' => $items,
        ];

        if ($baseAmount !== null && $gstAmount !== null) {
            if (abs(($baseAmount + $gstAmount) - $amount) >= 0.01) {
                throw new \InvalidArgumentException('paymentAmount must equal baseAmount + gstAmount.');
            }
            $payload['baseAmount'] = number_format($baseAmount, 2, '.', '');
            $payload['gstAmount']  = number_format($gstAmount, 2, '.', '');
        }
        if (trim($region) !== '') {
            $payload['region'] = strtoupper(trim($region));
        }

        Log::info("Calling SWIFT API 2.16 (Payment Details Push) for ARN: {$cleanArn}, BE: {$boeNo}, Amount: {$amountStr}, Region: " . ($payload['region'] ?? 'N/A'));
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
