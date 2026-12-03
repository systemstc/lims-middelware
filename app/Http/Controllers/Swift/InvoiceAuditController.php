<?php

namespace App\Http\Controllers\Swift;

use App\Http\Controllers\Controller;
use App\Models\SwiftInvoice;
use App\Services\Swift\SwiftInvoiceClient;
use App\Services\Storage\DocumentOffloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class InvoiceAuditController extends Controller
{
    protected SwiftInvoiceClient $invoiceClient;
    protected DocumentOffloadService $storageService;

    public function __construct(SwiftInvoiceClient $invoiceClient, DocumentOffloadService $storageService)
    {
        $this->invoiceClient = $invoiceClient;
        $this->storageService = $storageService;
    }

    /**
     * API 2.23: Invoice Reconciliation API
     * SWIFT calls PGA seeking invoice document against a request ID.
     */
    public function reconcileInvoice(Request $request): JsonResponse
    {
        $requestId = $request->input('requestId') ?? $request->input('Request ID');

        Log::info("API 2.23 - Inbound Invoice Recon from SWIFT for Request: {$requestId}");

        $invoices = SwiftInvoice::all();

        return response()->json([
            'count'       => $invoices->count(),
            'invoiceList' => $invoices->map(fn($inv) => [
                'arn'           => $inv->arn,
                'transactionId' => $inv->transaction_id,
                'invoiceNo'     => $inv->invoice_no,
            ]),
        ], 200);
    }

    /**
     * API 2.24: Invoice Repush request API
     * SWIFT calls PGA providing delta invoice document for which PGA has to repush via API 2.22.
     */
    public function repushInvoice(Request $request): JsonResponse
    {
        $docId = $request->input('Document ID/ Transaction ID') ?? $request->input('transactionId');

        Log::info("API 2.24 - Inbound Invoice Re-push Request for Txn ID: {$docId}");

        $invoice = SwiftInvoice::where('transaction_id', $docId)->first();

        if ($invoice && $invoice->document_path) {
            $base64 = $this->storageService->getDocumentAsBase64($invoice->document_path);
            if ($base64) {
                $this->invoiceClient->pushInvoice($invoice->arn, $invoice->transaction_id, $base64);
            }
        }

        return response()->json([
            'count'         => 1,
            'statusMessage' => 'Success',
            'transactionId' => $docId,
        ], 200);
    }
}
