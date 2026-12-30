<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->string('external_ref', 100)->nullable();
            $table->string('external_status', 60)->nullable();
            $table->boolean('price_provided')->default(true);
            $table->timestamp('last_imported_at')->nullable();
            $table->timestamp('import_changed_at')->nullable();
            $table->timestamp('locally_modified_at')->nullable();
            $table->foreignId('locally_modified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('needs_review_reason', 60)->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->foreignId('arrived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('departed_at')->nullable();
            $table->foreignId('departed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['source', 'external_ref'], 'reservations_source_external_ref_unique');
        });

        Schema::table('reservation_guests', function (Blueprint $table): void {
            $table->string('email')->nullable()->change();
        });

        Schema::create('import_listing_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);
            $table->string('listing_name', 191);
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'source', 'listing_name'], 'import_listing_mappings_unique');
        });

        Schema::create('reservation_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 20);
            $table->string('filename');
            $table->json('summary');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_imports');
        Schema::dropIfExists('import_listing_mappings');

        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropUnique('reservations_source_external_ref_unique');
            foreach (['locally_modified_by', 'arrived_by', 'departed_by'] as $column) {
                $table->dropConstrainedForeignId($column);
            }
            $table->dropColumn([
                'external_ref', 'external_status', 'price_provided', 'last_imported_at', 'import_changed_at',
                'locally_modified_at', 'needs_review_reason', 'arrived_at', 'departed_at',
            ]);
        });
    }
};
