<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. BE Headers (From API 2.2)
        Schema::create('swift_be_headers', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 100)->index();
            $table->string('unique_id', 100)->nullable();
            $table->string('boe_no', 30)->index();
            $table->date('boe_date')->index();
            $table->string('site_id', 20)->index();
            $table->integer('be_count')->default(1);
            $table->string('status', 30)->default('RECEIVED'); // RECEIVED, PROCESSING, COMPLETED, FAILED
            $table->json('raw_payload')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamps();

            $table->unique(['boe_no', 'boe_date', 'site_id'], 'uniq_be_header_tuple');
        });

        // 2. BE Items (The atomic unit mapped to ARN)
        Schema::create('swift_be_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('be_header_id')->nullable()->constrained('swift_be_headers')->nullOnDelete();
            $table->string('boe_no', 30)->index();
            $table->date('boe_date');
            $table->string('site_id', 20);
            $table->string('invoice_sr_no', 50);
            $table->integer('item_no');
            $table->string('cth_no', 30)->nullable();
            $table->string('arn', 60)->nullable()->unique();
            $table->string('arn_flag', 5)->default('F'); // F = Fresh, R = Reconcile
            $table->unsignedBigInteger('lims_sample_id')->nullable()->index();
            $table->string('status', 40)->default('PENDING_ARN'); // PENDING_ARN, ARN_PUSHED, IN_TESTING, NOC_ISSUED
            $table->timestamp('arn_pushed_at')->nullable();
            $table->timestamps();

            $table->unique(['boe_no', 'boe_date', 'site_id', 'item_no', 'invoice_sr_no'], 'uniq_swift_item_tuple');
        });

        // 3. Supporting Documents (From API 2.5)
        Schema::create('swift_supporting_docs', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 100)->index();
            $table->string('boe_no', 30)->index();
            $table->date('boe_date');
            $table->string('site_id', 20);
            $table->string('irn_num', 60)->index();
            $table->string('doc_type', 40);
            $table->string('doc_name', 255)->nullable();
            $table->string('file_path', 500); // Path in storage disk
            $table->string('checksum_sha256', 64);
            $table->integer('file_size_bytes')->nullable();
            $table->timestamps();

            $table->unique(['boe_no', 'boe_date', 'site_id', 'irn_num'], 'uniq_swift_doc_tuple');
        });

        // 4. Queries Raised by PGA Officer (API 2.11)
        Schema::create('swift_queries', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 100)->index();
            $table->string('query_identifier', 60)->unique();
            $table->string('arn', 60)->index();
            $table->string('boe_no', 30);
            $table->date('boe_date');
            $table->string('custom_site', 20);
            $table->string('invoice_sr_number', 50);
            $table->string('cth_code', 30)->nullable();
            $table->integer('item_number');
            $table->text('query_description');
            $table->string('officer_id', 50)->nullable();
            $table->string('officer_name', 100)->nullable();
            $table->string('status', 30)->default('PENDING_REPLY'); // PENDING_REPLY, REPLIED, CLOSED
            $table->timestamp('pushed_to_swift_at')->nullable();
            $table->timestamps();
        });

        // 5. Query Replies Received from Trader (API 2.12)
        Schema::create('swift_query_replies', function (Blueprint $table) {
            $table->id();
            $table->string('query_identifier', 60)->index();
            $table->string('arn', 60)->index();
            $table->text('query_response_description');
            $table->json('attached_document_paths')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamps();
        });

        // 6. Release Orders / NOC Test Reports (API 2.13)
        Schema::create('swift_release_orders', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 100)->index();
            $table->string('arn', 60)->unique();
            $table->string('ices_unique_id', 100)->nullable();
            $table->string('pga_code', 20)->default('TC');
            $table->string('custom_site', 20);
            $table->string('boe_no', 30);
            $table->date('boe_date');
            $table->string('invoice_sr_number', 50);
            $table->integer('item_number');
            $table->string('test_report_no', 60);
            $table->date('release_order_date');
            $table->string('customer_name', 255)->nullable();
            $table->text('customer_address')->nullable();
            $table->string('sample_forwarding_letter_no', 100)->nullable();
            $table->date('sample_forwarding_date')->nullable();
            $table->date('date_of_receipt_of_sample')->nullable();
            $table->string('buyer_name', 255)->nullable();
            $table->text('buyer_address')->nullable();
            $table->string('sample_description', 500)->nullable();
            $table->string('lab_sample_no', 60)->nullable();
            $table->text('sample_characteristics')->nullable();
            $table->date('date_of_performance_of_test')->nullable();
            $table->string('ro_office_code_name', 100)->nullable();
            $table->string('document_type', 50)->default('NOC test report');
            $table->string('document_path', 500)->nullable();
            $table->json('test_parameters')->nullable(); // Array of {testParameterName, testParameterValue}
            $table->string('status', 30)->default('TRANSMITTED');
            $table->timestamp('transmitted_at')->useCurrent();
            $table->timestamps();
        });

        // 7. Payment Transactions (API 2.17, 2.18, 2.19, 2.20)
        Schema::create('swift_payments', function (Blueprint $table) {
            $table->id();
            $table->string('arn', 60)->index();
            $table->decimal('amount', 12, 2);
            $table->string('payment_link', 500)->nullable();
            $table->string('transaction_id', 100)->nullable()->unique();
            $table->string('payment_ref_no', 100)->nullable();
            $table->string('bank_ref_no', 100)->nullable();
            $table->string('bank_code', 30)->nullable();
            $table->string('payment_type', 30)->nullable();
            $table->string('payment_category', 30)->nullable();
            $table->string('currency_code', 10)->default('INR');
            $table->string('payment_status', 30)->default('INITIATED'); // INITIATED, SUCCESS, FAILED, PENDING
            $table->timestamp('payment_date_time')->nullable();
            $table->json('raw_callback_payload')->nullable();
            $table->timestamps();
        });

        // 8. Invoices (API 2.22, 2.23, 2.24)
        Schema::create('swift_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('arn', 60)->index();
            $table->string('transaction_id', 100)->nullable();
            $table->string('invoice_no', 60)->nullable();
            $table->string('document_path', 500);
            $table->string('status', 30)->default('PUSHED');
            $table->timestamp('pushed_at')->useCurrent();
            $table->timestamps();
        });

        // 9. Reconciliation Audit Logs (API 2.3, 2.6, 2.9, 2.14, 2.21, 2.23)
        Schema::create('swift_reconciliation_logs', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 30); // BE, DOC, ARN, RLO, INVOICE, PAYMENT_LEDGER
            $table->string('request_id', 100)->nullable();
            $table->date('transmission_date')->nullable();
            $table->integer('expected_count')->default(0);
            $table->integer('actual_count')->default(0);
            $table->integer('missing_count')->default(0);
            $table->boolean('repush_triggered')->default(false);
            $table->json('discrepancy_details')->nullable();
            $table->timestamps();
        });

        // 10. Audit Trail for Customs Compliance
        Schema::create('swift_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 10); // INBOUND, OUTBOUND
            $table->string('endpoint', 255);
            $table->string('method', 10)->default('POST');
            $table->json('request_headers')->nullable();
            $table->longText('request_payload')->nullable();
            $table->integer('response_status')->nullable();
            $table->longText('response_payload')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->decimal('duration_ms', 8, 2)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('swift_audit_logs');
        Schema::dropIfExists('swift_reconciliation_logs');
        Schema::dropIfExists('swift_invoices');
        Schema::dropIfExists('swift_payments');
        Schema::dropIfExists('swift_release_orders');
        Schema::dropIfExists('swift_query_replies');
        Schema::dropIfExists('swift_queries');
        Schema::dropIfExists('swift_supporting_docs');
        Schema::dropIfExists('swift_be_items');
        Schema::dropIfExists('swift_be_headers');
    }
};
