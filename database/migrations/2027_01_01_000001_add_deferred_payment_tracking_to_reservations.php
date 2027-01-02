<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->date('payment_due_at')->nullable()->after('account_setup_deferred');
            $table->string('payment_deferred_reason', 1000)->nullable()->after('payment_due_at');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropColumn(['payment_due_at', 'payment_deferred_reason']);
        });
    }
};
