<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Models\SwiftBeItem;
use App\Jobs\TransmitArnJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ArnAuditController extends Controller
{
    /**
     * API 2.9: ARN Reconciliation API
     * SWIFT calls PGA seeking ARN details against a request ID and transmission date (or boeNo).
     */
    public function reconcileArn(Request $request): JsonResponse
    {
        $requestId = $request->input('requestId');
        $transmissionDate = $request->input('transmissionDate');
        $boeNo = $request->input('boeNo');

        if (empty($requestId)) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Precondition failed: Mandatory requestId is missing',
            ], 412);
        }

        Log::info("API 2.9 - Inbound ARN Recon from SWIFT", [
            'requestId'        => $requestId,
            'transmissionDate' => $transmissionDate,
            'boeNo'            => $boeNo,
        ]);

        // Never return all unrelated BE records if no filtering criteria is provided
        if (empty($transmissionDate) && empty($boeNo)) {
            return response()->json([
                'requestId'        => $requestId,
                'payloadCount'     => '0',
                'flag'             => 'R',
                'arnRequestBeItem' => [],
            ], 200);
        }

        $query = SwiftBeItem::with('header')->whereNotNull('arn');

        if (!empty($boeNo)) {
            $query->where('boe_no', (string) $boeNo);
        }

        if (!empty($transmissionDate)) {
            $dateStr = date('Y-m-d', strtotime((string) $transmissionDate));
            $query->where(function ($q) use ($dateStr) {
                $q->whereDate('arn_pushed_at', $dateStr)
                  ->orWhereDate('created_at', $dateStr);
            });
        }

        $items = $query->get();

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
        $validator = Validator::make($request->all(), [
            'requestId'              => 'required|string|max:100',
            'arnRequestBeItem'       => 'required|array|min:1',
            'arnRequestBeItem.*.arn' => 'required|string|max:60',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Validation failed: ' . $validator->errors()->first(),
            ], 422);
        }

        $requestId = $request->input('requestId');
        $requestedItems = $request->input('arnRequestBeItem', []);
        $requestedArns = array_values(array_unique(array_column($requestedItems, 'arn')));

        // Verify all requested ARNs exist in database (preserve existing ARNs, reject unknown)
        $existingItems = SwiftBeItem::with('header')
            ->whereIn('arn', $requestedArns)
            ->get()
            ->keyBy('arn');

        $missingArns = array_diff($requestedArns, $existingItems->keys()->toArray());
        if (!empty($missingArns)) {
            return response()->json([
                'statusCode'    => 0,
                'statusMessage' => 'Unknown ARN(s): ' . implode(', ', $missingArns),
            ], 404);
        }

        // Prevent duplicate dispatch for the exact same requestId
        $idempotencyKey = 'arn_repush_' . $requestId;
        if (!Cache::add($idempotencyKey, true, 300)) {
            Log::info("API 2.10 - Duplicate ARN Re-push ignored for Request: {$requestId}");
            return response()->json([
                'statusCode'    => '1',
                'statusMessage' => ' Success ',
            ], 200);
        }

        // Build canonical payload from preserved DB records
        $arnPayload = $existingItems->map(function ($item) {
            return [
                'arn'       => $item->arn,
                'uniqueId'  => $item->header->unique_id ?? '',
                'boeNo'     => $item->boe_no,
                'boeDate'   => $item->boe_date ? $item->boe_date->format('Y-m-d') : '',
                'invoiceNo' => $item->invoice_sr_no,
                'itemNo'    => $item->item_no,
                'siteId'    => $item->site_id,
                'cthNo'     => $item->cth_no ?? '',
            ];
        })->values()->toArray();

        Log::info("API 2.10 - Inbound ARN Re-push Request from SWIFT", [
            'requestId' => $requestId,
            'arnCount'  => count($arnPayload),
        ]);

        dispatch(new TransmitArnJob($requestId, date('Y-m-d'), $arnPayload, 'R'));

        return response()->json([
            'statusCode'    => '1',
            'statusMessage' => ' Success ',
        ], 200);
    }
}
