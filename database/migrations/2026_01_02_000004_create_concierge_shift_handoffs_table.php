<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('concierge_shift_handoffs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->date('shift_date');
            $table->text('note');
            $table->timestamps();
            $table->index(['tenant_id', 'shift_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('concierge_shift_handoffs');
    }
};
