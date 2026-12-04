<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farmer_soil_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('farm_id')->constrained()->restrictOnDelete();
            $table->foreignId('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('farm_crop_cycle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('area_scope', 30);
            $table->json('area_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->json('photos')->nullable();
            $table->string('source', 30)->default('farmer');
            $table->string('setup_status', 20)->default('draft');
            $table->unsignedTinyInteger('completed_step')->default(0);
            $table->dateTime('assessed_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['user_id', 'farm_id', 'setup_status', 'assessed_at'], 'idx_farmer_soil_assessments_farm');
            $table->index(['farm_crop_cycle_id', 'setup_status', 'assessed_at'], 'idx_farmer_soil_assessments_cycle');
        });
        Schema::create('farmer_soil_assessment_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farmer_soil_assessment_id')->constrained('farmer_soil_assessments', indexName: 'fk_farmer_soil_result_assessment')->cascadeOnDelete();
            $table->string('assessment_type', 40);
            $table->foreignId('soil_assessment_type_id')->nullable()->constrained('soil_assessment_types', indexName: 'fk_farmer_soil_result_option')->restrictOnDelete();
            $table->string('other_type', 20)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['farmer_soil_assessment_id', 'assessment_type', 'soil_assessment_type_id'], 'uq_farmer_soil_result_option');
            $table->unique(['farmer_soil_assessment_id', 'assessment_type', 'other_type'], 'uq_farmer_soil_result_special');
        });
        $categories = "'soil_texture','soil_color','water_behavior','crop_performance','soil_moisture','soil_problems'";
        $this->check('farmer_soil_assessments', 'chk_farmer_soil_assessment_state',
            "setup_status IN ('draft','completed') AND completed_step BETWEEN 0 AND 6 AND ((setup_status = 'draft' AND assessed_at IS NULL) OR (setup_status = 'completed' AND assessed_at IS NOT NULL AND completed_step = 6))");
        $this->check('farmer_soil_assessment_results', 'chk_farmer_soil_result_category', "assessment_type IN ($categories)");
        $this->check('farmer_soil_assessment_results', 'chk_farmer_soil_result_value',
            "(soil_assessment_type_id IS NOT NULL AND other_type IS NULL) OR (soil_assessment_type_id IS NULL AND other_type IS NOT NULL AND other_type IN ('other','unknown'))");
    }

    private function check(string $table, string $name, string $expression): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE $table ADD CONSTRAINT $name CHECK ($expression)");

            return;
        }
        $condition = preg_replace('/\\b(setup_status|completed_step|assessed_at|assessment_type|soil_assessment_type_id|other_type)\\b/', 'NEW.$1', $expression);
        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared('CREATE TRIGGER '.$name.'_'.strtolower($operation).' BEFORE '.$operation.
                " ON $table FOR EACH ROW WHEN NOT ($condition) BEGIN SELECT RAISE(ABORT, 'Invalid soil assessment.'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('farmer_soil_assessment_results');
        Schema::dropIfExists('farmer_soil_assessments');
    }
};
