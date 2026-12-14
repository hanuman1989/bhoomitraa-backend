<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soil_test_standards', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 100)->unique('uq_soil_test_standards_code');
            $table->string('parameter_code', 50);
            $table->string('unit_code', 30);
            $table->string('reporting_basis', 50);
            $table->string('test_method', 50)->nullable();
            $table->enum('region_scope', ['all', 'specific'])->default('all');
            $table->unsignedBigInteger('knowledge_source_id')->nullable();
            $table->text('review_notes')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->boolean('is_active')->default(false);
            $table->timestamps();

            $table->foreign('knowledge_source_id', 'fk_soil_test_standards_source')->references('id')->on('knowledge_sources')->restrictOnDelete();
            $table->index(['parameter_code', 'test_method', 'is_active'], 'idx_soil_test_standards_lookup');
            $table->index(['is_active', 'is_verified'], 'idx_soil_test_standards_flags');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soil_test_standards');
    }
};
