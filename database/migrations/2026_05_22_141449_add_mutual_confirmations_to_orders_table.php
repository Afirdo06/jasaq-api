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
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('buyer_confirmed')->default(false)->after('escrow_released_at');
            $table->boolean('seller_confirmed')->default(false)->after('buyer_confirmed');
            $table->timestamp('buyer_confirmed_at')->nullable()->after('seller_confirmed');
            $table->timestamp('seller_confirmed_at')->nullable()->after('buyer_confirmed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $columns = ['buyer_confirmed', 'seller_confirmed', 'buyer_confirmed_at', 'seller_confirmed_at'];
            foreach ($columns as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
