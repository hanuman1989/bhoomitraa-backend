<?php

namespace App\Models;

use Database\Factories\FertilizerNutrientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FertilizerNutrient extends Model
{
    /** @use HasFactory<FertilizerNutrientFactory> */
    use HasFactory;

    /** @return list<string> every nutrient code, in display order (config/soil_test.php) */
    public static function codes(): array
    {
        return array_keys(config('soil_test.fertilizers.nutrients'));
    }

    /** Organic carbon is a soil property, not a fertilizer nutrient dose. @return list<string> */
    public static function doseCodes(): array
    {
        return array_values(array_diff(self::codes(), config('soil_test.fertilizers.non_dose')));
    }

    /** @return list<string> */
    public static function contentUnits(): array
    {
        return config('soil_test.fertilizers.content_units');
    }

    /**
     * @param  list<string>|null  $codes
     * @return array{
     *     nutrient_codes: list<array<string, string>>,
     *     nutrient_groups: list<array{value: string, label: string}>,
     *     nutrients_by_group: array<string, list<array<string, string>>>,
     *     content_units: list<array{value: string, label: string}>
     * }
     */
    public static function options(?array $codes = null): array
    {
        $codeGroups = config('soil_test.fertilizers.nutrients');
        $groupCodes = config('soil_test.fertilizers.groups');
        $groups = array_map(static fn (string $group): array => [
            'value' => $group, 'label' => __('fertilizers.nutrient_groups.'.$group),
        ], $groupCodes);
        $nutrients = array_map(static fn (string $code): array => [
            'value' => $code,
            'label' => __('fertilizers.nutrient_codes.'.$code),
            'group' => $codeGroups[$code],
            'group_label' => __('fertilizers.nutrient_groups.'.$codeGroups[$code]),
        ], array_values(array_intersect(self::codes(), $codes ?? self::codes())));
        $byGroup = array_fill_keys($groupCodes, []);
        foreach ($nutrients as $nutrient) {
            $byGroup[$nutrient['group']][] = $nutrient;
        }
        $contentUnits = array_map(static fn (string $unit): array => [
            'value' => $unit, 'label' => __('fertilizers.content_units.'.$unit),
        ], self::contentUnits());

        return ['nutrient_codes' => $nutrients, 'nutrient_groups' => $groups, 'nutrients_by_group' => $byGroup,
            'content_units' => $contentUnits];
    }

    protected $fillable = ['nutrient_code', 'content_value', 'content_unit_code'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['fertilizer_id' => 'integer', 'content_value' => 'decimal:4'];
    }

    public function fertilizer(): BelongsTo
    {
        return $this->belongsTo(Fertilizer::class);
    }

    public function hasExternalReferences(): bool
    {
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if (($foreignKey['foreign_table'] ?? null) === 'fertilizer_nutrients' && ($foreignKey['foreign_columns'] ?? []) === ['id']
                    && count($foreignKey['columns'] ?? []) === 1 && DB::table($table['name'])->where($foreignKey['columns'][0], $this->id)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
