<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seeds', fn (Blueprint $table) => $table->index(['crop_id', 'crop_variety_id', 'is_active']));
        if (Schema::hasIndex('seeds', 'seeds_crop_id_foreign')) {
            Schema::table('seeds', fn (Blueprint $table) => $table->dropIndex('seeds_crop_id_foreign'));
        }
        foreach ($this->checks() as $name => $expression) {
            if (DB::getDriverName() === 'sqlite') {
                $condition = preg_replace('/\b(thousand_unit_weight_g|germination_reference_pct)\b/', 'NEW.$1', $expression);
                foreach (['INSERT', 'UPDATE'] as $operation) {
                    DB::unprepared('CREATE TRIGGER '.$name.'_'.strtolower($operation).' BEFORE '.$operation.
                        " ON seeds FOR EACH ROW WHEN NOT ($condition) BEGIN SELECT RAISE(ABORT, 'Invalid seed property.'); END");
                }
            } else {
                DB::statement("ALTER TABLE seeds ADD CONSTRAINT $name CHECK ($expression)");
            }
        }
    }

    public function down(): void
    {
        foreach ($this->checks() as $name => $expression) {
            if (DB::getDriverName() === 'sqlite') {
                foreach (['insert', 'update'] as $operation) {
                    DB::unprepared("DROP TRIGGER IF EXISTS {$name}_{$operation}");
                }
            } else {
                $clause = DB::connection()->isMaria() ? 'CONSTRAINT' : 'CHECK';
                DB::statement("ALTER TABLE seeds DROP $clause $name");
            }
        }
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('seeds', fn (Blueprint $table) => $table->index('crop_id', 'seeds_crop_id_foreign'));
        }
        Schema::table('seeds', fn (Blueprint $table) => $table->dropIndex(['crop_id', 'crop_variety_id', 'is_active']));
    }

    /** @return array<string, string> */
    private function checks(): array
    {
        return ['chk_seeds_thousand_unit_weight' => 'thousand_unit_weight_g IS NULL OR thousand_unit_weight_g > 0',
            'chk_seeds_germination_pct' => 'germination_reference_pct IS NULL OR (germination_reference_pct > 0 AND germination_reference_pct <= 100)'];
    }
};
