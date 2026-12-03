<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Models\SwiftReleaseOrder;
use App\Jobs\TransmitRloJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RloAuditController extends Controller
{
    /**
     * API 2.14: RLO reconciliation API
     * SWIFT calls PGA seeking Release Order / Test Report details against a request ID.
     */
    public function reconcileRlo(Request $request): JsonResponse
    {
        $requestId = $request->input('requestId');
        $transmissionDate = $request->input('transmissionDate');

        Log::info("API 2.14 - Inbound RLO Recon from SWIFT for Request: {$requestId}");

        $releaseOrders = SwiftReleaseOrder::where('status', 'TRANSMITTED')->get();

        $roList = $releaseOrders->map(function ($ro) {
            return [
                'arn'                        => $ro->arn,
                'icesUniqueId'               => $ro->ices_unique_id ?? '',
                'pgaCode'                    => $ro->pga_code ?? 'TC',
                'customSite'                 => $ro->custom_site,
                'boeNo'                      => $ro->boe_no,
                'boeDate'                    => $ro->boe_date ? $ro->boe_date->format('Y-m-d') : '',
                'invoiceSrNumber'            => $ro->invoice_sr_number,
                'itemNumber'                 => (string) $ro->item_number,
                'testReportNo'               => $ro->test_report_no,
                'releaseOrderDate'           => $ro->release_order_date ? $ro->release_order_date->format('Y-m-d') : '',
                'customerName'               => $ro->customer_name ?? '',
                'customerAddress'            => $ro->customer_address ?? '',
                'sampleForwardingLetterNo'   => $ro->sample_forwarding_letter_no ?? '',
                'sampleForwardingDate'       => $ro->sample_forwarding_date ? $ro->sample_forwarding_date->format('Y-m-d') : '',
                'dateOfReceiptOfSample'      => $ro->date_of_receipt_of_sample ? $ro->date_of_receipt_of_sample->format('Y-m-d') : '',
                'buyerName'                  => $ro->buyer_name ?? '',
                'buyerAddress'               => $ro->buyer_address ?? '',
                'sampleDescription'          => $ro->sample_description ?? '',
                'labSampleNo'                => $ro->lab_sample_no ?? '',
                'sampleCharacterristics'     => $ro->sample_characteristics ?? '',
                'dateOfPerfermanceOfTest'    => $ro->date_of_performance_of_test ? $ro->date_of_performance_of_test->format('Y-m-d') : '',
                'roOfficeCodeName'           => $ro->ro_office_code_name ?? '',
                'documentType'               => $ro->document_type ?? 'NOC test report',
                'document'                   => null, // Excluded in recon list to prevent giant payloads
                'testParameters'             => $ro->test_parameters ?? [],
            ];
        })->toArray();

        return response()->json([
            'requestId'        => $requestId,
            'transmissionDate' => $transmissionDate ?: date('Y-m-d'),
            'payloadCount'     => count($roList),
            'flag'             => 'F',
            'releaseOrder'     => $roList,
        ], 200);
    }

    /**
     * API 2.15: RLO re-push API
     * SWIFT calls PGA providing delta details for which PGA has to repush RLO via API 2.13.
     */
    public function repushRlo(Request $request): JsonResponse
    {
        $requestId = $request->input('requestId');
        $releaseOrders = $request->input('releaseOrder', []);

        Log::info("API 2.15 - Inbound RLO Re-push Request from SWIFT for " . count($releaseOrders) . " records");

        // Dispatch background job to repush RLOs with flag 'R'
        dispatch(new TransmitRloJob($requestId, date('Y-m-d'), $releaseOrders, 'R'));

        return response()->json([
            'statusCode'    => 1,
            'statusMessage' => 'Success',
        ], 200);
    }
}
