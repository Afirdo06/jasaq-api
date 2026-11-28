<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->enum('escrow_status', ['pending_payment', 'held', 'released', 'refunded', 'cancelled'])->default('pending_payment')->after('payment_status');
            $table->decimal('escrow_amount', 15, 2)->default(0)->after('total_price');
            $table->timestamp('escrow_released_at')->nullable()->after('escrow_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['escrow_status', 'escrow_amount', 'escrow_released_at']);
        });
    }
};
