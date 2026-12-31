<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('establishments', function (Blueprint $table): void {
            $table->json('welcome_guide')->nullable()->after('electricity_policy_note');
        });

        Schema::table('reservations', function (Blueprint $table): void {
            $table->json('welcome_checklist')->nullable()->after('account_setup_deferred');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropColumn('welcome_checklist');
        });

        Schema::table('establishments', function (Blueprint $table): void {
            $table->dropColumn('welcome_guide');
        });
    }
};
