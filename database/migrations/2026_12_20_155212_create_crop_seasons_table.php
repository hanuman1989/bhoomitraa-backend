<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * General crop-level season applicability. Mapping rows belong to the crop, so they cascade
     * with it, while a mapped season cannot be deleted.
     */
    public function up(): void
    {
        Schema::create('crop_seasons', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->unsignedBigInteger('crop_id');
            $table->unsignedBigInteger('season_id');
            $table->primary(['crop_id', 'season_id'], 'pk_crop_seasons');
            $table->index(['season_id', 'crop_id'], 'idx_crop_seasons_reverse');
            $table->foreign('crop_id', 'fk_crop_seasons_crop')
                ->references('id')->on('crops')->cascadeOnDelete();
            $table->foreign('season_id', 'fk_crop_seasons_season')
                ->references('id')->on('seasons')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crop_seasons');
    }
};
