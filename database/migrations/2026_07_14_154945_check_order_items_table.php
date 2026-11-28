<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // No-op migration.
        // Used only as a marker to help verify whether schema for `order_items` exists
        // in the connected database.
        try {
            DB::select("SELECT 1 FROM order_items LIMIT 1");
        } catch (\Throwable $e) {
            // Intentionally swallow: we only want a safe migration marker.
            // The real fix is to ensure the actual migration for order_items has run.
        }
    }

    public function down(): void
    {
        // noop
    }
};

