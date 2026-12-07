<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('soil_problem_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('soil_problem_id')->constrained()->restrictOnDelete();
            $table->string('input_type', 20);
            $table->json('conditions');
            $table->string('evidence_status', 30)->default('suspected');
            $table->foreignId('source_id')->nullable()->constrained('knowledge_sources')->restrictOnDelete();
            $table->string('source_reference', 500)->nullable();
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('previous_rule_id')->nullable()->unique()->constrained('soil_problem_rules')->restrictOnDelete();
            $table->string('verification_status', 20)->default('pending');
            $table->boolean('is_active')->default(false);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['soil_problem_id', 'is_active'], 'idx_soil_problem_rules_problem');
            $table->index(['input_type', 'verification_status', 'is_active'], 'idx_soil_problem_rules_publication');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soil_problem_rules');
    }
};
