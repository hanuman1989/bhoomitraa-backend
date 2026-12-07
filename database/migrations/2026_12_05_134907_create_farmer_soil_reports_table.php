<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One unchangeable report per saved Soil Assessment. The snapshot holds everything the farmer
     * sees, so later admin edits never change it; farm and crop are copied for fast lookups.
     */
    public function up(): void
    {
        Schema::create('farmer_soil_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farmer_soil_assessment_id')->unique()->constrained('farmer_soil_assessments', indexName: 'fk_farmer_soil_report_assessment')
                ->restrictOnDelete();
            $table->foreignId('farm_id')->constrained()->restrictOnDelete();
            $table->foreignId('farm_crop_cycle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('basis', 20);
            $table->string('engine_version', 20);
            $table->unsignedSmallInteger('findings_count');
            $table->unsignedSmallInteger('treatments_count');
            $table->unsignedSmallInteger('locked_count');
            $table->json('problem_ids');
            $table->json('snapshot');
            $table->dateTime('generated_at', 6);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['farm_id', 'generated_at'], 'idx_farmer_soil_reports_farm');
            $table->index('farm_crop_cycle_id', 'idx_farmer_soil_reports_cycle');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farmer_soil_reports');
    }
};
