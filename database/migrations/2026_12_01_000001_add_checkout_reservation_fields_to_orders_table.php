<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('checkout_attempt_id')->nullable()->unique();
            $table->timestamp('reservation_expires_at')->nullable();

            $table->index(['payment_status', 'reservation_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['checkout_attempt_id']);
            $table->dropIndex(['payment_status', 'reservation_expires_at']);
            $table->dropColumn(['checkout_attempt_id', 'reservation_expires_at']);
        });
    }
};