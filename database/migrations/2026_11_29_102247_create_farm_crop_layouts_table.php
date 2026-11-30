<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The farmer's accepted Field Layout & Spacing plan: one per crop cycle, a copy that later master edits never change. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farm_crop_layouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_cycle_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('crop_field_layout_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->string('layout_type', 50);
            $table->string('farming_type', 40)->nullable();
            $table->string('growing_system', 40)->nullable();
            $table->unsignedSmallInteger('configuration_version')->default(1);
            $table->json('configuration');
            $table->json('calculation_result');
            $table->json('context_snapshot');
            $table->text('notes')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_crop_layouts');
    }
};
