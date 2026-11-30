<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a farmer last used each required smart action on a crop activity. A row is written only
     * by the action's own save (for example Soil Assessment finalize), never when a dialog is opened.
     */
    public function up(): void
    {
        Schema::create('farm_crop_activity_smart_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_activity_id')->constrained()->cascadeOnDelete();
            $table->string('action', 50);
            $table->dateTime('used_at', 6);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['farm_crop_activity_id', 'action'], 'uq_farm_crop_activity_smart_actions_action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_crop_activity_smart_actions');
    }
};
