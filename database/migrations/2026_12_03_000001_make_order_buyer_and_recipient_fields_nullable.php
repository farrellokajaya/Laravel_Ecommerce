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
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->string('receiver_address', 500)->nullable()->change();
            $table->string('receiver_phone')->nullable()->change();
        });
    }

    public function down(): void
    {
        $hasMissingBuyerOrRecipientDetails = DB::table('orders')
            ->whereNull('user_id')
            ->orWhereNull('receiver_address')
            ->orWhereNull('receiver_phone')
            ->exists();

        if ($hasMissingBuyerOrRecipientDetails) {
            throw new RuntimeException(
                'Cannot restore required order fields while orders contain null buyer or recipient details.'
            );
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->string('receiver_address', 500)->nullable(false)->change();
            $table->string('receiver_phone')->nullable(false)->change();
        });
    }
};