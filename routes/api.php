<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Swift\BeIngestionController;
use App\Http\Controllers\Swift\DocumentIngestionController;
use App\Http\Controllers\Swift\ArnAuditController;
use App\Http\Controllers\Swift\QueryReplyController;
use App\Http\Controllers\Swift\RloAuditController;
use App\Http\Controllers\Swift\PaymentCallbackController;
use App\Http\Controllers\Swift\PaymentLedgerController;
use App\Http\Controllers\Swift\InvoiceAuditController;
use App\Http\Controllers\Internal\InternalLimsController;

/*
|--------------------------------------------------------------------------
| SWIFT / ICEGATE Inbound PGA Webhook Routes
|--------------------------------------------------------------------------
| Protected by Bearer Token validation, Client ID header check & Audit Logging.
*/
Route::prefix('v1/pga')->middleware(['swift.auth', 'swift.client', 'swift.audit'])->group(function () {

    // API 2.2: Push License BE details
    Route::post('/be-push', [BeIngestionController::class, 'ingestBe']);

    // API 2.5: Document Push API
    Route::post('/document-push', [DocumentIngestionController::class, 'ingestDocuments']);

    // API 2.9: ARN Reconciliation API
    Route::post('/arn-reconcile', [ArnAuditController::class, 'reconcileArn']);

    // API 2.10: ARN Re-Push Request API
    Route::post('/arn-repush', [ArnAuditController::class, 'repushArn']);

    // API 2.12: Query Reply push API
    Route::post('/query-reply', [QueryReplyController::class, 'ingestQueryReply']);

    // API 2.14: RLO reconciliation API
    Route::post('/rlo-reconcile', [RloAuditController::class, 'reconcileRlo']);

    // API 2.15: RLO re-push API
    Route::post('/rlo-repush', [RloAuditController::class, 'repushRlo']);

    // API 2.17: GST Detail API (SWIFT -> PGA)
    Route::post('/payment-gst-details', [PaymentCallbackController::class, 'handleGstDetails']);

    // API 2.18: Payment Verification API (SWIFT -> PGA) & Legacy Callback
    Route::post('/payment-verify', [PaymentCallbackController::class, 'verifyPayment']);
    Route::post('/payment-callback', [PaymentCallbackController::class, 'handleCallback']);

    // PayGov (NDML SurePay) Transaction Details Push (SWIFT -> PGA)
    Route::post('/paygov-transaction', [PaymentCallbackController::class, 'handlePayGovTransaction']);

    // API 2.21: Payment transaction ledger (EOD)
    Route::post('/payment-ledger', [PaymentLedgerController::class, 'ingestLedger']);

    // API 2.23: Invoice Reconciliation API
    Route::post('/invoice-reconcile', [InvoiceAuditController::class, 'reconcileInvoice']);

    // API 2.24: Invoice Repush request API
    Route::post('/invoice-repush', [InvoiceAuditController::class, 'repushInvoice']);
});

/*
|--------------------------------------------------------------------------
| Internal LIMS Communication Routes
|--------------------------------------------------------------------------
| Invoked by the internal Textiles Committee LIMS application.
*/
Route::prefix('v1/internal')->group(function () {
    Route::post('/arn/generate-and-push', [InternalLimsController::class, 'generateAndPushArn']);
    Route::post('/query/raise', [InternalLimsController::class, 'raiseQuery']);
    Route::post('/rlo/release-noc', [InternalLimsController::class, 'releaseNoc']);
    Route::post('/payment/request', [InternalLimsController::class, 'requestPayment']);
    Route::post('/payment/pull', [InternalLimsController::class, 'pullPaymentDetails']);
    Route::post('/invoice/send', [InternalLimsController::class, 'sendInvoice']);
    Route::post('/be/reconcile', [InternalLimsController::class, 'reconcileBe']);
    Route::post('/be/repush-missing', [InternalLimsController::class, 'repushMissingBe']);
    Route::post('/doc/reconcile', [InternalLimsController::class, 'reconcileDocuments']);
    Route::post('/doc/repush-missing', [InternalLimsController::class, 'repushMissingDocuments']);
    Route::get('/doc/download/{id}', [InternalLimsController::class, 'downloadSupportingDoc']);
});

/*
|--------------------------------------------------------------------------
| Microservice Health Probe
|--------------------------------------------------------------------------
*/
Route::get('/health', function () {
    return response()->json([
        'status'    => 'UP',
        'service'   => 'SWIFT-LIMS Integration Microservice',
        'version'   => '1.0.3-CBIC-TC',
        'timestamp' => now()->toIso8601String(),
    ]);
});
