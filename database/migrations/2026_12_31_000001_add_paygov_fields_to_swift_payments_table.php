<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('swift_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('swift_payments', 'base_amount')) {
                $table->decimal('base_amount', 12, 2)->nullable()->after('amount');
            }
            if (!Schema::hasColumn('swift_payments', 'gst_amount')) {
                $table->decimal('gst_amount', 12, 2)->nullable()->after('base_amount');
            }
            if (!Schema::hasColumn('swift_payments', 'region')) {
                $table->string('region', 60)->nullable()->after('gst_amount');
            }
            if (!Schema::hasColumn('swift_payments', 'message_id')) {
                $table->string('message_id', 100)->nullable()->unique()->after('unique_transaction_id');
            }
            if (!Schema::hasColumn('swift_payments', 'order_id')) {
                $table->string('order_id', 100)->nullable()->index()->after('message_id');
            }
            if (!Schema::hasColumn('swift_payments', 'sure_pay_txn_id')) {
                $table->string('sure_pay_txn_id', 100)->nullable()->index()->after('order_id');
            }
            if (!Schema::hasColumn('swift_payments', 'iec')) {
                $table->string('iec', 30)->nullable()->after('region');
            }
            if (!Schema::hasColumn('swift_payments', 'payment_mode')) {
                $table->string('payment_mode', 50)->nullable()->after('payment_type');
            }
            if (!Schema::hasColumn('swift_payments', 'pushed_on')) {
                $table->timestamp('pushed_on')->nullable()->after('payment_date_time');
            }
        });
    }

    public function down(): void
    {
        Schema::table('swift_payments', function (Blueprint $table) {
            $table->dropColumn([
                'base_amount',
                'gst_amount',
                'region',
                'message_id',
                'order_id',
                'sure_pay_txn_id',
                'iec',
                'payment_mode',
                'pushed_on',
            ]);
        });
    }
};
