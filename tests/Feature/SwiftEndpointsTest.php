<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\SwiftBeHeader;
use App\Models\SwiftBeItem;
use App\Models\SwiftPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use App\Jobs\ProcessBeIngestionJob;
use App\Jobs\ProcessDocumentIngestionJob;

class SwiftEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected string $validBearer = 'swift_pga_secure_inbound_token_2026';
    protected string $validClientId = 'ICEGATE_CBIC_SWIFT_TC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->validBearer = config('swift.inbound.bearer_token', 'swift_pga_secure_inbound_token_2026');
        $this->validClientId = config('swift.inbound.client_id', 'ICEGATE_CBIC_SWIFT_TC');
    }

    /**
     * Test health check endpoint without authentication.
     */
    public function test_health_check_returns_200(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertStatus(200)
            ->assertJson([
                'status'  => 'UP',
                'service' => 'SWIFT-LIMS Integration Microservice',
            ]);
    }

    /**
     * Test inbound endpoint rejects requests without Bearer token.
     */
    public function test_inbound_endpoint_rejects_missing_bearer_token(): void
    {
        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'test_123',
            'beDetails' => [],
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'error' => 'invalid_grant',
            ]);
    }

    /**
     * Test inbound endpoint rejects requests with invalid Client ID.
     */
    public function test_inbound_endpoint_rejects_missing_client_id(): void
    {
        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'test_123',
            'beDetails' => [],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
        ]);

        $response->assertStatus(412); // Precondition failed
    }

    /**
     * Test API 2.2: BE Ingestion Endpoint queues processing job.
     */
    public function test_be_push_endpoint_accepts_valid_payload_and_dispatches_job(): void
    {
        Queue::fake();

        $payload = [
            'requestId' => 'Be_202501240001',
            'beCount'   => 1,
            'beDetails' => [
                'boeNo'      => '2334453',
                'boeDate'    => '2025-01-20',
                'siteId'     => 'INMAA1',
                'uniqueId'   => '626739239223chswi01',
                'items'      => [
                    [
                        'itemNo'      => 1,
                        'invoiceSrNo' => '1',
                        'cthNo'       => '78121303',
                    ]
                ]
            ],
        ];

        $response = $this->postJson('/api/v1/pga/be-push', $payload, [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)
            ->assertExactJson([
                'statusCode'        => '200',
                'message'           => 'Data updated successfully.',
                'requestId'         => 'Be_202501240001',
                'numberOfBeRecords' => 1,
                'successBOE'        => '2334453',
                'failureBOE'        => '',
            ]);

        $this->assertSame('200', $response->json('statusCode'));
        Queue::assertPushed(\App\Jobs\TransmitArnJob::class);
    }

    /**
     * Test API 2.5: Document Push endpoint accepts payload and queues job.
     */
    public function test_document_push_endpoint_queues_job(): void
    {
        Queue::fake();

        $payload = [
            'requestId'  => 'suppDoc_20241218172719',
            'allSuppDoc' => [
                [
                    'boeNo'     => '4746829',
                    'boeDate'   => '2023-02-22',
                    'irnNum'    => '2024121700000001',
                    'documents' => base64_encode('Sample Document PDF content'),
                    'cusSite'   => 'INDER6',
                    'docType'   => '929G30',
                    'docName'   => 'GatePass OOC Copy BE',
                ]
            ],
        ];

        $response = $this->postJson('/api/v1/pga/document-push', $payload, [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'statusCode' => '1',
            ]);

        Queue::assertPushed(ProcessDocumentIngestionJob::class);
    }

    /**
     * Test API 2.18: Payment Callback endpoint records transaction.
     */
    public function test_payment_callback_records_payment(): void
    {
        $payload = [
            'ARN'                      => 'TC2025INMAA12334453I001V1',
            'Payment Transaction ID'   => 'TXN_987654321',
            'Payment Reference Number' => 'PAYREF_123',
            'Bank Reference Number'    => 'BANK_456',
            'Bank Code'                => 'HDFC',
            'Payment Amount'           => 1500.00,
            'Payment Type'             => 'ONLINE',
            'Payment Category'         => 'TEST_FEE',
            'Currency Code'            => 'INR',
            'Payment Status'           => 'SUCCESS',
            'Payment Date Time'        => now()->toIso8601String(),
        ];

        $response = $this->postJson('/api/v1/pga/payment-callback', $payload, [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'arn'           => 'TC2025INMAA12334453I001V1',
                'transactionId' => 'TXN_987654321',
            ]);

        $this->assertDatabaseHas('swift_payments', [
            'arn'            => 'TC2025INMAA12334453I001V1',
            'transaction_id' => 'TXN_987654321',
            'payment_status' => 'SUCCESS',
        ]);
    }

    /**
     * Test API 2.2: Missing requestId returns 412.
     */
    public function test_be_push_rejects_missing_request_id(): void
    {
        $response = $this->postJson('/api/v1/pga/be-push', [
            'beDetails' => [],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(412)
            ->assertJson([
                'statusCode' => '412',
            ]);
    }

    /**
     * Test API 2.9: ARN reconciliation filters by transmissionDate and boeNo and protects unrelated records.
     */
    public function test_arn_reconcile_filters_by_date_and_protects_unrelated_records(): void
    {
        $header1 = SwiftBeHeader::create([
            'request_id' => 'req_1',
            'unique_id'  => 'UNQ_2026326',
            'boe_no'     => '2026326',
            'boe_date'   => '2026-12-03',
            'site_id'    => 'INDEL4',
            'be_count'   => 1,
            'status'     => 'PROCESSED',
        ]);

        SwiftBeItem::create([
            'be_header_id'  => $header1->id,
            'boe_no'        => '2026326',
            'boe_date'      => '2026-12-03',
            'site_id'       => 'INDEL4',
            'invoice_sr_no' => '1',
            'item_no'       => 1,
            'cth_no'        => '09041110',
            'arn'           => 'TC2026INDEL42026326I001V1',
            'arn_flag'      => 'F',
            'status'        => 'ARN_PUSHED',
            'arn_pushed_at' => '2026-12-10 11:04:03',
        ]);

        $header2 = SwiftBeHeader::create([
            'request_id' => 'req_2',
            'unique_id'  => 'UNQ_9999999',
            'boe_no'     => '9999999',
            'boe_date'   => '2026-12-01',
            'site_id'    => 'INMAA1',
            'be_count'   => 1,
            'status'     => 'PROCESSED',
        ]);

        SwiftBeItem::create([
            'be_header_id'  => $header2->id,
            'boe_no'        => '9999999',
            'boe_date'      => '2026-12-01',
            'site_id'       => 'INMAA1',
            'invoice_sr_no' => '1',
            'item_no'       => 1,
            'cth_no'        => '52081190',
            'arn'           => 'TC2026INMAA19999999I001V1',
            'arn_flag'      => 'F',
            'status'        => 'ARN_PUSHED',
            'arn_pushed_at' => '2026-12-01 10:00:00',
        ]);

        $response = $this->postJson('/api/v1/pga/arn-reconcile', [
            'requestId'        => 'RECON_001',
            'transmissionDate' => '2026-12-10',
            'boeNo'            => '2026326',
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'requestId'    => 'RECON_001',
                'payloadCount' => '1',
                'flag'         => 'R',
            ])
            ->assertJsonFragment(['arn' => 'TC2026INDEL42026326I001V1'])
            ->assertJsonMissing(['arn' => 'TC2026INMAA19999999I001V1']);
    }

    /**
     * Test API 2.9: Empty result when no filter criteria or no matching records.
     */
    public function test_arn_reconcile_returns_empty_when_no_filter_or_no_match(): void
    {
        $response = $this->postJson('/api/v1/pga/arn-reconcile', [
            'requestId' => 'RECON_EMPTY',
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'requestId'        => 'RECON_EMPTY',
                'payloadCount'     => '0',
                'arnRequestBeItem' => [],
            ]);
    }

    /**
     * Test API 2.10: Valid re-push request, duplicate protection, invalid payload, and unknown ARN.
     */
    public function test_arn_repush_validation_duplicate_and_unknown_arn(): void
    {
        Queue::fake();

        $header = SwiftBeHeader::create([
            'request_id' => 'req_repush',
            'unique_id'  => 'UNQ_2026326',
            'boe_no'     => '2026326',
            'boe_date'   => '2026-12-03',
            'site_id'    => 'INDEL4',
            'be_count'   => 1,
            'status'     => 'PROCESSED',
        ]);

        SwiftBeItem::create([
            'be_header_id'  => $header->id,
            'boe_no'        => '2026326',
            'boe_date'      => '2026-12-03',
            'site_id'       => 'INDEL4',
            'invoice_sr_no' => '1',
            'item_no'       => 1,
            'cth_no'        => '09041110',
            'arn'           => 'TC2026INDEL42026326I001V1',
            'arn_flag'      => 'F',
            'status'        => 'ARN_PUSHED',
        ]);

        // 1. Invalid payload
        $this->postJson('/api/v1/pga/arn-repush', [
            'requestId' => 'REPUSH_BAD',
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ])->assertStatus(422);

        // 2. Unknown ARN
        $this->postJson('/api/v1/pga/arn-repush', [
            'requestId'        => 'REPUSH_UNKNOWN',
            'arnRequestBeItem' => [['arn' => 'UNKNOWN_ARN_999']],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ])->assertStatus(404);

        // 3. Valid re-push
        $this->postJson('/api/v1/pga/arn-repush', [
            'requestId'        => 'REPUSH_OK_001',
            'arnRequestBeItem' => [['arn' => 'TC2026INDEL42026326I001V1']],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ])->assertStatus(200)->assertJson(['statusCode' => '1']);

        Queue::assertPushed(\App\Jobs\TransmitArnJob::class, 1);

        // 4. Duplicate requestId does not dispatch a second job
        $this->postJson('/api/v1/pga/arn-repush', [
            'requestId'        => 'REPUSH_OK_001',
            'arnRequestBeItem' => [['arn' => 'TC2026INDEL42026326I001V1']],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ])->assertStatus(200);

        Queue::assertPushed(\App\Jobs\TransmitArnJob::class, 1);
    }

    /**
     * Test API 2.8: TransmitArnJob handles HTTP 200 success, HTTP 200 business rejection, and HTTP 500 failure.
     */
    public function test_transmit_arn_job_handles_success_business_rejection_and_http_error(): void
    {
        $header = SwiftBeHeader::create([
            'request_id' => 'req_job',
            'unique_id'  => 'UNQ_JOB',
            'boe_no'     => '2026326',
            'boe_date'   => '2026-12-03',
            'site_id'    => 'INDEL4',
            'be_count'   => 1,
            'status'     => 'PROCESSED',
        ]);

        $item = SwiftBeItem::create([
            'be_header_id'  => $header->id,
            'boe_no'        => '2026326',
            'boe_date'      => '2026-12-03',
            'site_id'       => 'INDEL4',
            'invoice_sr_no' => '1',
            'item_no'       => 1,
            'cth_no'        => '09041110',
            'arn'           => 'TC2026INDEL42026326I001V1',
            'arn_flag'      => 'F',
            'status'        => 'ARN_GENERATED',
        ]);

        $arnItems = [[
            'arn'       => $item->arn,
            'uniqueId'  => 'UNQ_JOB',
            'boeNo'     => '2026326',
            'boeDate'   => '2026-12-03',
            'invoiceNo' => '1',
            'itemNo'    => 1,
            'siteId'    => 'INDEL4',
            'cthNo'     => '09041110',
        ]];

        // 1. Business-level rejection despite HTTP 200, 2. HTTP 500 failure, 3. HTTP 200 acceptance
        \Illuminate\Support\Facades\Http::fake([
            '*/token' => \Illuminate\Support\Facades\Http::response(['access_token' => 'fake_tok'], 200),
            '*/be-arn-request' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['statusCode' => 0, 'statusMessage' => 'Invalid ARN'], 200)
                ->push('Server Error', 500)
                ->push(['statusCode' => 1, 'statusMessage' => 'Success'], 200),
        ]);

        $job = new \App\Jobs\TransmitArnJob('REQ_REJECT', '2026-12-10', $arnItems, 'R');
        try {
            $job->handle(app(\App\Services\Swift\SwiftArnClient::class));
            $this->fail('Expected exception on business-level rejection');
        } catch (\Exception $e) {
            $this->assertStringContainsString('rejected', $e->getMessage());
        }
        $this->assertEquals('ARN_GENERATED', $item->fresh()->status);

        $job2 = new \App\Jobs\TransmitArnJob('REQ_500', '2026-12-10', $arnItems, 'R');
        try {
            $job2->handle(app(\App\Services\Swift\SwiftArnClient::class));
            $this->fail('Expected exception on HTTP 500');
        } catch (\Exception $e) {
            $this->assertStringContainsString('500', $e->getMessage());
        }
        $this->assertEquals('ARN_GENERATED', $item->fresh()->status);

        $job3 = new \App\Jobs\TransmitArnJob('REQ_OK', '2026-12-10', $arnItems, 'R');
        $job3->handle(app(\App\Services\Swift\SwiftArnClient::class));
        $this->assertEquals('ARN_PUSHED', $item->fresh()->status);
    }

    /**
     * Test API 2.2: Missing or invalid beDetails returns 422.
     */
    public function test_be_push_rejects_invalid_or_missing_be_details(): void
    {
        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_INVALID_BE',
            'beDetails' => [],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'statusCode' => '422',
                'requestId'  => 'REQ_INVALID_BE',
            ]);
    }

    /**
     * Test API 2.2: Partial success reports truthful successBOE and failureBOE.
     */
    public function test_be_push_partial_success_reports_truthful_success_and_failure_boe(): void
    {
        Queue::fake();

        $this->partialMock(\App\Services\Lims\LimsIntegrationService::class, function ($mock) {
            $mock->shouldReceive('syncBeToLims')
                ->twice()
                ->andReturnUsing(function ($header) {
                    if ($header->boe_no === 'BOE_FAIL_102') {
                        throw new \RuntimeException('Simulated LIMS sync failure');
                    }
                });
        });

        $payload = [
            'requestId' => 'REQ_PARTIAL_01',
            'beCount'   => 2,
            'beDetails' => [
                [
                    'boeNo'    => 'BOE_OK_101',
                    'boeDate'  => '2026-12-10',
                    'siteId'   => 'INDEL4',
                    'uniqueId' => 'UNQ_OK_101',
                    'items'    => [
                        [
                            'itemNo'      => 1,
                            'invoiceSrNo' => '1',
                            'cthNo'       => '09041110',
                        ],
                    ],
                ],
                [
                    // Null uniqueId triggers NOT NULL constraint failure in DB
                    'boeNo'    => 'BOE_FAIL_102',
                    'boeDate'  => null,
                    'siteId'   => 'INDEL4',
                    'uniqueId' => null,
                    'items'    => [
                        [
                            'itemNo'      => 1,
                            'invoiceSrNo' => '1',
                            'cthNo'       => '09041110',
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postJson('/api/v1/pga/be-push', $payload, [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)
            ->assertExactJson([
                'statusCode'        => '200',
                'message'           => 'Data updated successfully.',
                'requestId'         => 'REQ_PARTIAL_01',
                'numberOfBeRecords' => 2,
                'successBOE'        => 'BOE_OK_101',
                'failureBOE'        => 'BOE_FAIL_102',
            ]);

        $this->assertSame('200', $response->json('statusCode'));
        Queue::assertPushed(\App\Jobs\TransmitArnJob::class);
    }

    /**
     * Test API 2.2: Duplicate delivery is idempotent and does not re-push ARN_PUSHED items.
     */
    public function test_be_push_duplicate_delivery_is_idempotent_and_skips_pushed_arns(): void
    {
        Queue::fake();

        $header = SwiftBeHeader::create([
            'request_id' => 'REQ_ORIG',
            'unique_id'  => 'UNQ_DUP_1',
            'boe_no'     => '880011',
            'boe_date'   => '2026-12-10',
            'site_id'    => 'INMAA1',
            'be_count'   => 1,
            'status'     => 'PROCESSED',
        ]);

        SwiftBeItem::create([
            'be_header_id'   => $header->id,
            'boe_no'         => '880011',
            'boe_date'       => '2026-12-10',
            'site_id'        => 'INMAA1',
            'item_no'        => 1,
            'invoice_sr_no'  => '1',
            'cth_no'         => '52081190',
            'arn'            => 'TC2026INMAA1880011I001V1',
            'arn_flag'       => 'F',
            'status'         => 'ARN_PUSHED',
            'lims_sample_id' => 999,
        ]);

        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_DUP_RETRY',
            'beCount'   => 1,
            'beDetails' => [[
                'boeNo'    => '880011',
                'boeDate'  => '2026-12-10',
                'siteId'   => 'INMAA1',
                'uniqueId' => 'UNQ_DUP_1',
                'items'    => [['itemNo' => 1, 'invoiceSrNo' => '1', 'cthNo' => '52081190']],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)->assertJson([
            'statusCode' => '200',
            'successBOE' => '880011',
            'failureBOE' => '',
        ]);

        Queue::assertNotPushed(\App\Jobs\TransmitArnJob::class);
        $this->assertEquals('ARN_PUSHED', SwiftBeItem::where('boe_no', '880011')->first()->status);
    }

    /**
     * Test API 2.2: Conflicting unique_id or boe_date for existing BOE is rejected.
     */
    public function test_be_push_rejects_conflicting_unique_id_and_boe_date(): void
    {
        Queue::fake();

        SwiftBeHeader::create([
            'request_id' => 'REQ_ORIG_2',
            'unique_id'  => 'UNQ_ORIG_2',
            'boe_no'     => '880022',
            'boe_date'   => '2026-12-07',
            'site_id'    => 'INMAA1',
            'be_count'   => 1,
            'status'     => 'PROCESSED',
        ]);

        // Different unique_id
        $res1 = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_CONF_UNQ',
            'beCount'   => 1,
            'beDetails' => [[
                'boeNo'    => '880022',
                'boeDate'  => '2026-12-07',
                'siteId'   => 'INMAA1',
                'uniqueId' => 'UNQ_DIFFERENT',
                'items'    => [['itemNo' => 1, 'invoiceSrNo' => '1', 'cthNo' => '52081190']],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $res1->assertStatus(200)->assertJson(['successBOE' => '', 'failureBOE' => '880022']);

        // Different boe_date
        $res2 = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_CONF_DATE',
            'beCount'   => 1,
            'beDetails' => [[
                'boeNo'    => '880022',
                'boeDate'  => '2026-12-10',
                'siteId'   => 'INMAA1',
                'uniqueId' => 'UNQ_ORIG_2',
                'items'    => [['itemNo' => 1, 'invoiceSrNo' => '1', 'cthNo' => '52081190']],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $res2->assertStatus(200)->assertJson(['successBOE' => '', 'failureBOE' => '880022']);
        $this->assertEquals('UNQ_ORIG_2', SwiftBeHeader::where('boe_no', '880022')->first()->unique_id);
    }

    /**
     * Test API 2.2: Multiple items generate distinct ARNs in TC{YYYY}{SITE}{BOENO}I{ITEMNO}V{INVSR} format.
     */
    public function test_be_push_multiple_items_generate_distinct_arns(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_MULTI_ITEMS',
            'beCount'   => 1,
            'beDetails' => [[
                'boeNo'    => '880033',
                'boeDate'  => '2026-12-10',
                'siteId'   => 'INDEL4',
                'uniqueId' => 'UNQ_880033',
                'items'    => [
                    ['itemNo' => 1, 'invoiceSrNo' => '1', 'cthNo' => '09041110'],
                    ['itemNo' => 2, 'invoiceSrNo' => '1', 'cthNo' => '09041110'],
                ],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)->assertJson(['successBOE' => '880033', 'failureBOE' => '']);

        $arns = SwiftBeItem::where('boe_no', '880033')->orderBy('item_no')->pluck('arn')->toArray();
        $this->assertEquals([
            'TC2026INDEL4880033I001V1',
            'TC2026INDEL4880033I002V1',
        ], $arns);
    }

    /**
     * Test API 2.2: Same BOE number and site in a different year is accepted (yearly BOE reset).
     */
    public function test_be_push_allows_same_boe_and_site_in_different_years(): void
    {
        Queue::fake();

        $header2025 = SwiftBeHeader::create([
            'request_id' => 'REQ_2025',
            'unique_id'  => 'UNQ_2025_990',
            'boe_no'     => '880044',
            'boe_date'   => '2025-12-01',
            'site_id'    => 'INMAA1',
            'be_count'   => 1,
            'status'     => 'PROCESSED',
        ]);

        SwiftBeItem::create([
            'be_header_id'  => $header2025->id,
            'boe_no'        => '880044',
            'boe_date'      => '2025-12-01',
            'site_id'       => 'INMAA1',
            'item_no'       => 1,
            'invoice_sr_no' => '1',
            'cth_no'        => '52081190',
            'arn'           => 'TC2025INMAA1880044I001V1',
            'arn_flag'      => 'F',
            'status'        => 'ARN_PUSHED',
        ]);

        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_2026',
            'beCount'   => 1,
            'beDetails' => [[
                'boeNo'    => '880044',
                'boeDate'  => '2026-12-10',
                'siteId'   => 'INMAA1',
                'uniqueId' => 'UNQ_2026_990',
                'items'    => [['itemNo' => 1, 'invoiceSrNo' => '1', 'cthNo' => '52081190']],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)->assertJson(['successBOE' => '880044', 'failureBOE' => '']);

        $arns = SwiftBeItem::where('boe_no', '880044')->orderBy('boe_date')->pluck('arn')->toArray();
        $this->assertEquals([
            'TC2025INMAA1880044I001V1',
            'TC2026INMAA1880044I001V1',
        ], $arns);
    }

    /**
     * Test API 2.2: Empty beItem array is rejected per-BE without creating default items.
     */
    public function test_be_push_rejects_empty_be_item_array(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_EMPTY_ITEMS',
            'beCount'   => 1,
            'beDetails' => [[
                'boeNo'    => '880055',
                'boeDate'  => '2026-12-10',
                'siteId'   => 'INMAA1',
                'uniqueId' => 'UNQ_880055',
                'beItem'   => [],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)->assertJson(['successBOE' => '', 'failureBOE' => '880055']);
        $this->assertEquals(0, SwiftBeItem::where('boe_no', '880055')->count());
        Queue::assertNotPushed(\App\Jobs\TransmitArnJob::class);
    }

    /**
     * Test API 2.2: Null, empty, or whitespace-only itemNo / invoiceSrNo are rejected.
     */
    public function test_be_push_rejects_empty_or_whitespace_item_no_and_invoice_sr_no(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_BAD_ITEM_FIELDS',
            'beCount'   => 2,
            'beDetails' => [
                [
                    'boeNo'    => '880066',
                    'boeDate'  => '2026-12-10',
                    'siteId'   => 'INMAA1',
                    'uniqueId' => 'UNQ_880066',
                    'beItem'   => [['itemNo' => '', 'invoiceSrNo' => '1', 'cthNo' => '52081190']],
                ],
                [
                    'boeNo'    => '880067',
                    'boeDate'  => '2026-12-10',
                    'siteId'   => 'INMAA1',
                    'uniqueId' => 'UNQ_880067',
                    'beItem'   => [['itemNo' => 1, 'invoiceSrNo' => '   ', 'cthNo' => '52081190']],
                ],
            ],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)->assertJson([
            'successBOE' => '',
            'failureBOE' => '880066,880067',
        ]);
        $this->assertEquals(0, SwiftBeItem::whereIn('boe_no', ['880066', '880067'])->count());
    }

    /**
     * Test API 2.2: Duplicate (itemNo, invoiceSrNo) within the same BE is rejected.
     */
    public function test_be_push_rejects_duplicate_items_within_same_be(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/v1/pga/be-push', [
            'requestId' => 'REQ_DUP_ITEM_IN_BE',
            'beCount'   => 1,
            'beDetails' => [[
                'boeNo'    => '880077',
                'boeDate'  => '2026-12-10',
                'siteId'   => 'INMAA1',
                'uniqueId' => 'UNQ_880077',
                'beItem'   => [
                    ['itemNo' => 1, 'invoiceSrNo' => '1', 'cthNo' => '52081190'],
                    ['itemNo' => 1, 'invoiceSrNo' => '1', 'cthNo' => '52081190'],
                ],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)->assertJson(['successBOE' => '', 'failureBOE' => '880077']);
        $this->assertEquals(0, SwiftBeItem::where('boe_no', '880077')->count());
        Queue::assertNotPushed(\App\Jobs\TransmitArnJob::class);
    }

    /**
     * Test API 2.12: Query Reply accepts ICEGATE allQueryData + pgaQueryIdentifier + allSuppDoc format.
     */
    public function test_query_reply_accepts_icegate_all_query_data_format(): void
    {
        $response = $this->postJson('/api/v1/pga/query-reply', [
            'allQueryData' => [[
                'boeNo'                    => '2026414',
                'boeDate'                  => '2026-12-08',
                'customSite'               => 'INDEL4',
                'invoiceSrNumber'          => '1',
                'cthCode'                  => '09041120',
                'itemNumber'               => '1',
                'arn'                      => 'TC2026INDEL42026414I001V1',
                'pgaQueryIdentifier'       => 'QI1797315882',
                'queryResponseDescription' => 'Test Reply with multiple documents',
                'allSuppDoc'               => [[
                    'irnNum'    => '2026121500000008',
                    'documents' => base64_encode('PDF_DUMMY_CONTENT'),
                ]],
            ]],
        ], [
            'Authorization' => "Bearer {$this->validBearer}",
            'Client ID'     => $this->validClientId,
        ]);

        $response->assertStatus(200)
            ->assertExactJson([
                ['queryId' => 'QI1797315882'],
            ]);

        $this->assertDatabaseHas('swift_query_replies', [
            'query_identifier' => 'QI1797315882',
            'arn'              => 'TC2026INDEL42026414I001V1',
        ]);
    }
}
