<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertLegacyDataCanBeConverted();
        foreach (['varieties' => ['crop_variety_id', 'crop_varieties'], 'seasons' => ['season_id', 'seasons']] as $suffix => [$foreignKey, $master]) {
            Schema::create('fertilizer_recommendation_'.$suffix, function (Blueprint $table) use ($suffix, $foreignKey, $master): void {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->foreignId('fertilizer_recommendation_id');
                $table->foreign('fertilizer_recommendation_id', 'fk_fert_rec_'.$suffix.'_parent')->references('id')->on('fertilizer_recommendations')->cascadeOnDelete();
                $table->foreignId($foreignKey);
                $table->foreign($foreignKey, 'fk_fert_rec_'.$suffix.'_master')->references('id')->on($master)->restrictOnDelete();
                $table->primary(['fertilizer_recommendation_id', $foreignKey], 'pk_fert_rec_'.$suffix);
                $table->index($foreignKey, 'idx_fert_rec_'.$suffix.'_master');
            });
        }
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->string('variety_scope', 20)->default('all')->after('crop_id');
            $table->string('season_scope', 20)->default('all')->after('variety_scope');
            $table->boolean('is_verified')->default(false)->after('irrigation_condition');
            $table->boolean('is_active')->default(false)->change();
            $table->string('recommendation_type', 40)->default('general')->change();
            $table->index(['crop_id', 'recommendation_type', 'is_active'], 'idx_fert_rec_lookup');
        });
        DB::table('fertilizer_recommendations')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('fertilizer_recommendation_varieties')->insert(['fertilizer_recommendation_id' => $row->id, 'crop_variety_id' => $row->crop_variety_id]);
                DB::table('fertilizer_recommendation_seasons')->insert(['fertilizer_recommendation_id' => $row->id, 'season_id' => $row->season_id]);
                DB::table('fertilizer_recommendations')->where('id', $row->id)->update(['variety_scope' => 'specific', 'season_scope' => 'specific', 'is_verified' => false, 'is_active' => false]);
            }
        });
        $this->dropCheck('fertilizer_recommendations', 'chk_fert_rec_year');
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->dropForeign(['crop_variety_id']);
            $table->dropForeign(['season_id']);
            $table->dropForeign(['source_id']);
            $table->dropUnique('uq_fert_recommendations_reference');
            $table->dropIndex('idx_fert_recommendations_lookup');
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
                $table->dropIndex('fertilizer_recommendations_crop_variety_id_foreign');
                $table->dropIndex('fertilizer_recommendations_season_id_foreign');
                $table->dropIndex('fertilizer_recommendations_source_id_foreign');
            });
        }
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->dropColumn(['crop_variety_id', 'season_id', 'soil_condition', 'application_method', 'reference_code', 'source_id', 'reference_year', 'basal_dose_notes', 'top_dressing_notes', 'general_advisory', 'notes']);
        });
        $this->dropCheck('fertilizer_recommendation_nutrients', 'chk_fert_rec_quantity');
        Schema::table('fertilizer_recommendation_nutrients', function (Blueprint $table): void {
            $table->string('soil_status', 30)->default('general')->after('nutrient_code');
            /** The approved standards master does not exist yet; no invented foreign key. */
            $table->unsignedBigInteger('soil_test_standard_id')->nullable()->after('soil_status');
            $table->unique(['fertilizer_recommendation_id', 'nutrient_code', 'soil_status'], 'uq_fert_rec_nutrient_status');
        });
        Schema::table('fertilizer_recommendation_nutrients', function (Blueprint $table): void {
            $table->dropUnique('uq_fert_rec_nutrient');
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE fertilizer_recommendation_nutrients ADD CONSTRAINT chk_fert_rec_quantity CHECK (recommended_quantity >= 0)');
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $operation) {
                DB::unprepared('CREATE TRIGGER chk_fert_rec_quantity_'.strtolower($operation).' BEFORE '.$operation.' ON fertilizer_recommendation_nutrients FOR EACH ROW WHEN NEW.recommended_quantity < 0 BEGIN SELECT RAISE(ABORT, \'Nutrient quantity must be non-negative.\'); END');
            }
        }
    }

    private function dropCheck(string $table, string $name): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $mariaDb = str_contains(strtolower(DB::selectOne('SELECT VERSION() AS version')->version), 'mariadb');
            DB::statement('ALTER TABLE '.$table.($mariaDb ? ' DROP CONSTRAINT ' : ' DROP CHECK ').$name);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['insert', 'update'] as $operation) {
                DB::unprepared('DROP TRIGGER IF EXISTS '.$name.'_'.$operation);
            }
        }
    }

    /** Refuse data loss before any DDL, particularly on non-transactional MySQL DDL. */
    private function assertLegacyDataCanBeConverted(): void
    {
        foreach (Schema::getTables() as $table) {
            if (in_array($table['name'], ['fertilizer_recommendation_nutrients', 'fertilizer_recommendation_regions'], true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if (in_array($foreignKey['foreign_table'] ?? null, ['fertilizer_recommendations', 'fertilizer_recommendation_nutrients'], true)
                    && count($foreignKey['columns'] ?? []) === 1 && DB::table($table['name'])->whereNotNull($foreignKey['columns'][0])->exists()) {
                    throw new RuntimeException('Referenced legacy fertilizer recommendations require an explicit historical-data migration before this upgrade.');
                }
            }
        }
        DB::table('fertilizer_recommendations')->orderBy('id')->each(function (object $row): void {
            if ($row->crop_variety_id === null || $row->season_id === null
                || ! DB::table('crop_varieties')->where('id', $row->crop_variety_id)->where('crop_id', $row->crop_id)->exists()
                || ! DB::table('seasons')->where('id', $row->season_id)->exists()
                || $row->recommendation_type !== 'general' || ! in_array($row->region_scope, ['all', 'specific'], true)) {
                throw new RuntimeException('Legacy fertilizer recommendation '.$row->id.' has unknown or incompatible applicability. Resolve it explicitly before upgrading.');
            }
            foreach (['soil_condition', 'application_method', 'reference_code', 'reference_year', 'basal_dose_notes', 'top_dressing_notes', 'general_advisory', 'notes'] as $field) {
                if ($row->{$field} !== null && $row->{$field} !== '') {
                    throw new RuntimeException('Legacy fertilizer recommendation '.$row->id.' contains '.$field.'. Preserve and review this content before upgrading.');
                }
            }
            $regions = DB::table('fertilizer_recommendation_regions')->where('fertilizer_recommendation_id', $row->id)->pluck('region_id');
            if (($row->region_scope === 'specific' && $regions->isEmpty()) || ($row->region_scope === 'all' && $regions->isNotEmpty())
                || DB::table('regions')->whereIn('id', $regions)->where('region_type', '!=', 'district')->exists()) {
                throw new RuntimeException('Legacy fertilizer recommendation '.$row->id.' has incompatible region mappings.');
            }
        });
        if (DB::table('fertilizer_recommendation_nutrients')->where('nutrient_code', 'OC')->exists()) {
            throw new RuntimeException('Legacy organic-carbon targets require review before upgrading fertilizer recommendations.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This upgrade removes legacy scientific fields and supports multiple selections. Use a reviewed forward recovery or restore a pre-upgrade backup; automatic rollback would lose data.');
    }
};
