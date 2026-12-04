<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $materials = ['seed', 'seedling', 'sapling', 'grafted_sapling', 'tissue_culture_plant', 'cutting', 'rooted_cutting',
            'sucker', 'runner', 'slip', 'vine_cutting', 'tuber', 'bulb', 'corm', 'clove', 'rhizome', 'sett', 'spawn'];
        DB::transaction(function () use ($materials): void {
            DB::table('seeds')->where('material_type', 'grafted_plant')->update(['material_type' => 'grafted_sapling']);
            foreach (['seeds' => 'default_unit_code', 'farm_crop_cycles' => 'seed_quantity_unit'] as $table => $column) {
                DB::table($table)->whereIn($column, ['piece', 'plant'])->update([$column => 'count']);
            }
            foreach (['material_type' => $materials, 'treatment_status' => ['untreated', 'treated', 'unknown'],
                'default_unit_code' => ['g', 'kg', 'quintal', 'count']] as $column => $allowed) {
                if (DB::table('seeds')->whereNotNull($column)->whereNotIn($column, $allowed)->exists()) {
                    throw new RuntimeException('Unmapped seed registry values require review: '.$column);
                }
            }
            foreach (['seed_source' => ['catalogue', 'farm_saved', 'local', 'other', 'unknown'],
                'seed_quantity_unit' => ['g', 'kg', 'quintal', 'count']] as $column => $allowed) {
                if (DB::table('farm_crop_cycles')->whereNotNull($column)->whereNotIn($column, $allowed)->exists()) {
                    throw new RuntimeException('Unmapped crop seed values require review: '.$column);
                }
            }
            $weightMaterials = ['seed', 'tuber', 'bulb', 'corm', 'clove', 'rhizome', 'sett'];
            if (DB::table('seeds')->where(function (Builder $query) use ($weightMaterials): void {
                $query->whereIn('material_type', $weightMaterials)->where('default_unit_code', 'count');
            })->orWhere(function (Builder $query) use ($weightMaterials): void {
                $query->whereNotIn('material_type', $weightMaterials)->where(function (Builder $query): void {
                    $query->where('default_unit_code', '!=', 'count')->orWhereNotNull('thousand_unit_weight_g');
                });
            })->exists()) {
                throw new RuntimeException('Seed material and quantity basis require review before continuing.');
            }
        });
    }

    public function down(): void
    {
        /** Original codes cannot be recovered without a backup; normalization is intentionally preserved. */
    }
};
