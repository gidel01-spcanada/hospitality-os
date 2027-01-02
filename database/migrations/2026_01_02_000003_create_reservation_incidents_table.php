<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 40);
            $table->string('severity', 20);
            $table->text('description');
            $table->decimal('estimated_amount', 12, 2)->nullable();
            $table->string('currency', 10)->nullable();
            $table->string('status', 20)->default('open');
            $table->text('resolution_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['reservation_id', 'status', 'severity'], 'incident_res_status_severity_idx');
        });

        Schema::create('reservation_incident_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_incident_id')->constrained()->cascadeOnDelete();
            $table->string('file_path');
            $table->string('original_name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_incident_photos');
        Schema::dropIfExists('reservation_incidents');
    }
};
