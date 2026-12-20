<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Farmer crops no longer link to the seed master; the seed calculator owns seed use. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farm_crop_cycles', fn (Blueprint $table) => $table->dropForeign(['seed_id']));
        if (Schema::hasIndex('farm_crop_cycles', 'farm_crop_cycles_seed_id_foreign')) {
            Schema::table('farm_crop_cycles', fn (Blueprint $table) => $table->dropIndex('farm_crop_cycles_seed_id_foreign'));
        }
        Schema::table('farm_crop_cycles', fn (Blueprint $table) => $table->dropColumn(
            ['seed_id', 'seed_source', 'seed_quantity', 'seed_quantity_unit', 'seed_notes']));
    }

    public function down(): void
    {
        /** Structure only; dropped seed values cannot be restored without a backup. */
        Schema::table('farm_crop_cycles', function (Blueprint $table): void {
            $table->foreignId('seed_id')->nullable()->after('season_id')->constrained()->restrictOnDelete();
            $table->string('seed_source', 30)->nullable()->after('seed_id');
            $table->decimal('seed_quantity', 14, 4)->nullable()->after('seed_source');
            $table->string('seed_quantity_unit', 20)->nullable()->after('seed_quantity');
            $table->text('seed_notes')->nullable()->after('seed_quantity_unit');
        });
    }
};
