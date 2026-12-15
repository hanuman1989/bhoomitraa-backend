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

    public const CODES = ['N', 'P2O5', 'K2O', 'S', 'Zn', 'Fe', 'Mn', 'Cu', 'B', 'Mo', 'Cl', 'Ni', 'Ca', 'Mg', 'OC'];

    /** Organic carbon is a soil property, not a fertilizer nutrient dose. @return list<string> */
    public static function doseCodes(): array
    {
        return array_values(array_diff(self::CODES, ['OC']));
    }

    /** Display order of the nutrient groups; labels live in lang/{locale}/fertilizers.php. */
    public const GROUPS = ['primary', 'secondary', 'micronutrient', 'organic'];

    /**
     * The group of every nutrient code: the single definition, never stored in the database.
     *
     * @var array<string, string>
     */
    public const CODE_GROUPS = [
        'N' => 'primary', 'P2O5' => 'primary', 'K2O' => 'primary',
        'S' => 'secondary', 'Ca' => 'secondary', 'Mg' => 'secondary',
        'Zn' => 'micronutrient', 'Fe' => 'micronutrient', 'Mn' => 'micronutrient', 'Cu' => 'micronutrient',
        'B' => 'micronutrient', 'Mo' => 'micronutrient', 'Cl' => 'micronutrient', 'Ni' => 'micronutrient',
        'OC' => 'organic',
    ];

    public const CONTENT_UNITS = ['percent_ww', 'percent_wv', 'g_per_l'];

    /**
     * @param  list<string>|null  $codes
     * @return array{
     *     nutrient_codes: list<array<string, string>>,
     *     nutrient_groups: list<array{value: string, label: string}>,
     *     nutrients_by_group: array<string, list<array<string, string>>>
     * }
     */
    public static function options(?array $codes = null): array
    {
        $groups = array_map(static fn (string $group): array => [
            'value' => $group, 'label' => __('fertilizers.nutrient_groups.'.$group),
        ], self::GROUPS);
        $nutrients = array_map(static fn (string $code): array => [
            'value' => $code,
            'label' => __('fertilizers.nutrient_codes.'.$code),
            'group' => self::CODE_GROUPS[$code],
            'group_label' => __('fertilizers.nutrient_groups.'.self::CODE_GROUPS[$code]),
        ], array_values(array_intersect(self::CODES, $codes ?? self::CODES)));
        $byGroup = array_fill_keys(self::GROUPS, []);
        foreach ($nutrients as $nutrient) {
            $byGroup[$nutrient['group']][] = $nutrient;
        }

        return ['nutrient_codes' => $nutrients, 'nutrient_groups' => $groups, 'nutrients_by_group' => $byGroup];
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
