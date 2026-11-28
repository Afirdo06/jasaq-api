<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * quotes/QuoteController were never wired to any frontend route — Custom Offer
     * negotiation actually runs through chat_messages.offer_data instead.
     */
    public function up(): void
    {
        Schema::dropIfExists('quotes');
    }

    public function down(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_id')->constrained('chats')->onDelete('cascade');
            $table->foreignId('buyer_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('seller_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('service_id')->nullable()->constrained('services')->onDelete('set null');
            $table->decimal('proposed_price', 15, 2);
            $table->text('description')->nullable();
            $table->enum('status', ['pending', 'accepted', 'rejected', 'expired'])->default('pending');
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
        });
    }
};
