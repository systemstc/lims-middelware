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
            ->assertJson([
                'statusCode'    => 1,
                'statusMessage' => 'Success',
            ]);

        Queue::assertPushed(ProcessBeIngestionJob::class);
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
}
