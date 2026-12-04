<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('farm_crop_soil_assessments')) {
            return;
        }
        if (DB::table('farm_crop_soil_assessments')->exists()) {
            throw new RuntimeException('farm_crop_soil_assessments contains data. Reconcile or archive its legacy observations before removing the table.');
        }
        Schema::drop('farm_crop_soil_assessments');
    }

    /** Only an empty table can be dropped, so rollback restores its empty historical structure. */
    public function down(): void
    {
        if (Schema::hasTable('farm_crop_soil_assessments')) {
            return;
        }
        Schema::create('farm_crop_soil_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_cycle_id')->constrained()->cascadeOnDelete();
            foreach (['fertile_capacity', 'soil_moisture', 'drainage_condition', 'water_availability'] as $field) {
                $table->string($field, 30)->nullable();
            }
            $table->string('assessment_source', 30)->default('farmer');
            $table->dateTime('assessed_at', 6)->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
        });
    }
};
