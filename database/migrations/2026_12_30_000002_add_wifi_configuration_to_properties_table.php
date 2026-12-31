<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->string('wifi_ssid')->nullable()->after('floor');
            $table->text('wifi_password')->nullable()->after('wifi_ssid');
            $table->text('wifi_notes')->nullable()->after('wifi_password');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn(['wifi_ssid', 'wifi_password', 'wifi_notes']);
        });
    }
};
