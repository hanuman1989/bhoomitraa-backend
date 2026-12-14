<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** State-level regions of a `specific` standard. */
    public function up(): void
    {
        Schema::create('soil_test_standard_regions', function (Blueprint $table): void {
            $table->unsignedBigInteger('soil_test_standard_id');
            $table->unsignedBigInteger('region_id');

            $table->foreign('soil_test_standard_id', 'fk_soil_test_standard_regions_standard')->references('id')->on('soil_test_standards')->cascadeOnDelete();
            $table->foreign('region_id', 'fk_soil_test_standard_regions_region')->references('id')->on('regions')->restrictOnDelete();
            $table->primary(['soil_test_standard_id', 'region_id'], 'pk_soil_test_standard_regions');
            $table->index('region_id', 'idx_soil_test_standard_regions_region');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soil_test_standard_regions');
    }
};
