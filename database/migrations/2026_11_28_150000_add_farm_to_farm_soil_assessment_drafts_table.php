<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Soil Assessment opened from the Farm Manager belongs to a farm, not a crop activity.
     * A draft has exactly one owner: an activity (Crop Timeline) or a farm (Farm Manager).
     * The new unique key allows one open farm-level draft per farm; activity drafts leave
     * `farm_id` NULL, so they never collide with it.
     */
    public function up(): void
    {
        Schema::table('farm_soil_assessment_drafts', function (Blueprint $table): void {
            $table->unsignedBigInteger('farm_crop_activity_id')->nullable()->change();
            $table->foreignId('farm_id')->nullable()->after('farm_crop_activity_id')->constrained()->cascadeOnDelete();
            $table->unique(['farm_id', 'active_slot'], 'uq_farm_soil_assessment_drafts_farm_open');
        });
    }

    public function down(): void
    {
        DB::table('farm_soil_assessment_drafts')->whereNull('farm_crop_activity_id')->delete();
        Schema::table('farm_soil_assessment_drafts', function (Blueprint $table): void {
            $table->dropUnique('uq_farm_soil_assessment_drafts_farm_open');
            $table->dropConstrainedForeignId('farm_id');
            $table->unsignedBigInteger('farm_crop_activity_id')->nullable(false)->change();
        });
    }
};
