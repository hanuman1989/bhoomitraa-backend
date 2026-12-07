<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soil_treatments', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 150)->unique();
            $table->string('treatment_type', 30);
            $table->string('application_timing', 30)->default('condition_based');
            $table->unsignedSmallInteger('application_days')->nullable();
            $table->boolean('requires_soil_test')->default(false);
            $table->boolean('requires_expert_review')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('verification_status', 20)->default('pending');
            $table->boolean('is_active')->default(false);
            $table->boolean('requested_is_active')->default(false);
            $table->string('setup_status', 20)->default('draft');
            $table->unsignedTinyInteger('completed_step')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['treatment_type', 'is_active', 'sort_order']);
            $table->index(['setup_status', 'is_active']);
            $table->index('verification_status');
        });
        Schema::create('soil_treatment_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('soil_treatment_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 10);
            $table->string('name');
            $table->string('short_description', 500)->nullable();
            $table->text('description');
            foreach (['benefits', 'application_guidance', 'precautions', 'expected_improvement'] as $field) {
                $table->text($field)->nullable();
            }
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['soil_treatment_id', 'locale']);
        });
        Schema::create('soil_treatment_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('soil_treatment_id')->constrained()->cascadeOnDelete();
            $table->string('image', 500);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['soil_treatment_id', 'sort_order']);
        });
        Schema::create('soil_problem_treatments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('soil_problem_id')->constrained()->restrictOnDelete();
            $table->foreignId('soil_treatment_id')->constrained()->restrictOnDelete();
            $table->string('recommendation_type', 20)->default('supportive');
            $table->json('allowed_evidence');
            $table->json('applicability_conditions')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('verification_status', 20)->default('pending');
            $table->boolean('is_active')->default(false);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['soil_problem_id', 'soil_treatment_id'], 'uq_soil_problem_treatment');
            $table->index(['soil_problem_id', 'is_active', 'sort_order'], 'idx_soil_problem_treatment_problem');
            $table->index(['soil_treatment_id', 'is_active'], 'idx_soil_problem_treatment_treatment');
        });
        Schema::create('soil_treatment_fertilizers', function (Blueprint $table): void {
            $table->foreignId('soil_treatment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fertilizer_id')->constrained()->restrictOnDelete();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->primary(['soil_treatment_id', 'fertilizer_id']);
            $table->index('fertilizer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soil_treatment_fertilizers');
        Schema::dropIfExists('soil_problem_treatments');
        Schema::dropIfExists('soil_treatment_images');
        Schema::dropIfExists('soil_treatment_translations');
        Schema::dropIfExists('soil_treatments');
    }
};
