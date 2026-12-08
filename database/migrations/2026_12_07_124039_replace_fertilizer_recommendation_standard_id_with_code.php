<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('fertilizer_recommendation_nutrients')->whereNotNull('soil_test_standard_id')->exists()) {
            throw new RuntimeException('Existing soil_test_standard_id values need a verified mapping to versioned configuration codes before this migration. No references have been removed.');
        }
        foreach (Schema::getForeignKeys('fertilizer_recommendation_nutrients') as $foreignKey) {
            if (in_array('soil_test_standard_id', $foreignKey['columns'], true)) {
                Schema::table('fertilizer_recommendation_nutrients', function (Blueprint $table) use ($foreignKey): void {
                    $table->dropForeign(DB::getDriverName() === 'sqlite' ? $foreignKey['columns'] : $foreignKey['name']);
                });
            }
        }
        Schema::table('fertilizer_recommendation_nutrients', function (Blueprint $table): void {
            $table->string('soil_test_standard_code', 100)->nullable()->after('soil_status');
            $table->dropColumn('soil_test_standard_id');
        });
        $this->restoreSqliteQuantityConstraint();
    }

    public function down(): void
    {
        if (DB::table('fertilizer_recommendation_nutrients')->whereNotNull('soil_test_standard_code')->exists()) {
            throw new RuntimeException('Versioned standard codes cannot be converted to legacy IDs without a verified mapping. Use reviewed forward recovery.');
        }
        Schema::table('fertilizer_recommendation_nutrients', function (Blueprint $table): void {
            $table->unsignedBigInteger('soil_test_standard_id')->nullable()->after('soil_status');
            $table->dropColumn('soil_test_standard_code');
        });
        $this->restoreSqliteQuantityConstraint();
    }

    /** SQLite foreign-key alterations rebuild tables and remove their check triggers. */
    private function restoreSqliteQuantityConstraint(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }
        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared('CREATE TRIGGER IF NOT EXISTS chk_fert_rec_quantity_'.strtolower($operation).' BEFORE '.$operation.' ON fertilizer_recommendation_nutrients FOR EACH ROW WHEN NEW.recommended_quantity < 0 BEGIN SELECT RAISE(ABORT, \'Nutrient quantity must be non-negative.\'); END');
        }
    }
};
