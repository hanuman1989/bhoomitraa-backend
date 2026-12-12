<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farm_crop_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_cycle_id')->constrained('farm_crop_cycles')->restrictOnDelete();
            $table->foreignId('activity_id')->nullable()->constrained('farm_crop_activities')->restrictOnDelete();
            $table->string('image', 500);
            $table->date('photo_date');
            $table->text('notes')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['farm_crop_cycle_id', 'photo_date']);
            $table->index(['activity_id', 'photo_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_crop_photos');
    }
};
