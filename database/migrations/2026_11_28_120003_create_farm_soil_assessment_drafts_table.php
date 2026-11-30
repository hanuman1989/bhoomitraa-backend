<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Server-side Soil Assessment wizard drafts. A draft is never an assessment: it is not shown in
     * history or soil context. `active_slot` is 1 while the draft is open and NULL otherwise, so the
     * unique key allows one open draft per activity and any number of finalized or discarded ones.
     * A finalized draft is kept as the receipt that makes a repeated Finalize return the same record.
     */
    public function up(): void
    {
        Schema::create('farm_soil_assessment_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_activity_id')->constrained()->cascadeOnDelete();
            $table->string('state', 20)->default('in_progress');
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->unsignedTinyInteger('current_step')->default(1);
            $table->unsignedInteger('revision')->default(1);
            $table->json('payload');
            $table->foreignId('final_assessment_id')->nullable()->constrained('farm_soil_assessments')->restrictOnDelete();
            $table->dateTime('finalized_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['farm_crop_activity_id', 'active_slot'], 'uq_farm_soil_assessment_drafts_open');
            $table->index('final_assessment_id', 'idx_farm_soil_assessment_drafts_final');
            $table->index(['state', 'updated_at'], 'idx_farm_soil_assessment_drafts_state_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_soil_assessment_drafts');
    }
};
