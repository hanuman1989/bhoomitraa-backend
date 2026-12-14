<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The soil test standards this migration was written against, as the former config files
     * (soil_test_standards and its archive) defined them: the only verified and active ones,
     * nitrogen and potassium, under their versioned (n_v1) and parameter (nitrogen) codes. Fixed
     * here, so the migration never depends on configuration that no longer exists.
     */
    private const STANDARDS = [
        'n_v1' => self::NITROGEN,
        'k_v1' => self::POTASSIUM,
        'nitrogen' => self::NITROGEN,
        'potassium' => self::POTASSIUM,
    ];

    private const NITROGEN = [
        'compatible_nutrient_codes' => ['N'], 'test_method' => 'alkaline_permanganate', 'is_verified' => true, 'is_active' => true,
        'classification_ranges' => [
            ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<'],
            ['status' => 'medium', 'min_value' => 280, 'min_operator' => '>=', 'max_value' => 560, 'max_operator' => '<='],
            ['status' => 'high', 'min_value' => 560, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
        ],
    ];

    private const POTASSIUM = [
        'compatible_nutrient_codes' => ['K2O'], 'test_method' => 'neutral_ammonium_acetate', 'is_verified' => true, 'is_active' => true,
        'classification_ranges' => [
            ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 108, 'max_operator' => '<'],
            ['status' => 'medium', 'min_value' => 108, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<='],
            ['status' => 'high', 'min_value' => 280, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
        ],
    ];

    /** Deploy with recommendation writes paused; MySQL schema changes commit separately. */
    public function up(): void
    {
        if (! Schema::hasColumn('fertilizer_recommendations', 'recommendation_type')) {
            return;
        }
        DB::transaction(function (): void {
            $records = DB::table('fertilizer_recommendations')->orderBy('id')->lockForUpdate()->get();
            if ($records->isEmpty()) {
                return;
            }
            $nutrients = DB::table('fertilizer_recommendation_nutrients')->orderBy('id')->lockForUpdate()->get()->groupBy('fertilizer_recommendation_id');
            $mappings = [];
            foreach (['varieties' => 'crop_variety_id', 'seasons' => 'season_id', 'regions' => 'region_id'] as $relation => $field) {
                $mappings[$relation] = DB::table('fertilizer_recommendation_'.$relation)->orderBy($field)->get()->groupBy('fertilizer_recommendation_id');
            }
            $contexts = [];
            $plans = [];
            $groups = [];
            foreach ($records as $record) {
                if (! in_array($record->recommendation_type, ['general', 'soil_test_based'], true)) {
                    throw new RuntimeException('Review unknown recommendation type on fertilizer recommendation '.$record->id.'. No records were changed.');
                }
                $context = [(int) $record->crop_id, $record->irrigation_condition];
                foreach (['varieties' => ['variety_scope', 'crop_variety_id'], 'seasons' => ['season_scope', 'season_id'], 'regions' => ['region_scope', 'region_id']] as $relation => [$scope, $field]) {
                    $ids = ($mappings[$relation][$record->id] ?? collect())->pluck($field)->map(static fn (mixed $id): int => (int) $id)->sort()->values()->all();
                    if (! in_array($record->{$scope}, ['all', 'specific'], true) || (($record->{$scope} === 'all') !== ($ids === []))) {
                        throw new RuntimeException('Review invalid applicability on fertilizer recommendation '.$record->id.'. No records were changed.');
                    }
                    $context[$relation] = ['scope' => $record->{$scope}, 'ids' => $ids];
                }
                $contexts[$record->id] = $context;
                $groups[json_encode($context, JSON_THROW_ON_ERROR)][] = $record;
                $plans[$record->id] = [];
                $rows = $nutrients[$record->id] ?? collect();
                $combined = $rows->contains(static fn (object $row): bool => $row->soil_status === 'general')
                    && $rows->contains(static fn (object $row): bool => $row->soil_status !== 'general');
                if ($combined && ($record->is_verified || $record->is_active)) {
                    throw new RuntimeException('Combined legacy fertilizer guidance '.$record->id.' requires fresh verification before migration.');
                }
                foreach ($nutrients[$record->id] ?? [] as $row) {
                    if (($row->soil_status === 'general' && $row->soil_test_standard_code !== null)
                        || ($row->soil_status !== 'general' && $row->soil_test_standard_code === null)
                        || (! $combined && (($record->recommendation_type === 'general' && $row->soil_status !== 'general')
                            || ($record->recommendation_type === 'soil_test_based' && $row->soil_status === 'general')))) {
                        throw new RuntimeException('Review inconsistent nutrient guidance on fertilizer recommendation '.$record->id.'. No records were changed.');
                    }
                    $plans[$record->id][$row->nutrient_code.':'.$row->soil_status] = [$row->soil_test_standard_code, (string) $row->recommended_quantity, $row->unit_code, $row->area_unit_code];
                }
                ksort($plans[$record->id]);
            }
            $merges = [];
            $mergedIds = [];
            foreach ($groups as $group) {
                if (count($group) < 2) {
                    continue;
                }
                $ids = array_column($group, 'id');
                if (count($group) !== 2 || count(array_unique(array_column($group, 'recommendation_type'))) !== 2) {
                    throw new RuntimeException('Conflicting fertilizer recommendation applicability: '.implode(', ', $ids).'. Review these records before migration.');
                }
                $combined = [];
                $standards = [];
                $units = [];
                foreach ($group as $record) {
                    foreach ($nutrients[$record->id] ?? [] as $row) {
                        $key = $row->nutrient_code.':'.$row->soil_status;
                        if ($row->soil_status !== 'general') {
                            $standard = self::STANDARDS[$row->soil_test_standard_code] ?? [];
                            $restrictions = $standard['applicability'] ?? [];
                            $compatible = in_array($row->nutrient_code, $standard['compatible_nutrient_codes'] ?? [], true)
                                && ($standard['is_verified'] ?? false) === true && ($standard['is_active'] ?? false) === true
                                && ! empty($standard['test_method'])
                                && in_array($row->soil_status, array_column($standard['classification_ranges'] ?? [], 'status'), true)
                                && array_diff(array_keys($restrictions), ['crop_ids', 'crop_variety_ids', 'season_ids', 'region_ids', 'irrigation_conditions']) === []
                                && (($restrictions['crop_ids'] ?? []) === [] || in_array($record->crop_id, $restrictions['crop_ids']))
                                && (($restrictions['irrigation_conditions'] ?? []) === [] || in_array($record->irrigation_condition, $restrictions['irrigation_conditions'], true));
                            foreach (['varieties' => 'crop_variety_ids', 'seasons' => 'season_ids', 'regions' => 'region_ids'] as $relation => $field) {
                                if (($restrictions[$field] ?? []) !== [] && ($contexts[$record->id][$relation]['scope'] !== 'specific'
                                    || array_diff($contexts[$record->id][$relation]['ids'], $restrictions[$field]) !== [])) {
                                    $compatible = false;
                                }
                            }
                            if (! $compatible) {
                                throw new RuntimeException('Review incompatible standard '.$row->soil_test_standard_code.' on fertilizer recommendations '.implode(', ', $ids).'. No guidance was merged.');
                            }
                        }
                        if (isset($combined[$key]) || (isset($units[$row->nutrient_code]) && $units[$row->nutrient_code] !== [$row->unit_code, $row->area_unit_code])
                            || ($row->soil_status !== 'general' && isset($standards[$row->nutrient_code]) && $standards[$row->nutrient_code] !== $row->soil_test_standard_code)) {
                            throw new RuntimeException('Conflicting nutrient guidance on fertilizer recommendations '.implode(', ', $ids).'. No guidance was overwritten.');
                        }
                        $combined[$key] = true;
                        $units[$row->nutrient_code] = [$row->unit_code, $row->area_unit_code];
                        if ($row->soil_status !== 'general') {
                            $standards[$row->nutrient_code] = $row->soil_test_standard_code;
                        }
                    }
                }
                $childIds = $nutrients->only($ids)->flatten(1)->pluck('id')->all();
                foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
                    if (in_array($table['name'], ['fertilizer_recommendation_nutrients', 'fertilizer_recommendation_varieties', 'fertilizer_recommendation_seasons', 'fertilizer_recommendation_regions'], true)) {
                        continue;
                    }
                    foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                        $targetIds = match ($foreignKey['foreign_table'] ?? null) {
                            'fertilizer_recommendations' => $ids,
                            'fertilizer_recommendation_nutrients' => $childIds,
                            default => [],
                        };
                        if ($targetIds !== [] && ($foreignKey['foreign_columns'] ?? []) === ['id'] && count($foreignKey['columns']) === 1
                            && DB::table($table['name'])->whereIn($foreignKey['columns'][0], $targetIds)->exists()) {
                            throw new RuntimeException('Historical references protect fertilizer recommendations '.implode(', ', $ids).' in '.$table['name'].'. A reviewed preservation strategy is required.');
                        }
                    }
                    foreach (Schema::getColumns($table['name']) as $column) {
                        if (! str_contains($column['name'], 'snapshot') && ! str_contains($column['name'], 'conditions')) {
                            continue;
                        }
                        $snapshots = DB::table($table['name'])->select($column['name'])
                            ->whereRaw(DB::connection()->getQueryGrammar()->wrap($column['name'])." LIKE ? ESCAPE '!'", ['%fertilizer!_recommendation%'])->cursor();
                        foreach ($snapshots as $snapshot) {
                            $decoded = json_decode($snapshot->{$column['name']}, true);
                            $pending = [$decoded];
                            $recognized = false;
                            $protected = json_last_error() !== JSON_ERROR_NONE;
                            while ($pending !== []) {
                                $node = array_pop($pending);
                                if (! is_array($node)) {
                                    continue;
                                }
                                foreach ($node as $key => $value) {
                                    $targetIds = match ($key) {
                                        'fertilizer_recommendation_id' => $ids,
                                        'fertilizer_recommendation_nutrient_id' => $childIds,
                                        default => null,
                                    };
                                    if ($targetIds !== null) {
                                        $recognized = true;
                                        $protected = $protected || ($value !== null && (! is_scalar($value) || in_array((int) $value, $targetIds)));
                                    } elseif ($key === 'fertilizer_recommendation' && is_array($value) && array_key_exists('id', $value)) {
                                        $recognized = true;
                                        $protected = $protected || ($value['id'] !== null && (! is_scalar($value['id']) || in_array((int) $value['id'], $ids)));
                                        $children = $value['nutrients'] ?? [];
                                        if (! is_array($children)) {
                                            $protected = true;
                                        } else {
                                            foreach ($children as $nutrient) {
                                                $protected = $protected || (isset($nutrient['id']) && (! is_scalar($nutrient['id']) || in_array((int) $nutrient['id'], $childIds)));
                                            }
                                        }
                                    }
                                    if (is_array($value)) {
                                        $pending[] = $value;
                                    }
                                }
                            }
                            if (! $recognized || $protected) {
                                throw new RuntimeException('Review historical fertilizer references in '.$table['name'].'.'.$column['name'].' before consolidating recommendations '.implode(', ', $ids).'. Snapshots were preserved.');
                            }
                        }
                    }
                }
                $merges[] = $ids;
                $mergedIds = [...$mergedIds, ...$ids];
            }
            $moreSpecific = static function (object $left, object $right) use ($contexts): bool {
                if ($left->crop_id !== $right->crop_id || ($right->irrigation_condition !== null && $left->irrigation_condition !== $right->irrigation_condition)) {
                    return false;
                }
                $strict = $right->irrigation_condition === null && $left->irrigation_condition !== null;
                foreach (['varieties', 'seasons', 'regions'] as $relation) {
                    $a = $contexts[$left->id][$relation];
                    $b = $contexts[$right->id][$relation];
                    if ($b['scope'] === 'all') {
                        $strict = $strict || $a['scope'] === 'specific';
                    } elseif ($a['scope'] !== 'specific' || array_diff($a['ids'], $b['ids']) !== []) {
                        return false;
                    } else {
                        $strict = $strict || count($a['ids']) < count($b['ids']);
                    }
                }

                return $strict;
            };
            $active = $records->filter(static fn (object $record): bool => $record->is_active && $record->is_verified && ! in_array($record->id, $mergedIds))->values();
            foreach ($active as $index => $left) {
                foreach ($active->slice($index + 1) as $right) {
                    if ($left->crop_id !== $right->crop_id || ($left->irrigation_condition !== null && $right->irrigation_condition !== null && $left->irrigation_condition !== $right->irrigation_condition)) {
                        continue;
                    }
                    foreach (['varieties', 'seasons', 'regions'] as $relation) {
                        $a = $contexts[$left->id][$relation];
                        $b = $contexts[$right->id][$relation];
                        if ($a['scope'] === 'specific' && $b['scope'] === 'specific' && array_intersect($a['ids'], $b['ids']) === []) {
                            continue 2;
                        }
                    }
                    if ((! $moreSpecific($left, $right) && ! $moreSpecific($right, $left)) || $plans[$left->id] === $plans[$right->id]) {
                        throw new RuntimeException('Ambiguous active fertilizer recommendations '.$left->id.', '.$right->id.'. Review publication before removing recommendation_type.');
                    }
                }
            }
            foreach ($merges as [$survivor, $removed]) {
                DB::table('fertilizer_recommendation_nutrients')->where('fertilizer_recommendation_id', $removed)->update(['fertilizer_recommendation_id' => $survivor]);
                DB::table('fertilizer_recommendations')->where('id', $survivor)->update(['is_verified' => false, 'is_active' => false, 'updated_at' => now()->format('Y-m-d H:i:s.u')]);
                DB::table('fertilizer_recommendations')->where('id', $removed)->delete();
            }
        });
        if (! Schema::hasIndex('fertilizer_recommendations', 'idx_fert_rec_crop_active')) {
            Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
                $table->index(['crop_id', 'is_active'], 'idx_fert_rec_crop_active');
            });
        }
        if (Schema::hasIndex('fertilizer_recommendations', 'idx_fert_rec_lookup')) {
            Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
                $table->dropIndex('idx_fert_rec_lookup');
            });
        }
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->dropColumn('recommendation_type');
        });
    }

    public function down(): void
    {
        $types = [];
        foreach (DB::table('fertilizer_recommendations')->orderBy('id')->get(['id']) as $record) {
            $statuses = DB::table('fertilizer_recommendation_nutrients')->where('fertilizer_recommendation_id', $record->id)->pluck('soil_status');
            if ($statuses->isEmpty() || ($statuses->contains('general') && $statuses->contains(static fn (string $status): bool => $status !== 'general'))) {
                throw new RuntimeException('Combined or empty fertilizer guidance cannot be restored to a parent type without a reviewed preservation strategy. Use forward recovery.');
            }
            $types[$record->id] = $statuses->contains('general') ? 'general' : 'soil_test_based';
        }
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->string('recommendation_type', 40)->default('general');
        });
        foreach ($types as $id => $type) {
            DB::table('fertilizer_recommendations')->where('id', $id)->update(['recommendation_type' => $type]);
        }
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->index(['crop_id', 'recommendation_type', 'is_active'], 'idx_fert_rec_lookup');
            $table->dropIndex('idx_fert_rec_crop_active');
        });
    }
};
