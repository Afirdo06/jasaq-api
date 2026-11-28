<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('escrow_status', ['pending', 'held', 'released', 'refunded'])->default('pending')->after('transaction_status');
            $table->timestamp('escrow_released_at')->nullable()->after('escrow_status');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['escrow_status', 'escrow_released_at']);
        });
    }
};
