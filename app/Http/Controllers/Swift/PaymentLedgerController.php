<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Models\SwiftReconciliationLog;
use App\Models\SwiftPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentLedgerController extends Controller
{
    /**
     * API 2.21: Payment transaction ledger (EOD)
     * SWIFT pushes the payment ledger for transactions done for the day at T+1.
     */
    public function ingestLedger(Request $request): JsonResponse
    {
        Log::info("API 2.21 - Inbound Payment Transaction Ledger (EOD) from SWIFT");

        $count = (int) ($request->input('Count') ?? $request->input('count') ?? 0);
        $paymentDetails = $request->input('paymentDetails') ?? $request->input('Array of payment details') ?? [];

        $matchedCount = 0;
        $mismatches = [];

        foreach ($paymentDetails as $item) {
            $arn = $item['arn'] ?? $item['ARN'] ?? null;
            $txnId = $item['transactionId'] ?? $item['Payment Transaction ID'] ?? null;

            if ($arn && $txnId) {
                $exists = SwiftPayment::where('arn', $arn)
                    ->where('transaction_id', $txnId)
                    ->where('payment_status', 'SUCCESS')
                    ->exists();

                if ($exists) {
                    $matchedCount++;
                } else {
                    $mismatches[] = $item;
                }
            }
        }

        // Record EOD reconciliation log
        SwiftReconciliationLog::create([
            'entity_type'         => 'PAYMENT_LEDGER',
            'transmission_date'   => now()->subDay()->toDateString(),
            'expected_count'      => $count,
            'actual_count'        => $matchedCount,
            'missing_count'       => count($mismatches),
            'discrepancy_details' => $mismatches,
        ]);

        return response()->json([
            'count'          => $count,
            'statusMessage'  => count($mismatches) === 0 ? 'Success' : 'Ledger ingested with discrepancies logged',
        ], 200);
    }
}
