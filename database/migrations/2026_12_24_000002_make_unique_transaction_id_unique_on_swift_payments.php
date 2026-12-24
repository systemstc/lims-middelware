<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('swift_payments', function (Blueprint $table) {
            $table->dropIndex(['unique_transaction_id']);
            $table->unique('unique_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('swift_payments', function (Blueprint $table) {
            $table->dropUnique(['unique_transaction_id']);
            $table->index('unique_transaction_id');
        });
    }
};
