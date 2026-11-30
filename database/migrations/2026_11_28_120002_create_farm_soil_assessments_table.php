<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Finalized farmer soil assessments. Written only on Finalize; drafts live elsewhere. The area
     * snapshot is kept even when the crop is deleted and its foreign key becomes null.
     */
    public function up(): void
    {
        Schema::create('farm_soil_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_id')->constrained()->restrictOnDelete();
            $table->foreignId('farm_crop_cycle_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('farm_soil_profile_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('area_scope', 20)->default('farm');
            $table->json('area_snapshot')->nullable();
            $table->string('crop_performance', 30)->nullable();
            $table->string('soil_moisture', 30)->nullable();
            // NULL = skipped, [] = no problem, ["unknown"] = don't know.
            $table->json('soil_problems')->nullable();
            $table->text('notes')->nullable();
            $table->json('photos')->nullable();
            $table->string('source', 20)->default('farmer');
            $table->dateTime('assessed_at', 6);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['farm_id', 'assessed_at'], 'idx_farm_soil_assessments_farm_assessed');
            $table->index(['farm_crop_cycle_id', 'assessed_at'], 'idx_farm_soil_assessments_cycle_assessed');
            $table->index('farm_soil_profile_id', 'idx_farm_soil_assessments_profile');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_soil_assessments');
    }
};
