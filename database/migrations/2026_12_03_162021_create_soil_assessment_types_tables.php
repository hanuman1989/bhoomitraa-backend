<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('soil_assessment_types', function (Blueprint $table): void {
            $table->id();
            $table->string('assessment_type', 40);
            $table->string('slug', 100);
            $table->string('image', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('status')->default(true);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['assessment_type', 'slug'], 'uq_soil_assessment_types_slug');
            $table->index(['assessment_type', 'status', 'sort_order', 'id'], 'idx_soil_assessment_types_options');
        });
        Schema::create('soil_assessment_type_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('soil_assessment_type_id')->constrained('soil_assessment_types', indexName: 'fk_soil_type_translation')->cascadeOnDelete();
            $table->string('locale', 10);
            $table->string('title', 150);
            $table->text('short_description')->nullable();
            $table->text('description')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['soil_assessment_type_id', 'locale'], 'uq_soil_assessment_type_locale');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('soil_assessment_type_translations');
        Schema::dropIfExists('soil_assessment_types');
    }
};
