<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('receiver_address', 500)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasLongAddresses = DB::table('orders')
            ->whereRaw('CHAR_LENGTH(receiver_address) > 255')
            ->exists();

        if ($hasLongAddresses) {
            throw new RuntimeException(
                'Rollback dihentikan karena ada alamat yang melebihi 255 karakter.'
            );
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->string('receiver_address', 255)->change();
        });
    }
};
