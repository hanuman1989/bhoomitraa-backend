<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\FertilizerRecommendationNutrientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class FertilizerRecommendationNutrient extends Model
{
    /** @use HasFactory<FertilizerRecommendationNutrientFactory> */
    use HasFactory;

    public const CODES = FertilizerNutrient::CODES;

    public const SOIL_STATUSES = ['general', 'low', 'medium', 'high', 'very_high', 'deficient', 'sufficient', 'excess'];

    /** Organic carbon is a soil property, not a fertilizer nutrient dose. @return list<string> */
    public static function doseCodes(): array
    {
        return array_values(array_diff(self::CODES, ['OC']));
    }

    /**
     * The initial dose contract supports only the shared kilogram/hectare codes.
     *
     * @return list<string>
     */
    public static function unitCodes(): array
    {
        return array_values(array_intersect(Fertilizer::UNIT_CODES, ['kg']));
    }

    /** @return list<string> */
    public static function areaUnitCodes(): array
    {
        return ['ha'];
    }

    /** @return array<string, array<string, mixed>> */
    public static function availableStandards(): array
    {
        $standards = [];
        foreach (config('soil_test_standards.standards', []) as $code => $standard) {
            if (is_string($code) && is_array($standard) && self::eligibleStandard($code, $standard)) {
                $standards[$code] = $standard;
            }
        }

        return $standards;
    }

    /** @param array<string, mixed> $standard */
    private static function eligibleStandard(string $code, array $standard): bool
    {
        if (strlen($code) > 100 || preg_match('/\A[a-z][a-z0-9_]*_v[1-9][0-9]*\z/', $code) !== 1
            || ($standard['is_verified'] ?? false) !== true || ($standard['is_active'] ?? false) !== true
            || array_diff(array_keys($standard), ['parameter_code', 'compatible_nutrient_codes', 'unit_code', 'reporting_basis', 'test_method', 'source', 'source_reference', 'review_notes', 'labels', 'is_verified', 'is_active', 'classification_ranges', 'applicability']) !== []) {
            return false;
        }
        $rules = [
            'parameter_code' => ['required', Rule::in(array_keys(config('soil_test.parameters')))],
            'compatible_nutrient_codes' => ['required', 'array', 'list', 'min:1'],
            'compatible_nutrient_codes.*' => ['required', Rule::in(self::doseCodes()), 'distinct'],
            'unit_code' => ['required', Rule::in(config('soil_test.units'))],
            'reporting_basis' => ['required', 'string', 'max:20'],
            'test_method' => ['required', 'string', 'max:150'],
            'source' => ['required', Rule::in(array_keys(config('soil_test_standards.sources', [])))],
            'source_reference' => ['required', 'string', 'max:1000'],
            'review_notes' => ['sometimes', 'required', 'string', 'max:2000'],
            'labels' => ['sometimes', 'array'], 'labels.en' => ['required_with:labels', 'string', 'max:200'],
            'labels.*' => ['required', 'string', 'max:200'],
            'classification_ranges' => ['required', 'array', 'list', 'min:1'],
            'classification_ranges.*' => ['required', 'array:status,min_value,max_value,min_operator,max_operator'],
            'classification_ranges.*.status' => ['required', Rule::in(array_diff(self::SOIL_STATUSES, ['general'])), 'distinct'],
            'classification_ranges.*.min_value' => ['present', 'nullable', 'numeric'],
            'classification_ranges.*.max_value' => ['present', 'nullable', 'numeric'],
            'classification_ranges.*.min_operator' => ['present', 'nullable', Rule::in(['>', '>='])],
            'classification_ranges.*.max_operator' => ['present', 'nullable', Rule::in(['<', '<='])],
            'applicability' => ['sometimes', 'array:crop_ids,crop_variety_ids,season_ids,region_ids,irrigation_conditions'],
            'applicability.irrigation_conditions' => ['sometimes', 'array', 'list'],
            'applicability.irrigation_conditions.*' => ['required', Rule::in(FertilizerRecommendation::IRRIGATION_CONDITIONS), 'distinct'],
        ];
        foreach (['crop_ids', 'crop_variety_ids', 'season_ids', 'region_ids'] as $field) {
            $rules['applicability.'.$field] = ['sometimes', 'array', 'list'];
            $rules['applicability.'.$field.'.*'] = ['required', 'integer', 'min:1', 'distinct'];
        }
        if (Validator::make($standard, $rules)->fails()) {
            return false;
        }
        $parameter = config('soil_test.parameters.'.$standard['parameter_code']);
        $reportingForms = $parameter['basis'] ?? [strtolower($parameter['symbol'] ?? '')];
        if (! in_array($standard['unit_code'], $parameter['units'], true)
            || ! in_array($standard['reporting_basis'], $parameter['standard_bases'] ?? [], true)
            || array_diff(array_map('strtolower', $standard['compatible_nutrient_codes']), $reportingForms) !== []) {
            return false;
        }
        if (Validator::make(config('soil_test_standards.sources.'.$standard['source'], []), [
            'title' => ['required', 'string'], 'url' => ['required', 'url:http,https'],
        ])->fails()) {
            return false;
        }
        $ranges = $standard['classification_ranges'];
        foreach ($ranges as $range) {
            if (($range['min_value'] === null) !== ($range['min_operator'] === null)
                || ($range['max_value'] === null) !== ($range['max_operator'] === null)) {
                return false;
            }
            foreach (['min_value', 'max_value'] as $bound) {
                if ($range[$bound] !== null && (! is_finite((float) $range[$bound]) || BigDecimal::of($range[$bound])->isLessThan(0))) {
                    return false;
                }
            }
        }
        usort($ranges, static function (array $left, array $right): int {
            if ($left['min_value'] === null || $right['min_value'] === null) {
                return $left['min_value'] === $right['min_value'] ? 0 : ($left['min_value'] === null ? -1 : 1);
            }

            return BigDecimal::of($left['min_value'])->compareTo($right['min_value']);
        });
        foreach ($ranges as $index => $range) {
            if ($range['min_value'] !== null && $range['max_value'] !== null) {
                $comparison = BigDecimal::of($range['min_value'])->compareTo($range['max_value']);
                if ($comparison > 0 || ($comparison === 0 && ($range['min_operator'] !== '>=' || $range['max_operator'] !== '<='))) {
                    return false;
                }
            }
            if ($index > 0) {
                $previous = $ranges[$index - 1];
                if ($previous['max_value'] === null || $range['min_value'] === null) {
                    return false;
                }
                $comparison = BigDecimal::of($previous['max_value'])->compareTo($range['min_value']);
                if ($comparison !== 0 || ($previous['max_operator'] === '<=') === ($range['min_operator'] === '>=')) {
                    return false;
                }
            }
        }

        $first = $ranges[0];
        $last = $ranges[array_key_last($ranges)];
        $maximum = $parameter['max'] ?? ($standard['unit_code'] === 'percent' ? 100 : config('soil_test.max_value'));
        if ($first['min_value'] !== null && (! BigDecimal::of($first['min_value'])->isZero() || $first['min_operator'] !== '>=')) {
            return false;
        }
        if ($last['max_value'] !== null && (BigDecimal::of($last['max_value'])->isLessThan($maximum)
            || (BigDecimal::of($last['max_value'])->isEqualTo($maximum) && $last['max_operator'] !== '<='))) {
            return false;
        }

        return true;
    }

    protected $fillable = ['nutrient_code', 'soil_status', 'soil_test_standard_code', 'recommended_quantity', 'unit_code', 'area_unit_code'];

    protected $attributes = ['soil_status' => 'general', 'soil_test_standard_code' => null];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['fertilizer_recommendation_id' => 'integer', 'recommended_quantity' => 'decimal:4'];
    }

    public function fertilizerRecommendation(): BelongsTo
    {
        return $this->belongsTo(FertilizerRecommendation::class);
    }
}
