<?php

return [
    /*
    |--------------------------------------------------------------------------
    | SWIFT Participating Government Agency (PGA) Configuration
    |--------------------------------------------------------------------------
    */
    'pga_code' => env('SWIFT_PGA_CODE', 'TXCOM'), // TXCOM = Textiles Committee in ICEGATE
    'default_site_id' => env('SWIFT_DEFAULT_SITE_ID', 'INMAA1'),

    /*
    |--------------------------------------------------------------------------
    | Inbound Security (SWIFT -> Middleware)
    |--------------------------------------------------------------------------
    | Mandatory validation for requests sent by ICEGATE/SWIFT to our endpoints.
    */
    'inbound' => [
        'bearer_token' => env('SWIFT_INBOUND_BEARER_TOKEN', 'swift_pga_secure_inbound_token_2026'),
        'client_id'    => env('SWIFT_INBOUND_CLIENT_ID', 'TXCOM'),
        'ip_whitelist' => array_filter(explode(',', env('SWIFT_INBOUND_IP_WHITELIST', ''))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound Authentication & Credentials (Middleware -> SWIFT)
    |--------------------------------------------------------------------------
    */
    'outbound' => [
        'client_id'         => env('SWIFT_OUTBOUND_CLIENT_ID', '752721e-123b-1726-sbv5-244n8c8991b'),
        'filing_client_id'  => env('SWIFT_FILING_CLIENT_ID', 'TXCOM'),
        'username'          => env('SWIFT_OUTBOUND_USERNAME', 'tc_user'),
        'password'          => env('SWIFT_OUTBOUND_PASSWORD', 'LQ1xKg3gI!'),
        'basic_auth'        => env('SWIFT_OUTBOUND_BASIC_AUTH', 'Basic MHg5cmdmNmZoVHg2bWR0S2hIQ1BuT3RxMWE0YTpHbkh4RFFweWdoY0U2cGZTTG1JQTVZTFZRT2th'),
        'filing_basic_auth' => env('SWIFT_FILING_BASIC_AUTH', 'Basic VWxhYWpjczREU3FfbWVKRmdSYnlIdVNOQ2NVYTo3TGVsMWNwdGEzYjM5MUlGYkJ6cVV4YTh1U2dh'),
        'timeout'    => (int) env('SWIFT_HTTP_TIMEOUT', 30),
        'retry'      => [
            'times' => (int) env('SWIFT_HTTP_RETRY_TIMES', 3),
            'sleep' => (int) env('SWIFT_HTTP_RETRY_SLEEP_MS', 1000),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SWIFT API Endpoints (ICEGATE WSO2 UAT & Production Routes)
    |--------------------------------------------------------------------------
    */
    'endpoints' => [
        // 2.1 Token Generation API (WSO2 OAuth2 Password Grant)
        'token'               => env('SWIFT_TOKEN_URL', 'https://apiwso2uat.icegate.gov.in/token'),

        // 2.3 BE Reconciliation API
        'be_reconcile'        => env('SWIFT_BE_RECON_URL', 'https://apiwso2uat.icegate.gov.in/filing/v1.0/fetchBeRecon'),

        // 2.4 To push missing BE Numbers API
        'be_repush_missing'   => env('SWIFT_BE_RE_PUSH_URL', 'https://apiwso2uat.icegate.gov.in/filing/v1.0/beRepushJsonToPga'),

        // 2.6 Document Reconciliation API
        'doc_reconcile'       => env('SWIFT_DOC_RECON_URL', 'https://apiwso2uat.icegate.gov.in/filing/v1.0/suppdocs-reconciliaton'),

        // 2.7 To push missing Documents API
        'doc_repush_missing'  => env('SWIFT_DOC_RE_PUSH_URL', 'https://apiwso2uat.icegate.gov.in/filing/v1.0/suppdocs-repush'),

        // 2.8 ARN Push API
        'arn_push'            => env('SWIFT_ARN_PUSH_URL', 'https://apiwso2uat.icegate.gov.in/swift/v1.0/be-arn-request'),

        // 2.11 Query push API (nocSaveQuery)
        'query_push'          => env('SWIFT_QUERY_PUSH_URL', 'https://apiwso2uat.icegate.gov.in/swift/v1.0/nocSaveQuery'),

        // 2.13 To push the Release Order (RLO / Test Report / NOC)
        'rlo_push'            => env('SWIFT_RLO_PUSH_URL', 'https://apiwso2uat.icegate.gov.in/filing/v1.0/releaseOrderTextilePush'),

        // 2.17 Payment Details Push
        'payment_details'     => env('SWIFT_PAYMENT_DETAILS_URL', 'https://apiwso2uat.icegate.gov.in/swift/v1.0/nocPaymentDetails'),

        // 2.19 Re-verification API / Double verification API (PayU/Aggregator)
        'payment_double_verify'=> env('SWIFT_PAYMENT_DOUBLE_VERIFY_URL', 'https://apiwso2uat.icegate.gov.in/swift/v1.0/paymentDoubleVerify'),

        // 2.20 To pull transaction details
        'payment_pull'        => env('SWIFT_PAYMENT_PULL_URL', 'https://apiwso2uat.icegate.gov.in/swift/v1.0/paymentDetailsPull'),

        // 2.22 Invoice Push API
        'invoice_push'        => env('SWIFT_INVOICE_PUSH_URL', 'https://apiwso2uat.icegate.gov.in/swift/v1.0/nocGstInvoiceArray'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Document Offload Settings
    |--------------------------------------------------------------------------
    */
    'documents' => [
        'disk' => env('SWIFT_DOCUMENTS_DISK', 'local'),
        'path' => env('SWIFT_DOCUMENTS_PATH', 'swift_docs'),
        'max_docs_per_transaction' => 20,
    ],
];
