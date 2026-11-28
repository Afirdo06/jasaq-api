<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add 'failed' to the payments.escrow_status enum.
 *
 * Background: the original code in PaymentController::handleNotification() writes
 * 'failed' for the deny/cancel/expire transaction_statuses (payment never entered
 * escrow — it failed from the start). However, the 'failed' value was NOT present
 * in the payments.escrow_status enum, which would cause a MySQL "Data truncated"
 * error (SQLSTATE 1265). A previous fix mapped those to 'refunded' just to fit the
 * existing enum, but 'refunded' semantically means "funds were held then returned",
 * which is NOT the case for deny/cancel/expire.
 *
 * This migration adds 'failed' as a valid enum value. It uses raw DB::statement
 * (not Schema::table()->change()) because doctrine/dbal is not installed and adding
 * a dependency is out of scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE payments MODIFY escrow_status ENUM('pending','held','released','refunded','failed') NOT NULL DEFAULT 'pending'");
        } elseif ($driver === 'mariadb') {
            DB::statement("ALTER TABLE payments MODIFY escrow_status ENUM('pending','held','released','refunded','failed') NOT NULL DEFAULT 'pending'");
        } else {
            // SQLite / other drivers do not support ALTER TABLE ... MODIFY ENUM.
            // The enum semantics are enforced in application code; no schema change needed.
            // Log a warning for clarity.
            logger()->warning("payments.escrow_status enum not modified: driver [{$driver}] does not support MySQL enum ALTER.");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE payments MODIFY escrow_status ENUM('pending','held','released','refunded') NOT NULL DEFAULT 'pending'");
        } elseif ($driver === 'mariadb') {
            DB::statement("ALTER TABLE payments MODIFY escrow_status ENUM('pending','held','released','refunded') NOT NULL DEFAULT 'pending'");
        }
    }
};
