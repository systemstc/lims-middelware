<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('swift_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('swift_payments', 'boe_no')) {
                $table->string('boe_no', 30)->nullable()->after('arn');
            }
            if (!Schema::hasColumn('swift_payments', 'unique_transaction_id')) {
                $table->string('unique_transaction_id', 100)->nullable()->index()->after('payment_link');
            }
            if (!Schema::hasColumn('swift_payments', 'gst_number')) {
                $table->string('gst_number', 30)->nullable()->after('unique_transaction_id');
            }
            if (!Schema::hasColumn('swift_payments', 'gst_holder_name')) {
                $table->string('gst_holder_name', 255)->nullable()->after('gst_number');
            }
            if (!Schema::hasColumn('swift_payments', 'gst_holder_address')) {
                $table->text('gst_holder_address')->nullable()->after('gst_holder_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('swift_payments', function (Blueprint $table) {
            $table->dropColumn([
                'boe_no',
                'unique_transaction_id',
                'gst_number',
                'gst_holder_name',
                'gst_holder_address',
            ]);
        });
    }
};
