<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\SwiftBeItem;
use App\Models\SwiftQuery;
use App\Models\SwiftReleaseOrder;
use App\Models\SwiftPayment;
use App\Models\SwiftInvoice;
use App\Jobs\TransmitArnJob;
use App\Jobs\TransmitRloJob;
use App\Services\Swift\SwiftBeClient;
use App\Services\Swift\SwiftDocClient;
use App\Services\Swift\SwiftQueryClient;
use App\Services\Swift\SwiftPaymentClient;
use App\Services\Swift\SwiftInvoiceClient;
use App\Services\Lims\LimsIntegrationService;
use App\Services\Storage\DocumentOffloadService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class InternalLimsController extends Controller
{
    protected LimsIntegrationService $limsService;
    protected SwiftQueryClient $queryClient;
    protected SwiftPaymentClient $paymentClient;
    protected SwiftInvoiceClient $invoiceClient;
    protected DocumentOffloadService $storageService;

    public function __construct(
        LimsIntegrationService $limsService,
        SwiftQueryClient $queryClient,
        SwiftPaymentClient $paymentClient,
        SwiftInvoiceClient $invoiceClient,
        DocumentOffloadService $storageService
    ) {
        $this->limsService = $limsService;
        $this->queryClient = $queryClient;
        $this->paymentClient = $paymentClient;
        $this->invoiceClient = $invoiceClient;
        $this->storageService = $storageService;
    }

    /**
     * Triggered by LIMS: Generate ARN for BE item and push to SWIFT (API 2.8).
     */
    public function generateAndPushArn(Request $request): JsonResponse
    {
        $itemId = $request->input('be_item_id');
        $item = SwiftBeItem::findOrFail($itemId);

        $arn = $this->limsService->generateArnForItem($item);

        $payload = [[
            'arn'       => $arn,
            'uniqueId'  => $item->header->unique_id ?? '',
            'boeNo'     => $item->boe_no,
            'boeDate'   => $item->boe_date ? $item->boe_date->format('Y-m-d') : '',
            'invoiceNo' => $item->invoice_sr_no,
            'itemNo'    => $item->item_no,
            'siteId'    => $item->site_id,
            'cthNo'     => $item->cth_no ?? '',
        ]];

        dispatch(new TransmitArnJob('arn_' . date('YmdHis'), date('Y-m-d'), $payload, 'F'));

        return response()->json([
            'status'  => 'success',
            'arn'     => $arn,
            'message' => 'ARN generated and queued for push to SWIFT',
        ]);
    }

    /**
     * Triggered by LIMS: PGA officer raises clarification query -> Pushes to SWIFT (API 2.11).
     */
    public function raiseQuery(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'arn'               => 'required|string',
            'query_description' => 'required|string',
            'officer_id'        => 'required|string',
            'officer_name'      => 'required|string',
        ]);

        $item = SwiftBeItem::where('arn', $validated['arn'])->firstOrFail();
        $queryIdentifier = 'QI' . date('Ymd') . rand(1000, 9999);
        $requestId = 'qry_' . date('YmdHis');

        $queryPayload = [[
            'boeNo'            => (int) $item->boe_no,
            'boeDate'          => $item->boe_date ? $item->boe_date->format('Y-m-d') : '',
            'customSite'       => $item->site_id,
            'invoiceSrNumber'  => $item->invoice_sr_no,
            'cthCode'          => $item->cth_no ?? '',
            'itemNumber'       => $item->item_no,
            'arn'              => $item->arn,
            'queryDescription' => $validated['query_description'],
            'queryIdentifier'  => $queryIdentifier,
            'officerId'        => $validated['officer_id'],
            'officerName'      => $validated['officer_name'],
        ]];

        try {
            $response = $this->queryClient->pushQueries($requestId, date('Y-m-d'), $queryPayload);
        } catch (RequestException $e) {
            $swiftBody = $e->response?->json() ?? $e->response?->body();
            $errorMsg = data_get($swiftBody, 'errors.0')
                ?? data_get($swiftBody, 'message')
                ?? 'SWIFT Query Push failed';

            Log::error('SWIFT Query Push failed', [
                'request_id' => $requestId,
                'payload'    => $queryPayload,
                'status'     => $e->response?->status(),
                'response'   => $swiftBody,
            ]);

            return response()->json([
                'status'         => 'error',
                'message'        => $errorMsg,
                'swift_response' => $swiftBody,
            ], $e->response?->status() ?: 502);
        } catch (\Throwable $e) {
            Log::error('SWIFT Query Push error', [
                'request_id' => $requestId,
                'payload'    => $queryPayload,
                'error'      => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Unable to reach SWIFT Query Push service: ' . $e->getMessage(),
            ], 502);
        }

        SwiftQuery::create([
            'request_id'         => $requestId,
            'query_identifier'   => $queryIdentifier,
            'arn'                => $item->arn,
            'boe_no'             => $item->boe_no,
            'boe_date'           => $item->boe_date,
            'custom_site'        => $item->site_id,
            'invoice_sr_number'  => $item->invoice_sr_no,
            'cth_code'           => $item->cth_no,
            'item_number'        => $item->item_no,
            'query_description'  => $validated['query_description'],
            'officer_id'         => $validated['officer_id'],
            'officer_name'       => $validated['officer_name'],
            'status'             => 'PENDING_REPLY',
            'pushed_to_swift_at' => now(),
        ]);

        return response()->json([
            'status'           => 'success',
            'query_identifier' => $queryIdentifier,
            'swift_response'   => $response,
        ]);
    }

    /**
     * Triggered by LIMS: Lab completes testing and approves NOC -> Pushes RLO to SWIFT (API 2.13).
     */
    public function releaseNoc(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'arn'                         => 'required|string',
            'test_report_no'              => 'required|string',
            'release_order_date'          => 'required|date',
            'customer_name'               => 'nullable|string',
            'customer_address'            => 'nullable|string',
            'sample_forwarding_letter_no' => 'nullable|string',
            'sample_forwarding_date'      => 'nullable|string',
            'date_of_receipt_of_sample'   => 'nullable|string',
            'buyer_name'                  => 'nullable|string',
            'buyer_address'               => 'nullable|string',
            'sample_description'          => 'nullable|string',
            'lab_sample_no'               => 'nullable|string',
            'sample_characteristics'      => 'nullable|string',
            'date_of_performance_of_test' => 'nullable|string',
            'ro_office_code_name'         => 'nullable|string',
            'document_type'               => 'nullable|string',
            'test_parameters'             => 'required|array', // [{testParameterName: "...", testParameterValue: "..."}]
            'document_base64'             => 'nullable|string',
        ]);

        $item = SwiftBeItem::where('arn', $validated['arn'])->firstOrFail();
        $requestId = 'rlo_' . date('YmdHis');

        $docPath = null;
        if (!empty($validated['document_base64'])) {
            $stored = $this->storageService->storeBase64Document(
                $validated['document_base64'],
                'NOC_' . $item->arn,
                'noc_test_report'
            );
            $docPath = $stored['file_path'];
        }

        $rlo = SwiftReleaseOrder::updateOrCreate(
            ['arn' => $item->arn],
            [
                'request_id'                  => $requestId,
                'ices_unique_id'              => $item->header->unique_id ?? '',
                'pga_code'                    => 'TC',
                'custom_site'                 => $item->site_id,
                'boe_no'                      => $item->boe_no,
                'boe_date'                    => $item->boe_date,
                'invoice_sr_number'           => $item->invoice_sr_no,
                'item_number'                 => $item->item_no,
                'test_report_no'              => $validated['test_report_no'],
                'release_order_date'          => $validated['release_order_date'],
                'customer_name'               => $validated['customer_name'] ?? '',
                'test_parameters'             => $validated['test_parameters'],
                'document_path'               => $docPath,
                'status'                      => 'TRANSMITTED',
                'transmitted_at'              => now(),
            ]
        );

        $item->update(['status' => 'NOC_ISSUED']);

        // Queue RLO dispatch to SWIFT (matching ICEGATE releaseOrderTextilePush DTO)
        $payload = [[
            'arn'                      => $rlo->arn,
            'icesUniqueId'             => $rlo->ices_unique_id ?? '',
            'boeNo'                    => (int) $rlo->boe_no,
            'boeDate'                  => $rlo->boe_date ? $rlo->boe_date->format('Y-m-d') : '',
            'pgaCode'                  => 'TXCOM',
            'customSite'               => $rlo->custom_site,
            'invoiceSrNumber'          => (string) $rlo->invoice_sr_number,
            'itemNumber'               => (string) $rlo->item_number,
            'testReportNo'             => $rlo->test_report_no,
            'releaseOrderDate'         => $rlo->release_order_date ? $rlo->release_order_date->format('Y-m-d') : '',
            'customerName'             => $rlo->customer_name ?: 'Customs Importer',
            'customerAddress'          => $validated['customer_address'] ?? 'India',
            'sampleForwardingLetterNo' => $validated['sample_forwarding_letter_no'] ?? $rlo->test_report_no,
            'sampleForwardingDate'     => $validated['sample_forwarding_date'] ?? date('Y-m-d'),
            'dateOfReceiptOfSample'    => $validated['date_of_receipt_of_sample'] ?? date('Y-m-d'),
            'buyerName'                => $validated['buyer_name'] ?? ($rlo->customer_name ?: 'Customs Importer'),
            'buyerAddress'             => $validated['buyer_address'] ?? ($validated['customer_address'] ?? 'India'),
            'sampleDescription'        => $validated['sample_description'] ?? 'Textile Sample',
            'labSampleNo'              => $validated['lab_sample_no'] ?? $rlo->test_report_no,
            'sampleCharacterristics'   => $validated['sample_characteristics'] ?? 'Textile Fabric / Yarn',
            'dateOfPerfermanceOfTest'  => $validated['date_of_performance_of_test'] ?? date('d M Y'),
            'roOfficeCodeName'         => $validated['ro_office_code_name'] ?? 'AO000061',
            'documentType'             => $validated['document_type'] ?? 'Final NOC',
            'document'                 => $validated['document_base64'] ?? null,
            'testParameters'           => $rlo->test_parameters,
        ]];

        dispatch(new TransmitRloJob($requestId, date('Y-m-d'), $payload, 'F'));

        return response()->json([
            'status'  => 'success',
            'message' => 'RLO / NOC dispatched to SWIFT queue',
            'arn'     => $item->arn,
        ]);
    }

    /**
     * Triggered by LIMS: Push payment details to SWIFT dashboard (API 2.16).
     * Payment link is generated later when SWIFT calls API 2.17 (GST Detail API).
     */
    public function requestPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'arn'                   => 'required|string',
            'amount'                => 'required|numeric|min:0.01',
            'base_amount'           => 'nullable|numeric|min:0',
            'gst_amount'            => 'nullable|numeric|min:0',
            'region'                => 'nullable|string|max:60',
            'boe_no'                => 'nullable|string',
            'payment_purpose'       => 'nullable|string',
            'application_status'    => 'nullable|string',
            'product_description'   => 'nullable|string',
            'no_of_sample'          => 'nullable|string',
            'hsn_code'              => 'nullable|string',
            'payment_details_array' => 'nullable|array',
        ]);

        $cleanArn = trim($validated['arn']);
        $amountStr = number_format((float) $validated['amount'], 2, '.', '');
        $beItem = \App\Models\SwiftBeItem::with('header')->where('arn', $cleanArn)->first();
        $boeNo = !empty($validated['boe_no']) ? trim((string) $validated['boe_no']) : (string) ($beItem?->boe_no ?? '');
        $paymentPurpose = (string) ($validated['payment_purpose'] ?? 'For clearing the payment details from PGA');
        $applicationStatus = (string) ($validated['application_status'] ?? 'Approved for the payment of Item');

        // Extract real item description & HSN/CTH from BE raw_payload if available
        $beItemDesc = '';
        $beRawCth = '';
        $rawItems = $beItem?->header?->raw_payload['beItem'] ?? [];
        if (is_array($rawItems)) {
            foreach ($rawItems as $rawItem) {
                if ((string) ($rawItem['itemNo'] ?? '') === (string) ($beItem?->item_no ?? '')
                    && (string) ($rawItem['invoiceSrNo'] ?? '') === (string) ($beItem?->invoice_sr_no ?? '')) {
                    $beItemDesc = trim((string) (($rawItem['itemDesc1'] ?? '') . ' ' . ($rawItem['itemDesc2'] ?? '')));
                    $beRawCth = (string) ($rawItem['cth'] ?? $rawItem['cthNo'] ?? '');
                    break;
                }
            }
        }

        $hsnCode = !empty($validated['hsn_code'])
            ? (string) $validated['hsn_code']
            : (string) ($beItem?->cth_no ?: $beRawCth);
        $productDescription = !empty($validated['product_description'])
            ? (string) $validated['product_description']
            : $beItemDesc;
        $noOfSample = (string) ($validated['no_of_sample'] ?? '1');

        $paymentDetailsArray = $validated['payment_details_array'] ?? [[
            'hsnCode'            => $hsnCode,
            'productDescription' => $productDescription,
            'noOfSample'         => $noOfSample,
            'totalAmount'        => $amountStr,
        ]];

        $baseAmount = isset($validated['base_amount']) ? (float) $validated['base_amount'] : null;
        $gstAmount = isset($validated['gst_amount']) ? (float) $validated['gst_amount'] : null;
        $region = strtoupper(trim((string) ($validated['region'] ?? '')));

        SwiftPayment::updateOrCreate(
            ['arn' => $cleanArn],
            [
                'boe_no'         => $boeNo ?: null,
                'amount'         => (float) $validated['amount'],
                'base_amount'    => $baseAmount,
                'gst_amount'     => $gstAmount,
                'region'         => $region ?: null,
                'payment_status' => 'INITIATED',
            ]
        );

        try {
            $response = $this->paymentClient->pushPaymentDetails(
                $cleanArn,
                (float) $validated['amount'],
                $boeNo,
                $paymentPurpose,
                $applicationStatus,
                $paymentDetailsArray,
                $baseAmount,
                $gstAmount,
                $region
            );

            return response()->json([
                'status'         => 'success',
                'swift_response' => $response,
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json([
                'status'       => 'error',
                'swift_status' => $e->response?->status(),
                'swift_body'   => $e->response?->json() ?? $e->response?->body(),
            ], $e->response?->status() ?: 502);
        }
    }

    /**
     * Triggered by LIMS: Push uploaded GST invoice PDF to SWIFT (API 2.19 nocGstInvoiceArray).
     */
    public function sendInvoice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'arn'                        => 'required|string',
            'transaction_id'             => 'required|string',
            'document_base64'            => 'required|string',
            'boe_no'                     => 'nullable|string',
            'payment_transaction_status' => 'nullable|string',
            'invoice_no'                 => 'nullable|string',
        ]);

        $cleanArn = trim($validated['arn']);
        $payment = SwiftPayment::where('arn', $cleanArn)->first();
        $beItem = \App\Models\SwiftBeItem::where('arn', $cleanArn)->first();
        $boeNo = !empty($validated['boe_no'])
            ? trim((string) $validated['boe_no'])
            : (string) ($payment?->boe_no ?? $beItem?->boe_no ?? '');
        $paymentStatus = (string) ($validated['payment_transaction_status'] ?? 'Success');

        $stored = $this->storageService->storeBase64Document(
            $validated['document_base64'],
            'INV_' . $cleanArn,
            'fee_invoice'
        );

        SwiftInvoice::create([
            'arn'            => $cleanArn,
            'transaction_id' => $validated['transaction_id'],
            'invoice_no'     => $validated['invoice_no'] ?? null,
            'document_path'  => $stored['file_path'],
            'status'         => 'PUSHED',
            'pushed_at'      => now(),
        ]);

        try {
            $response = $this->invoiceClient->pushInvoice(
                $cleanArn,
                $validated['transaction_id'],
                $validated['document_base64'],
                $boeNo,
                $paymentStatus
            );

            return response()->json([
                'status'         => 'success',
                'swift_response' => $response,
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json([
                'status'       => 'error',
                'swift_status' => $e->response?->status(),
                'swift_body'   => $e->response?->json() ?? $e->response?->body(),
            ], $e->response?->status() ?: 502);
        }
    }

    /**
     * Triggered by LIMS UI: BE Reconciliation (API 2.3).
     */
    public function reconcileBe(Request $request, SwiftBeClient $beClient): JsonResponse
    {
        $validated = $request->validate([
            'request_id'        => 'required|string',
            'transmission_date' => 'required|date',
        ]);

        try {
            $response = $beClient->reconcileBe($validated['request_id'], $validated['transmission_date']);

            return response()->json([
                'status'         => 'success',
                'swift_response' => $response,
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json([
                'status'       => 'error',
                'swift_status' => $e->response?->status(),
                'swift_body'   => $e->response?->json() ?? $e->response?->body(),
            ], $e->response?->status() ?: 502);
        }
    }

    /**
     * Triggered by LIMS UI: Push Missing BE Numbers (API 2.4).
     */
    public function repushMissingBe(Request $request, SwiftBeClient $beClient): JsonResponse
    {
        $validated = $request->validate([
            'unique_id' => 'required|string',
            'boe_no'    => 'required|string',
            'boe_date'  => 'required|date',
            'site_id'   => 'required|string',
        ]);

        try {
            $response = $beClient->pushMissingBe(
                $validated['unique_id'],
                $validated['boe_no'],
                $validated['boe_date'],
                $validated['site_id']
            );

            return response()->json([
                'status'         => 'success',
                'swift_response' => $response,
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json([
                'status'       => 'error',
                'swift_status' => $e->response?->status(),
                'swift_body'   => $e->response?->json() ?? $e->response?->body(),
            ], $e->response?->status() ?: 502);
        }
    }

    /**
     * Triggered by LIMS UI: Document Reconciliation (API 2.6).
     */
    public function reconcileDocuments(Request $request, SwiftDocClient $docClient): JsonResponse
    {
        $validated = $request->validate([
            'request_id' => 'required|string',
            'boe_no'     => 'required|string',
            'boe_date'   => 'required|date',
            'site_id'    => 'required|string',
        ]);

        try {
            $response = $docClient->reconcileDocuments(
                $validated['request_id'],
                $validated['boe_no'],
                $validated['boe_date'],
                $validated['site_id']
            );

            return response()->json([
                'status'         => 'success',
                'swift_response' => $response,
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json([
                'status'       => 'error',
                'swift_status' => $e->response?->status(),
                'swift_body'   => $e->response?->json() ?? $e->response?->body(),
            ], $e->response?->status() ?: 502);
        }
    }

    /**
     * Triggered by LIMS UI: Push Missing Documents (API 2.7).
     */
    public function repushMissingDocuments(Request $request, SwiftDocClient $docClient): JsonResponse
    {
        $validated = $request->validate([
            'boe_no'   => 'required|string',
            'boe_date' => 'required|date',
            'site_id'  => 'required|string',
            'irns'     => 'required|array|min:1',
        ]);

        try {
            $response = $docClient->pushMissingDocuments(
                $validated['boe_no'],
                $validated['boe_date'],
                $validated['site_id'],
                $validated['irns']
            );

            return response()->json([
                'status'         => 'success',
                'swift_response' => $response,
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json([
                'status'       => 'error',
                'swift_status' => $e->response?->status(),
                'swift_body'   => $e->response?->json() ?? $e->response?->body(),
            ], $e->response?->status() ?: 502);
        }
    }

    /**
     * Triggered by LIMS UI: Pull Payment Transaction Details (API 2.20).
     */
    public function pullPaymentDetails(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'arn' => 'required|string',
        ]);

        try {
            $response = $this->paymentClient->pullTransactionDetails($validated['arn']);

            return response()->json([
                'status'         => 'success',
                'swift_response' => $response,
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json([
                'status'       => 'error',
                'swift_status' => $e->response?->status(),
                'swift_body'   => $e->response?->json() ?? $e->response?->body(),
            ], $e->response?->status() ?: 502);
        }
    }

    /**
     * Stream a stored supporting document PDF (received via API 2.5 / 2.7) to LIMS UI.
     */
    public function downloadSupportingDoc(int $id)
    {
        $doc = \App\Models\SwiftSupportingDoc::findOrFail($id);
        $disk = config('swift.documents.disk', 'local');

        if (!\Illuminate\Support\Facades\Storage::disk($disk)->exists($doc->file_path)) {
            return response()->json(['status' => 'error', 'message' => 'Document file not found on disk.'], 404);
        }

        $safeName = preg_replace('/[^A-Za-z0-9_\-.]/', '_', $doc->doc_name ?: $doc->irn_num) . '.pdf';

        $content = \Illuminate\Support\Facades\Storage::disk($disk)->get($doc->file_path);

        return response($content, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $safeName . '"',
        ]);
    }
}
