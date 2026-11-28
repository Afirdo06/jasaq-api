<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menandai kapan Seller mulai mengerjakan pesanan, sebagai pasangan dari
     * delivered_at, sehingga Buyer dapat memantau tahapan pengerjaan beserta waktunya.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->after('work_stage');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('started_at');
        });
    }
};
