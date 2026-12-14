<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Fertilizer nutrient codes (FertilizerRecommendationNutrient::doseCodes()) a standard rates. */
    public function up(): void
    {
        Schema::create('soil_test_standard_nutrients', function (Blueprint $table): void {
            $table->unsignedBigInteger('soil_test_standard_id');
            $table->string('nutrient_code', 20);

            $table->foreign('soil_test_standard_id', 'fk_soil_test_standard_nutrients_standard')->references('id')->on('soil_test_standards')->cascadeOnDelete();
            $table->primary(['soil_test_standard_id', 'nutrient_code'], 'pk_soil_test_standard_nutrients');
            $table->index('nutrient_code', 'idx_soil_test_standard_nutrients_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soil_test_standard_nutrients');
    }
};
