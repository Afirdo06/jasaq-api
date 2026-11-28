<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->enum('work_stage', ['not_started', 'in_progress', 'delivered', 'revision_requested'])
                ->default('not_started')->after('status');
            $table->unsignedInteger('revision_limit')->nullable()->after('work_stage');
            $table->unsignedInteger('revision_count')->default(0)->after('revision_limit');

            $table->text('delivery_note')->nullable()->after('revision_count');
            $table->string('delivery_file')->nullable()->after('delivery_note');
            $table->timestamp('delivered_at')->nullable()->after('delivery_file');

            $table->text('revision_note')->nullable()->after('delivered_at');
            $table->timestamp('revision_requested_at')->nullable()->after('revision_note');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'work_stage',
                'revision_limit',
                'revision_count',
                'delivery_note',
                'delivery_file',
                'delivered_at',
                'revision_note',
                'revision_requested_at',
            ]);
        });
    }
};
