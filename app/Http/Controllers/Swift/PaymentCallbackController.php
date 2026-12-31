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

    /**
     * API 2.17: GST Detail API (SWIFT -> PGA)
     * SWIFT pushes importer GST details and receives a PayU payment link and uniqueTransactionId.
     */
    public function handleGstDetails(Request $request): JsonResponse
    {
        $arn = trim((string) ($request->input('arn') ?? ''));
        $boeNo = trim((string) ($request->input('beNo') ?? $request->input('boeNo') ?? ''));
        $gstNumber = trim((string) ($request->input('gstNumber') ?? ''));
        $gstHolderName = trim((string) ($request->input('gstHolderName') ?? ''));
        $gstHolderAddress = trim((string) ($request->input('gstHolderAddress') ?? ''));

        if ($arn === '' || $boeNo === '') {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition Failed: Mandatory arn or beNo/boeNo missing',
            ], 412);
        }

        Log::info("API 2.17 - Inbound GST Details received from SWIFT for ARN: {$arn}, BE: {$boeNo}");

        $existingPayment = SwiftPayment::where('arn', $arn)->orderByDesc('id')->first();
        $amount = (float) ($existingPayment?->amount ?? 0);

        $limsBase = rtrim((string) config('services.lims.base_url', 'https://uat.tclims.in'), '/');
        $limsSecret = (string) config('services.lims.secret', 'tc_lims_secret_key_2026');

        $paymentLink = null;
        $uniqueTransactionId = null;

        try {
            $limsResponse = \Illuminate\Support\Facades\Http::withoutVerifying()
                ->acceptJson()
                ->timeout(15)
                ->withHeaders(['X-LIMS-KEY' => $limsSecret])
                ->post("{$limsBase}/api/v1/swift/payment/initiate-gst", [
                    'arn'                => $arn,
                    'boe_no'             => $boeNo,
                    'amount'             => $amount,
                    'gst_number'         => $gstNumber,
                    'gst_holder_name'    => $gstHolderName,
                    'gst_holder_address' => $gstHolderAddress,
                ]);

            if ($limsResponse->successful()) {
                $data = $limsResponse->json();
                $paymentLink = $data['paymentlink'] ?? null;
                $uniqueTransactionId = $data['uniqueTransactionId'] ?? null;
                if (isset($data['amount'])) {
                    $amount = (float) $data['amount'];
                }
            } else {
                Log::warning("LIMS initiate-gst returned {$limsResponse->status()}: " . $limsResponse->body());
            }
        } catch (\Throwable $e) {
            Log::error("LIMS initiate-gst call failed: " . $e->getMessage());
        }

        // Idempotent reuse if LIMS was unreachable and an active PENDING link already exists
        if (empty($uniqueTransactionId) && $existingPayment && $existingPayment->payment_status === 'PENDING' && !empty($existingPayment->unique_transaction_id) && !empty($existingPayment->payment_link)) {
            $uniqueTransactionId = $existingPayment->unique_transaction_id;
            $paymentLink = $existingPayment->payment_link;
        }

        $attributes = [
            'arn'                  => $arn,
            'boe_no'               => $boeNo,
            'amount'               => $amount,
            'gst_number'           => $gstNumber,
            'gst_holder_name'      => $gstHolderName,
            'gst_holder_address'   => $gstHolderAddress,
            'payment_status'       => 'PENDING',
            'raw_callback_payload' => $request->all(),
        ];

        // Preserve failed attempt history: update by unique_transaction_id (or create new row per attempt)
        if (!empty($uniqueTransactionId)) {
            SwiftPayment::updateOrCreate(
                ['unique_transaction_id' => $uniqueTransactionId],
                array_merge($attributes, [
                    'payment_link'   => $paymentLink ?: (rtrim($limsBase, '/') . '/payment/link/' . $uniqueTransactionId),
                    'transaction_id' => $uniqueTransactionId,
                ])
            );
        } else {
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $uniqueTransactionId = 'TXN' . date('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
                $resolvedLink = $paymentLink ?: (rtrim($limsBase, '/') . '/payment/link/' . $uniqueTransactionId);
                try {
                    SwiftPayment::create(array_merge($attributes, [
                        'unique_transaction_id' => $uniqueTransactionId,
                        'transaction_id'        => $uniqueTransactionId,
                        'payment_link'          => $resolvedLink,
                    ]));
                    $paymentLink = $resolvedLink;
                    break;
                } catch (\Illuminate\Database\QueryException $e) {
                    if ($e->getCode() !== '23000' || $attempt === 4) {
                        throw $e;
                    }
                }
            }
        }

        return response()->json([
            'paymentlink'         => $paymentLink,
            'arn'                 => $arn,
            'acknowledgement'     => 'Payment initiated successfully',
            'boeNo'               => $boeNo,
            'uniqueTransactionId' => $uniqueTransactionId,
        ], 200);
    }

    /**
     * API 2.18: Payment Verification API (SWIFT -> PGA)
     * SWIFT sends uniqueTransactionId, boeNo, and arn to check payment status.
     */
    public function verifyPayment(Request $request): JsonResponse
    {
        $arn = trim((string) ($request->input('arn') ?? ''));
        $boeNo = trim((string) ($request->input('boeNo') ?? $request->input('beNo') ?? ''));
        $uniqueTransactionId = trim((string) ($request->input('uniqueTransactionId') ?? ''));

        if ($arn === '' || $uniqueTransactionId === '') {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition Failed: Mandatory arn or uniqueTransactionId missing',
            ], 412);
        }

        Log::info("API 2.18 - Inbound Payment Verification request for ARN: {$arn}, Txn: {$uniqueTransactionId}");

        $payment = SwiftPayment::where('unique_transaction_id', $uniqueTransactionId)->first()
            ?? SwiftPayment::where('arn', $arn)->orderByDesc('id')->first();

        $status = strtoupper((string) ($payment?->payment_status ?? 'PENDING'));
        if ($status === 'INITIATED') {
            $status = 'PENDING';
        }

        // Query LIMS for live PayU status
        try {
            $limsBase = rtrim((string) config('services.lims.base_url', 'https://uat.tclims.in'), '/');
            $limsSecret = (string) config('services.lims.secret', 'tc_lims_secret_key_2026');

            $limsResponse = \Illuminate\Support\Facades\Http::withoutVerifying()
                ->acceptJson()
                ->timeout(15)
                ->withHeaders(['X-LIMS-KEY' => $limsSecret])
                ->post("{$limsBase}/api/v1/swift/payment/verify", [
                    'arn'                   => $arn,
                    'boe_no'                => $boeNo,
                    'unique_transaction_id' => $uniqueTransactionId,
                ]);

            if ($limsResponse->successful()) {
                $limsStatus = strtoupper((string) ($limsResponse->json('paymentTransactionStatus') ?? ''));
                if (in_array($limsStatus, ['SUCCESS', 'FAILED', 'PENDING'], true)) {
                    $status = $limsStatus;
                }
            }
        } catch (\Throwable $e) {
            Log::warning("LIMS payment/verify fallback to local status: " . $e->getMessage());
        }

        if ($payment) {
            $payment->update([
                'payment_status'    => $status,
                'payment_date_time' => $status === 'SUCCESS' ? ($payment->payment_date_time ?? now()) : $payment->payment_date_time,
            ]);
        }

        $swiftStatus = match ($status) {
            'SUCCESS' => 'Success',
            'FAILED'  => 'Failure',
            default   => 'Pending',
        };

        return response()->json([
            'arn'                      => $arn,
            'boeNo'                    => $boeNo ?: ($payment?->boe_no ?? ''),
            'uniqueTransactionId'      => $uniqueTransactionId,
            'paymentTransactionStatus' => $swiftStatus,
        ], 200);
    }

    /**
     * PayGov (NDML SurePay) Transaction Details Push (SWIFT -> PGA, Section 4.4 & 5).
     * Idempotent on messageId; returns {"status":"RECEIVED","messageId":"..."}.
     */
    public function handlePayGovTransaction(Request $request): JsonResponse
    {
        $messageId = trim((string) ($request->input('messageId') ?? ''));
        $arn = trim((string) ($request->input('arn') ?? ''));
        $boeNo = trim((string) ($request->input('boeNo') ?? ''));
        $iec = trim((string) ($request->input('iec') ?? ''));
        $region = strtoupper(trim((string) ($request->input('region') ?? '')));
        $pushedOn = $request->input('pushedOn');
        $tx = $request->input('transaction', []);

        $orderId = trim((string) ($tx['orderId'] ?? ''));
        $paymentStatus = strtoupper(trim((string) ($tx['paymentStatus'] ?? '')));

        if ($messageId === '' || $arn === '' || $orderId === '' || !in_array($paymentStatus, ['SUCCESS', 'FAILED'], true)) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition Failed: Mandatory messageId, arn, transaction.orderId, or valid paymentStatus missing',
            ], 412);
        }

        // Idempotent deduplication: repeated deliveries must not create duplicates
        if (SwiftPayment::where('message_id', $messageId)->exists()) {
            return response()->json([
                'status'    => 'RECEIVED',
                'messageId' => $messageId,
            ], 200);
        }

        Log::info("PayGov Transaction Push received for ARN: {$arn}, OrderId: {$orderId}, Status: {$paymentStatus}, MessageId: {$messageId}");

        $surePayTxnId = trim((string) ($tx['surePayTxnId'] ?? ''));
        $bankRefNo = trim((string) ($tx['bankRefNo'] ?? ''));
        $paymentMode = trim((string) ($tx['paymentMode'] ?? ''));
        $currencyCode = trim((string) ($tx['currencyCode'] ?? 'INR')) ?: 'INR';
        $baseAmount = isset($tx['baseAmount']) ? (float) $tx['baseAmount'] : null;
        $gstAmount = isset($tx['gstAmount']) ? (float) $tx['gstAmount'] : null;
        $totalAmount = (float) ($tx['totalAmount'] ?? 0);
        $paymentDate = !empty($tx['paymentDate']) ? date('Y-m-d H:i:s', strtotime((string) $tx['paymentDate'])) : null;
        $pushedAt = !empty($pushedOn) ? date('Y-m-d H:i:s', strtotime((string) $pushedOn)) : now();

        $uniqueTxnRef = $surePayTxnId ?: $orderId;

        $payment = SwiftPayment::updateOrCreate(
            ['order_id' => $orderId],
            [
                'arn'                   => $arn,
                'boe_no'                => $boeNo ?: null,
                'amount'                => $totalAmount,
                'base_amount'           => $baseAmount,
                'gst_amount'            => $gstAmount,
                'region'                => $region ?: null,
                'iec'                   => $iec ?: null,
                'message_id'            => $messageId,
                'sure_pay_txn_id'       => $surePayTxnId ?: null,
                'unique_transaction_id' => $uniqueTxnRef,
                'transaction_id'        => $uniqueTxnRef,
                'bank_ref_no'           => $bankRefNo ?: null,
                'payment_mode'          => $paymentMode ?: null,
                'currency_code'         => $currencyCode,
                'payment_status'        => $paymentStatus,
                'payment_date_time'     => $paymentDate,
                'pushed_on'             => $pushedAt,
                'raw_callback_payload'  => $request->all(),
            ]
        );

        // Notify LIMS about PayGov outcome
        try {
            $limsBase = rtrim((string) config('services.lims.base_url', 'https://uat.tclims.in'), '/');
            $limsSecret = (string) config('services.lims.secret', 'tc_lims_secret_key_2026');

            \Illuminate\Support\Facades\Http::withoutVerifying()
                ->acceptJson()
                ->timeout(8)
                ->withHeaders(['X-LIMS-KEY' => $limsSecret])
                ->post("{$limsBase}/api/v1/swift/payment/paygov-callback", [
                    'arn'             => $arn,
                    'boe_no'          => $boeNo,
                    'order_id'        => $orderId,
                    'sure_pay_txn_id' => $surePayTxnId,
                    'payment_status'  => $paymentStatus,
                    'total_amount'    => $totalAmount,
                ]);
        } catch (\Throwable $e) {
            Log::warning("LIMS paygov-callback notification failed: " . $e->getMessage());
        }

        return response()->json([
            'status'    => 'RECEIVED',
            'messageId' => $messageId,
        ], 200);
    }
}
