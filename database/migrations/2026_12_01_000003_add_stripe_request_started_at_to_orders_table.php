<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('stripe_request_started_at')->nullable();
        });

        DB::table('orders')
            ->whereNotNull('checkout_attempt_id')
            ->where('payment_status', 'pending')
            ->update(['stripe_request_started_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('stripe_request_started_at');
        });
    }
};