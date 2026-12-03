# Single Window Interface for Facilitating Trade (SWIFT) <-> LIMS Integration Microservice

An enterprise-grade, asynchronous middleware microservice built for the **Textiles Committee (TC)** and Participating Government Agencies (PGAs) under the **CBIC / ICEGATE SWIFT** Single Window trade facilitation initiative (BRD Version 1.03).

This microservice acts as an intelligent, resilient middleman between Customs **SWIFT** and internal **Laboratory Information Management Systems (LIMS)** to streamline Bill of Entry (BE) NOC processing, Application Reference Number (ARN) lifecycle, clarification queries, sample testing certificates (RLO / Test Reports), and payment settlements.

---

## 1. Tech Stack (100% Aligned with LIMS)

- **Language & Runtime**: PHP 8.3+ (ZTS Visual C++ 2019 x64 / WAMP)
- **Framework**: Laravel 12 (`laravel/framework: ^12.0`)
- **Database**: MySQL 8.x / MariaDB (Supports dual connection: `swift_middleware` and `lims`)
- **Queue Engine**: Laravel Queue (`queue:work` database/Redis driver)
- **HTTP Client**: Guzzle / Laravel Http Client with Bearer token auto-caching and exponential retry
- **Document Offloader**: Streaming base64 decoder with SHA-256 integrity validation and disk offload
- **Scheduler**: Laravel Console Scheduler for automated nightly reconciliation crons

---

## 2. Master API Implementation Matrix (BRD v1.03)

| API # | API Name | Server / Host | Client / Caller | Route / Method | Implementation Class |
|---|---|---|---|---|---|
| **2.1** | Token Generation | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftTokenService` (Auto-cached for 3300s) |
| **2.2** | License BE Details Push | Middleware (PGA) | SWIFT | `POST /api/v1/pga/be-push` | `App\Http\Controllers\Swift\BeIngestionController` |
| **2.3** | BE Reconciliation | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftBeClient::reconcileBe` |
| **2.4** | Push Missing BE Numbers | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftBeClient::pushMissingBe` |
| **2.5** | Document Push | Middleware (PGA) | SWIFT | `POST /api/v1/pga/document-push` | `App\Http\Controllers\Swift\DocumentIngestionController` |
| **2.6** | Document Reconciliation | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftDocClient::reconcileDocuments` |
| **2.7** | Push Missing Documents | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftDocClient::pushMissingDocuments` |
| **2.8** | ARN Push | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftArnClient::pushArns` |
| **2.9** | ARN Reconciliation | Middleware (PGA) | SWIFT | `POST /api/v1/pga/arn-reconcile` | `App\Http\Controllers\Swift\ArnAuditController::reconcileArn` |
| **2.10** | ARN Re-Push Request | Middleware (PGA) | SWIFT | `POST /api/v1/pga/arn-repush` | `App\Http\Controllers\Swift\ArnAuditController::repushArn` |
| **2.11** | Query Push | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftQueryClient::pushQueries` |
| **2.12** | Query Reply Push | Middleware (PGA) | SWIFT | `POST /api/v1/pga/query-reply` | `App\Http\Controllers\Swift\QueryReplyController` |
| **2.13** | Release Order (RLO/NOC) | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftRloClient::pushReleaseOrder` |
| **2.14** | RLO Reconciliation | Middleware (PGA) | SWIFT | `POST /api/v1/pga/rlo-reconcile` | `App\Http\Controllers\Swift\RloAuditController::reconcileRlo` |
| **2.15** | RLO Re-Push Request | Middleware (PGA) | SWIFT | `POST /api/v1/pga/rlo-repush` | `App\Http\Controllers\Swift\RloAuditController::repushRlo` |
| **2.17** | Payment Details Push | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftPaymentClient::pushPaymentDetails` |
| **2.18** | Payment Callback | Middleware (PGA) | PayU/SWIFT | `POST /api/v1/pga/payment-callback` | `App\Http\Controllers\Swift\PaymentCallbackController` |
| **2.19** | Double Verification | Aggregator | Middleware | Outbound POST | `App\Services\Swift\SwiftPaymentClient::doubleVerifyPayment` |
| **2.20** | Pull Transaction Details | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftPaymentClient::pullTransabbctionDetails` |
| **2.21** | Payment Ledger (EOD) | Middleware (PGA) | SWIFT | `POST /api/v1/pga/payment-ledger` | `App\Http\Controllers\Swift\PaymentLedgerController` |
| **2.22** | Invoice Push | SWIFT | Middleware | Outbound POST | `App\Services\Swift\SwiftInvoiceClient::pushInvoice` |
| **2.23** | Invoice Reconciliation | Middleware (PGA) | SWIbFT | `POST /api/v1/pga/invoice-reconcile`| `App\Http\Controllers\Swift\InvoiceAuditController::reconcileInvoice` |
| **2.24** | Invoice Re-Push Request | Middleware (PGA) | SWIFT | `POST /api/v1/pga/invoice-repush` | `App\Http\Controllers\Swift\InvoiceAuditController::repushInvoice` |

---

## 3. Internal Endpoints for LIMS Integration

The microservice provides an internal REST interface for your core LIMS application (`A:\wamp64\www\lims`):

- `POST /api/v1/internal/arn/generate-and-push`: Called by LIMS when a sample is registered to generate ARN and push to SWIFT.
- `POST /api/v1/internal/query/raise`: Called when a lab officer raises a clarification query.
- `POST /api/v1/internal/rlo/release-noc`: Called when test results are finalized and officer issues NOC test report.
- `POST /api/v1/internal/payment/request`: Called when sample testing fee is calculated.
- `POST /api/v1/internal/invoice/send`: Called to push the testing fee invoice PDF to SWIFT.

---

## 4. Directory Structure

```text
swift-lims-microservice/
├── app/
│   ├── Console/Commands/
│   │   ├── ReconcileBeCommand.php           # Nightly cron: Reconciles BEs with SWIFT
│   │   └── ReconcileDocsCommand.php         # Nightly cron: Reconciles missing IRN docs
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Swift/                      # Inbound controllers for SWIFT webhooks
│   │   │   │   ├── ArnAuditController.php
│   │   │   │   ├── BeIngestionController.php
│   │   │   │   ├── DocumentIngestionController.php
│   │   │   │   ├── InvoiceAuditController.php
│   │   │   │   ├── PaymentCallbackController.php
│   │   │   │   ├── PaymentLedgerController.php
│   │   │   │   ├── QueryReplyController.php
│   │   │   │   └── RloAuditController.php
│   │   │   └── Internal/
│   │   │       └── InternalLimsController.php # Called by LIMS application
│   │   └── Middleware/
│   │       ├── AuditLogMiddleware.php      # Logs all communications for audit trail
│   │       ├── ValidateSwiftBearerToken.php # Enforces inbound Bearer token
│   │       └── VerifySwiftClientId.php     # Enforces mandatory Client ID header
│   ├── Jobs/
│   │   ├── ProcessBeIngestionJob.php       # Async parsing and ARN generation
│   │   ├── ProcessDocumentIngestionJob.php # Async base64 decoding & disk offload
│   │   ├── TransmitArnJob.php              # Outbound queue for ARN push with retries
│   │   ├── TransmitRloJob.php              # Outbound queue for NOC/RLO push
│   │   └── VerifyPendingPaymentJob.php     # Fallback double verification
│   ├── Models/
│   │   ├── SwiftAuditLog.php
│   │   ├── SwiftBeHeader.php
│   │   ├── SwiftBeItem.php
│   │   ├── SwiftInvoice.php
│   │   ├── SwiftPayment.php
│   │   ├── SwiftQuery.php
│   │   ├── SwiftQueryReply.php
│   │   ├── SwiftReconciliationLog.php
│   │   ├── SwiftReleaseOrder.php
│   │   └── SwiftSupportingDoc.php
│   └── Services/
│       ├── Lims/
│       │   └── LimsIntegrationService.php  # Direct LIMS DB sync or HTTP webhooks
│       ├── Storage/
│       │   └── DocumentOffloadService.php  # Offloads large base64 PDFs to disk
│       └── Swift/
│           ├── BaseSwiftClient.php         # Handles auth headers, mTLS & retry logic
│           ├── SwiftArnClient.php
│           ├── SwiftBeClient.php
│           ├── SwiftDocClient.php
│           ├── SwiftInvoiceClient.php
│           ├── SwiftPaymentClient.php
│           ├── SwiftQueryClient.php
│           ├── SwiftRloClient.php
│           └── SwiftTokenService.php
├── config/
│   ├── database.php                        # Configured for MySQL and LIMS DB
│   └── swift.php                           # Master SWIFT endpoints and credentials
├── database/
│   └── migrations/
│       └── 2026_03_01_000001_create_swift_integration_tables.php
├── routes/
│   ├── api.php                             # All 21 API routes
│   ├── console.php                         # Daily reconciliation schedules
│   └── web.php
└── tests/
    └── Feature/
        └── SwiftEndpointsTest.php          # Automated PHPUnit tests
```

---

## 5. Setup & Running Instructions

### 5.1 Environment Configuration
In `.env`:
```ini
# Database for Microservice
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=swift_middleware
DB_USERNAME=root
DB_PASSWORD=

# LIMS Database (Optional direct connection to A:\wamp64\www\lims MySQL)
LIMS_DB_CONNECTION=mysql_lims
LIMS_DB_DATABASE=lims

# When SWIFT sandbox credentials are provided by CBIC, update these:
SWIFT_OUTBOUND_CLIENT_ID=YOUR_PGA_CLIENT_ID
SWIFT_OUTBOUND_USERNAME=YOUR_SWIFT_USERNAME
SWIFT_OUTBOUND_PASSWORD=YOUR_SWIFT_PASSWORD
SWIFT_TOKEN_URL=https://<sandbox_url>/swift/oauth/token
SWIFT_ARN_PUSH_URL=https://<sandbox_url>/swift/arn/push
SWIFT_RLO_PUSH_URL=https://<sandbox_url>/swift/rlo/push
```

### 5.2 Run Migrations
```bash
php artisan migrate
```

### 5.3 Run Background Queue Worker
```bash
php artisan queue:work --tries=3 --timeout=90
```

### 5.4 Run Scheduled Reconciliations
```bash
php artisan schedule:work
```

### 5.5 Run Automated Test Suite
```bash
php vendor/bin/phpunit
```
All 6 tests (14 assertions) verify health, bearer auth, client ID validation, BE push dispatching, Document offload, and payment callbacks.
