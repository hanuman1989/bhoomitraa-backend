<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Versioned soil type, colour and water behaviour of a farm area. A profile referenced by an
     * assessment is never updated: a changed answer creates a new version.
     */
    public function up(): void
    {
        Schema::create('farm_soil_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_id')->constrained()->restrictOnDelete();
            $table->string('area_scope', 20)->default('farm');
            $table->json('area_snapshot')->nullable();
            $table->string('soil_texture', 30)->nullable();
            $table->string('soil_color', 30)->nullable();
            $table->string('water_behavior', 30)->nullable();
            $table->string('source', 20)->default('farmer');
            $table->dateTime('recorded_at', 6);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['farm_id', 'area_scope', 'recorded_at'], 'idx_farm_soil_profiles_farm_scope_recorded');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_soil_profiles');
    }
};
