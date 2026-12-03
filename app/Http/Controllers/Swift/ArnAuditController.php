<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Models\SwiftBeItem;
use App\Jobs\TransmitArnJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ArnAuditController extends Controller
{
    /**
     * API 2.9: ARN Reconciliation API
     * SWIFT calls PGA seeking ARN details against a request ID and transmission date.
     */
    public function reconcileArn(Request $request): JsonResponse
    {
        $requestId = $request->input('requestId');
        $transmissionDate = $request->input('transmissionDate');

        Log::info("API 2.9 - Inbound ARN Recon from SWIFT for Request: {$requestId}");

        $items = SwiftBeItem::whereNotNull('arn')->get();

        $arnList = $items->map(function ($item) {
            return [
                'arn'        => $item->arn,
                'uniqueId'   => $item->header->unique_id ?? '',
                'boeNo'      => $item->boe_no,
                'boeDate'    => $item->boe_date ? $item->boe_date->format('Y-m-d') : '',
                'invoiceNo'  => $item->invoice_sr_no,
                'itemNo'     => $item->item_no,
                'siteId'     => $item->site_id,
                'cthNo'      => $item->cth_no ?? '',
            ];
        })->toArray();

        return response()->json([
            'requestId'        => $requestId,
            'payloadCount'     => (string) count($arnList),
            'flag'             => 'R',
            'arnRequestBeItem' => $arnList,
        ], 200);
    }

    /**
     * API 2.10: ARN Re-Push Request API
     * SWIFT calls PGA providing delta ARN/BE details for which PGA has to repush ARN via API 2.8.
     */
    public function repushArn(Request $request): JsonResponse
    {
        $requestId = $request->input('requestId');
        $arnItems = $request->input('arnRequestBeItem', []);

        Log::info("API 2.10 - Inbound ARN Re-push Request from SWIFT for " . count($arnItems) . " items");

        // Dispatch background job to repush ARNs with flag 'R'
        dispatch(new TransmitArnJob($requestId, date('Y-m-d'), $arnItems, 'R'));

        return response()->json([
            'statusCode'    => "1",
            'statusMessage' => " Success ",
        ], 200);
    }
}
