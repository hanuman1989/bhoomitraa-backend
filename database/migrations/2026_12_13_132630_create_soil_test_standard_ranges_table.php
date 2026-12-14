<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soil_test_standard_ranges', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('soil_test_standard_id');
            $table->string('status_code', 50);
            $table->decimal('min_value', 14, 4)->nullable();
            $table->enum('min_operator', ['>', '>='])->nullable();
            $table->decimal('max_value', 14, 4)->nullable();
            $table->enum('max_operator', ['<', '<='])->nullable();
            $table->enum('light_override', ['red', 'amber', 'green', 'grey'])->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('soil_test_standard_id', 'fk_soil_test_standard_ranges_standard')->references('id')->on('soil_test_standards')->cascadeOnDelete();
            $table->unique(['soil_test_standard_id', 'status_code'], 'uq_soil_test_standard_ranges_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soil_test_standard_ranges');
    }
};
