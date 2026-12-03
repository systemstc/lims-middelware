<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Models\SwiftPayment;
use App\Services\Lims\LimsIntegrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentCallbackController extends Controller
{
    protected LimsIntegrationService $limsService;

    public function __construct(LimsIntegrationService $limsService)
    {
        $this->limsService = $limsService;
    }

    /**
     * API 2.18: Call Back API
     * PayU / Payment Aggregator or SWIFT pushes the transaction status.
     */
    public function handleCallback(Request $request): JsonResponse
    {
        Log::info("API 2.18 - Inbound Payment Callback received");

        $arn = $request->input('ARN') ?? $request->input('arn');
        $txnId = $request->input('Payment Transaction ID') ?? $request->input('transactionId');
        $paymentRef = $request->input('Payment Reference Number') ?? $request->input('paymentRefNo');
        $bankRef = $request->input('Bank Reference Number') ?? $request->input('bankRefNo');
        $bankCode = $request->input('Bank Code') ?? $request->input('bankCode');
        $amount = (float) ($request->input('Payment Amount') ?? $request->input('amount') ?? 0);
        $type = $request->input('Payment Type') ?? $request->input('paymentType');
        $category = $request->input('Payment Category') ?? $request->input('paymentCategory');
        $currency = $request->input('Currency Code') ?? $request->input('currencyCode') ?? 'INR';
        $status = strtoupper($request->input('Payment Status') ?? $request->input('paymentStatus') ?? 'SUCCESS');
        $paymentDateTime = $request->input('Payment Date Time') ?? $request->input('paymentDateTime') ?? now();

        if (empty($arn) || empty($txnId)) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition Failed: ARN or Transaction ID missing',
            ], 412);
        }

        $payment = SwiftPayment::updateOrCreate(
            ['arn' => $arn],
            [
                'amount'                => $amount,
                'transaction_id'        => $txnId,
                'payment_ref_no'        => $paymentRef,
                'bank_ref_no'           => $bankRef,
                'bank_code'             => $bankCode,
                'payment_type'          => $type,
                'payment_category'      => $category,
                'currency_code'         => $currency,
                'payment_status'        => $status,
                'payment_date_time'     => $paymentDateTime,
                'raw_callback_payload'  => $request->all(),
            ]
        );

        // Notify LIMS so testing/processing can begin
        if ($status === 'SUCCESS') {
            $this->limsService->syncPaymentToLims($payment);
        }

        return response()->json([
            'arn'           => $arn,
            'transactionId' => $txnId,
        ], 200);
    }
}
