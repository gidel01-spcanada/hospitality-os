<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reservation_handover_documents')) {
            Schema::create('reservation_handover_documents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('captured_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('stage', 20);
                $table->string('category', 40);
                $table->string('meter_reading', 50)->nullable();
                $table->decimal('amount', 12, 2)->nullable();
                $table->string('currency', 10)->nullable();
                $table->string('payment_type', 20)->nullable();
                $table->string('file_path')->nullable();
                $table->string('original_name')->nullable();
                $table->timestamps();
            });
        }

        if (! in_array('handover_reservation_stage_category_idx', Schema::getIndexListing('reservation_handover_documents'), true)) {
            Schema::table('reservation_handover_documents', function (Blueprint $table): void {
                $table->index(['reservation_id', 'stage', 'category'], 'handover_reservation_stage_category_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_handover_documents');
    }
};
