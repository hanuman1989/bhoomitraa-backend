<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soil_problems', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 150)->unique();
            $table->string('problem_type', 30);
            $table->string('image', 500)->nullable();
            $table->string('default_priority', 20)->default('medium');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('verification_status', 20)->default('pending');
            $table->boolean('is_active')->default(false);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['problem_type', 'is_active', 'sort_order']);
        });
        Schema::create('soil_problem_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('soil_problem_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 10);
            $table->string('name');
            $table->string('short_description', 500)->nullable();
            $table->text('description');
            foreach (['possible_causes', 'crop_impact', 'identification_signs', 'confirmation_guidance'] as $field) {
                $table->text($field)->nullable();
            }
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['soil_problem_id', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soil_problem_translations');
        Schema::dropIfExists('soil_problems');
    }
};
