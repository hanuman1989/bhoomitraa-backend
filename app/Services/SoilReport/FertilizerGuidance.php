<?php

namespace App\Services\SoilReport;

use App\Helpers\AreaHelper;
use App\Models\FarmCropCycle;
use App\Models\Fertilizer;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Models\SoilTestResult;
use App\Models\SoilTestStandardRange;
use App\Services\Fertilizer\FertilizerRecommendationService;
use App\Services\SoilTest\SoilTestParameters;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * How much of each nutrient, and of which product, for one crop cycle (§3.2, §3.3).
 *
 * The recommendation is the active, verified one for the crop that applies to the cycle's variety,
 * season, state and irrigation; the most specific wins (variety, then season, then state, then
 * irrigation; then the one listing fewer values; then the lowest id). A nutrient's quantity is its
 * level row when the soil test rates the nutrient's standard, else its General row. Product amounts
 * are worked out for `percent_ww` only; other nutrients in a product are listed, never subtracted.
 */
final class FertilizerGuidance
{
    public function __construct(private SoilTestRating $rating, private FertilizerRecommendationService $recommendations) {}

    /**
     * @param  Collection<string, SoilTestResult>|null  $results  the soil test's confirmed results by parameter, null without a soil test
     * @param  array<string, array<string, mixed>>  $ratings  the soil test section's ratings by parameter
     * @return array<string, mixed>
     */
    public function forCycle(FarmCropCycle $cycle, ?Collection $results, array $ratings): array
    {
        $area = $this->areaInHectares($cycle);
        $recommendation = $this->recommendation($cycle);
        if ($recommendation === null) {
            return ['status' => 'no_recommendation', 'recommendation_id' => null, 'area' => $area, 'nutrients' => []];
        }
        $soilTests = $this->recommendations->soilTests();
        $rows = $recommendation->nutrients->groupBy('nutrient_code');
        $codes = array_values(array_intersect(array_keys(config('soil_test.fertilizers.nutrients')), $rows->keys()->all()));
        $products = $this->products($codes);

        return ['status' => 'ok', 'recommendation_id' => $recommendation->id, 'area' => $area,
            'nutrients' => array_map(fn (string $code): array => $this->nutrient($code, $rows[$code], $soilTests[$code] ?? null,
                $results, $ratings, $cycle->farm->state_id, $products, $area['hectares']), $codes)];
    }

    /** The most specific applicable recommendation, or null. */
    public function recommendation(FarmCropCycle $cycle): ?FertilizerRecommendation
    {
        $irrigation = $cycle->recommendationConditions()['irrigation_condition'];
        $stateId = $cycle->farm->state_id;
        $applies = fn (string $scope, Collection $selected, ?int $id): bool => $scope === 'all' || ($id !== null && $selected->contains('id', $id));

        return FertilizerRecommendation::query()->where('crop_id', $cycle->crop_id)->where('is_active', true)->where('is_verified', true)
            ->with(['varieties:id', 'seasons:id', 'regions:id', 'nutrients'])->orderBy('id')->get()
            ->filter(fn (FertilizerRecommendation $rec): bool => $applies($rec->variety_scope, $rec->varieties, $cycle->crop_variety_id)
                && $applies($rec->season_scope, $rec->seasons, $cycle->season_id)
                && $applies($rec->region_scope, $rec->regions, $stateId)
                && ($rec->irrigation_condition === null || $rec->irrigation_condition === $irrigation))
            ->sortBy([
                fn (FertilizerRecommendation $a, FertilizerRecommendation $b): int => self::specificity($b) <=> self::specificity($a),
                fn (FertilizerRecommendation $a, FertilizerRecommendation $b): int => self::listed($a) <=> self::listed($b),
                fn (FertilizerRecommendation $a, FertilizerRecommendation $b): int => $a->id <=> $b->id,
            ])->first();
    }

    /** @return list<int> variety, season, state, irrigation: 1 when specific */
    private static function specificity(FertilizerRecommendation $rec): array
    {
        return [(int) ($rec->variety_scope === 'specific'), (int) ($rec->season_scope === 'specific'),
            (int) ($rec->region_scope === 'specific'), (int) ($rec->irrigation_condition !== null)];
    }

    private static function listed(FertilizerRecommendation $rec): int
    {
        return $rec->varieties->count() + $rec->seasons->count() + $rec->regions->count();
    }

    /**
     * @param  Collection<int, FertilizerRecommendationNutrient>  $rows
     * @param  array<string, mixed>|null  $soilTest  the nutrient's entry of FertilizerRecommendationService::soilTests()
     * @param  Collection<string, SoilTestResult>|null  $results
     * @param  array<string, array<string, mixed>>  $ratings
     * @param  array<string, list<Fertilizer>>  $products
     * @return array<string, mixed>
     */
    private function nutrient(string $code, Collection $rows, ?array $soilTest, ?Collection $results, array $ratings, ?int $stateId,
        array $products, ?string $hectares): array
    {
        $basis = $this->basis($rows, $soilTest, $results, $ratings, $stateId);
        $row = $basis['row'];
        unset($basis['row']);
        $basis['label'] = $basis['code'] === 'soil_test'
            ? __('soil_report.quantity_from_test', ['nutrient' => self::shortLabel($code), 'level' => $basis['level']['label']])
            : __('soil_report.general_amount');
        $perHa = BigDecimal::of((string) $row->recommended_quantity);
        $forField = $hectares === null ? null : $perHa->multipliedBy($hectares);
        $units = self::units($row);
        $listed = array_map(fn (Fertilizer $fertilizer): array => $this->product($fertilizer, $code, $perHa, $forField, $units), $products[$code] ?? []);

        return [
            'code' => $code,
            'label' => __("fertilizers.nutrient_codes.$code"),
            'short_label' => self::shortLabel($code),
            'state' => $listed === [] ? 'no_product' : 'ok',
            'message' => $listed === [] ? __('soil_report.no_product') : null,
            'per_ha' => self::round($perHa, 'nutrient'),
            'for_field' => $forField === null ? null : self::round($forField, 'nutrient'),
            ...$units,
            'basis' => $basis,
            'products' => $listed,
        ];
    }

    /**
     * The row used and why: `soil_test` with the standard and level, or `general` with the reason.
     *
     * @param  Collection<int, FertilizerRecommendationNutrient>  $rows
     * @param  array<string, mixed>|null  $soilTest
     * @param  Collection<string, SoilTestResult>|null  $results
     * @param  array<string, array<string, mixed>>  $ratings
     * @return array<string, mixed>
     */
    private function basis(Collection $rows, ?array $soilTest, ?Collection $results, array $ratings, ?int $stateId): array
    {
        $general = $rows->firstWhere('soil_status', FertilizerRecommendationNutrient::GENERAL);
        $standard = ($soilTest['available'] ?? false) ? SoilTestParameters::standard($soilTest['standard']['code']) : null;
        $generalBasis = fn (string $reason, ?array $rating = null): array => ['code' => 'general', 'reason' => $reason,
            'reason_label' => __("soil_report.quantity_reasons.$reason"), 'parameter_code' => $standard?->parameter_code,
            'standard_code' => $standard?->code, 'level' => null, 'same_standard_as_soil_test' => null, 'row' => $general,
            ...($rating === null ? [] : ['rating_state' => $rating['state'], 'rating_reason' => $rating['reason']])];
        if ($results === null) {
            return $generalBasis('no_soil_test');
        }
        if ($standard === null) {
            return $generalBasis('no_standard');
        }
        $parameter = $standard->parameter_code;
        $sectionRating = $ratings[$parameter] ?? null;
        $rating = ($sectionRating['standard_code'] ?? null) === $standard->code
            ? $sectionRating : $this->rating->rate($parameter, $results->get($parameter), $stateId, $standard);
        if ($rating['state'] !== 'rated') {
            return $generalBasis($rating['state'] === 'not_tested' ? 'not_tested' : 'not_rated', $rating);
        }
        $row = $rows->first(fn (FertilizerRecommendationNutrient $row): bool => $row->soil_status === $rating['level']['code']
            && ! $row->isStale($soilTest));
        if ($row === null) {
            return $generalBasis('no_level_row', $rating);
        }

        return ['code' => 'soil_test', 'reason' => null, 'reason_label' => null, 'parameter_code' => $parameter,
            'standard_code' => $standard->code, 'level' => $rating['level'],
            'same_standard_as_soil_test' => ($sectionRating['standard_code'] ?? null) === $standard->code, 'row' => $row];
    }

    /**
     * Published fertilizers with each nutrient in their composition: solids (`percent_ww`) first, then
     * liquids, each by highest content. A liquid never comes before a solid.
     *
     * @param  list<string>  $codes
     * @return array<string, list<Fertilizer>>
     */
    private function products(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        /** @var EloquentCollection<int, Fertilizer> $fertilizers */
        $fertilizers = Fertilizer::query()->published()->whereHas('nutrients', fn ($query) => $query->whereIn('nutrient_code', $codes))
            ->with(['nutrients', 'translations'])->orderBy('id')->get();
        $products = [];
        foreach ($codes as $code) {
            $products[$code] = $fertilizers
                ->filter(fn (Fertilizer $fertilizer): bool => $fertilizer->nutrients->contains('nutrient_code', $code))
                ->sortBy([
                    fn (Fertilizer $a, Fertilizer $b): int => self::isSolid($a, $code) === self::isSolid($b, $code) ? 0 : (self::isSolid($a, $code) ? -1 : 1),
                    fn (Fertilizer $a, Fertilizer $b): int => BigDecimal::of((string) self::content($b, $code)->content_value)
                        ->compareTo((string) self::content($a, $code)->content_value),
                    fn (Fertilizer $a, Fertilizer $b): int => $a->id <=> $b->id,
                ])->take((int) config('soil_test.report.max_products'))->values()->all();
        }

        return $products;
    }

    /**
     * The quantity unit and area unit of a recommendation row, with their labels (lang fertilizer_recommendations).
     *
     * @return array{unit: string, unit_label: string, area_unit: string, area_unit_label: string}
     */
    private static function units(FertilizerRecommendationNutrient $row): array
    {
        return ['unit' => $row->unit_code, 'unit_label' => __("fertilizer_recommendations.units.{$row->unit_code}"),
            'area_unit' => $row->area_unit_code, 'area_unit_label' => __("fertilizer_recommendations.area_units.{$row->area_unit_code}")];
    }

    /**
     * A product's amount is in the nutrient row's units (kg per ha).
     *
     * @param  array{unit: string, unit_label: string, area_unit: string, area_unit_label: string}  $units
     * @return array<string, mixed>
     */
    private function product(Fertilizer $fertilizer, string $code, BigDecimal $perHa, ?BigDecimal $forField, array $units): array
    {
        $content = self::content($fertilizer, $code);
        $share = BigDecimal::of((string) $content->content_value)->dividedBy(100, 10, RoundingMode::HALF_UP);
        $solid = $content->content_unit_code === 'percent_ww' && $share->isPositive();
        $amount = fn (BigDecimal $nutrient): string => self::round($nutrient->dividedBy($share, 10, RoundingMode::HALF_UP), 'product');

        return [
            'id' => $fertilizer->id,
            'name' => $fertilizer->translation()?->name,
            'content' => SoilTestStandardRange::number($content->content_value),
            'content_unit' => $content->content_unit_code,
            'content_unit_label' => __("fertilizers.content_units.{$content->content_unit_code}"),
            'state' => $solid ? 'ok' : 'ask_expert',
            'note' => $solid ? null : __('soil_report.ask_expert_amount'),
            'per_ha' => $solid ? $amount($perHa) : null,
            'for_field' => $solid && $forField !== null ? $amount($forField) : null,
            ...$units,
            'also' => $fertilizer->nutrients->where('nutrient_code', '!=', $code)->values()
                ->map(fn (FertilizerNutrient $other): array => ['code' => $other->nutrient_code, 'short_label' => self::shortLabel($other->nutrient_code),
                    'content' => SoilTestStandardRange::number($other->content_value), 'content_unit' => $other->content_unit_code,
                    'content_unit_label' => __("fertilizers.content_units.{$other->content_unit_code}")])->all(),
        ];
    }

    private static function isSolid(Fertilizer $fertilizer, string $code): bool
    {
        return self::content($fertilizer, $code)->content_unit_code === 'percent_ww';
    }

    private static function content(Fertilizer $fertilizer, string $code): FertilizerNutrient
    {
        return $fertilizer->nutrients->firstWhere('nutrient_code', $code);
    }

    /**
     * The cycle's cultivated area in hectares with the project's conversion, or the reason it is unknown.
     *
     * @return array{value: ?string, unit: ?string, unit_label: ?string, hectares: ?string, reason: ?string}
     */
    public function areaInHectares(FarmCropCycle $cycle): array
    {
        $unit = AreaHelper::canonicalUnit($cycle->area_unit);
        $hectares = $cycle->cultivated_area === null ? null : AreaHelper::convert($cycle->cultivated_area, $cycle->area_unit, 'hectare');

        return [
            'value' => $cycle->cultivated_area === null ? null : SoilTestStandardRange::number($cycle->cultivated_area),
            'unit' => $cycle->area_unit,
            'unit_label' => $unit === null ? null : (app()->getLocale() === 'hi' ? config("area_units.units.$unit.label_hi") : config("area_units.units.$unit.label")),
            'hectares' => $hectares,
            'reason' => match (true) {
                $cycle->cultivated_area === null => 'area_missing',
                $hectares === null => 'area_unit_unknown',
                default => null,
            },
        ];
    }

    /** "Phosphate" from "Phosphate (P₂O₅)". */
    public static function shortLabel(string $code): string
    {
        return trim((string) preg_replace('/\s*\(.*\)$/u', '', __("fertilizers.nutrient_codes.$code")));
    }

    private static function round(BigDecimal $value, string $kind): string
    {
        return (string) $value->toScale((int) config("soil_test.report.rounding.$kind"), RoundingMode::HALF_UP);
    }
}
