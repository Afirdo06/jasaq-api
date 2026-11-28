<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Drop old seller_verifications and recreate with production fields
        Schema::dropIfExists('seller_verifications');
        Schema::create('seller_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade')->unique();
            $table->string('full_name');
            $table->string('identity_number', 20);
            $table->string('phone', 20);
            $table->text('address');
            $table->string('bank_name')->nullable();
            $table->string('bank_account_number')->nullable();
            $table->string('portfolio_link')->nullable();
            $table->string('identity_document'); // path to file
            $table->string('selfie_with_id');    // path to file
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->text('rejection_reason')->nullable();
            $table->timestamp('seller_verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_verifications');
    }
};
