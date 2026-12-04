<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seeds', fn (Blueprint $table) => $table->dropForeign(['source_id']));
        foreach (['seeds_source_id_foreign', 'seeds_setup_status_is_active_index', 'seeds_verification_status_index', 'seeds_sku_unique'] as $index) {
            if (Schema::hasIndex('seeds', $index)) {
                Schema::table('seeds', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }
        Schema::table('seeds', function (Blueprint $table): void {
            $table->dropColumn(['sku', 'seed_type', 'propagation_method', 'seed_class', 'is_f1_hybrid', 'is_organic', 'is_pelleted',
                'reference_pack_quantity', 'reference_pack_unit_code', 'purity_reference_pct', 'source_id', 'verification_status',
                'requested_is_active', 'setup_status', 'completed_step', 'seeds_per_gram']);
            $table->string('treatment_status', 30)->nullable()->change();
        });
        Schema::table('seed_translations', fn (Blueprint $table) => $table->dropColumn('planting_instructions'));
    }

    public function down(): void
    {
        /** Structure only; dropped data cannot be restored without a backup. */
        Schema::table('seeds', function (Blueprint $table): void {
            $table->string('sku', 100)->nullable()->unique();
            $table->string('treatment_status', 30)->nullable(false)->change();
            $table->string('seed_type', 40)->nullable();
            $table->string('propagation_method', 40)->nullable();
            $table->string('seed_class', 40)->nullable();
            $table->boolean('is_f1_hybrid')->nullable();
            $table->boolean('is_organic')->nullable();
            $table->boolean('is_pelleted')->nullable();
            $table->decimal('reference_pack_quantity', 14, 4)->nullable();
            $table->string('reference_pack_unit_code', 20)->nullable();
            $table->decimal('seeds_per_gram', 12, 3)->nullable();
            $table->decimal('purity_reference_pct', 5, 2)->nullable();
            $table->foreignId('source_id')->nullable()->constrained('knowledge_sources')->restrictOnDelete();
            $table->string('verification_status', 20)->default('pending')->index();
            $table->boolean('requested_is_active')->default(false);
            $table->string('setup_status', 20)->default('draft');
            $table->unsignedTinyInteger('completed_step')->default(1);
            $table->index(['setup_status', 'is_active']);
        });
        Schema::table('seed_translations', fn (Blueprint $table) => $table->text('planting_instructions')->nullable());
    }
};
