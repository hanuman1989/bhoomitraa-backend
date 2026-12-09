<?php

namespace App\Models;

use App\Services\SoilTest\SoilTestClassifier;
use Database\Factories\FertilizerRecommendationNutrientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FertilizerRecommendationNutrient extends Model
{
    /** @use HasFactory<FertilizerRecommendationNutrientFactory> */
    use HasFactory;

    public const CODES = FertilizerNutrient::CODES;

    /** General, and the nutrient statuses a standard may rate (very_high, sufficient and excess are kept for saved rows). */
    public const SOIL_STATUSES = ['general', 'low', 'medium', 'high', 'very_high', 'deficient', 'sufficient', 'excess',
        'acute_deficient', 'latent_deficient', 'marginally_sufficient', 'adequate'];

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

    /**
     * Approved standards (SoilTestClassifier), keyed by parameter code, that can carry a fertilizer
     * dose: they name at least one compatible nutrient, each nutrient is a form the parameter is
     * reported in (N for nitrogen, P or P2O5 for phosphorus) and every status is a dose row status.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function availableStandards(): array
    {
        return array_filter(SoilTestClassifier::approvedStandards(), static function (array $standard, string $code): bool {
            $parameter = config('soil_test.parameters.'.$code);
            $reportingForms = $parameter['basis'] ?? [strtolower($parameter['symbol'] ?? '')];

            return $standard['compatible_nutrient_codes'] !== []
                && array_diff(array_map('strtolower', $standard['compatible_nutrient_codes']), $reportingForms) === []
                && array_diff(array_column($standard['classification_ranges'], 'status'), self::SOIL_STATUSES) === [];
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The current standard of a dose nutrient's soil-test rows, found only through the standards'
     * own `compatible_nutrient_codes` (N → nitrogen), and why it cannot be used yet: null when it
     * can; `no_association` (no standard names the nutrient), `ambiguous_association` (more than
     * one does), `no_standard`, `not_verified` or `inactive` (SoilTestClassifier).
     *
     * @return array{code: ?string, reason: ?string}
     */
    public static function standardFor(string $nutrientCode): array
    {
        $codes = array_keys(array_filter(config('soil_test_standards.standards', []), static fn (mixed $standard): bool => is_array($standard)
            && in_array($nutrientCode, (array) ($standard['compatible_nutrient_codes'] ?? []), true)));
        if (count($codes) !== 1) {
            return ['code' => null, 'reason' => $codes === [] ? 'no_association' : 'ambiguous_association'];
        }
        $code = (string) $codes[0];
        $reason = isset(self::availableStandards()[$code]) ? null : (SoilTestClassifier::unavailableReason($code) ?? 'no_association');

        return ['code' => $code, 'reason' => $reason];
    }

    /**
     * Why this soil-test row's standard cannot be used for the recommendation, as [field, message],
     * or null when it can. The standard must be the nutrient's current, available standard, apply to
     * the recommendation's whole applicability and rate the row's status. A retired code (saved
     * before the parameter-keyed standards) is never used; its message says whether the current
     * standard means the same.
     *
     * @param  array<string, mixed>  $input  the recommendation's crop_variety_ids, season_ids and region_ids
     * @return array{0: string, 1: string}|null
     */
    public static function standardError(string $nutrientCode, string $soilStatus, ?string $standardCode, FertilizerRecommendation $recommendation, array $input): ?array
    {
        if ($soilStatus === 'general') {
            return $standardCode === null ? null : ['soil_test_standard_code', __('fertilizer_recommendations.general_standard_forbidden')];
        }
        $current = self::standardFor($nutrientCode);
        if ($standardCode === null || $standardCode !== $current['code']) {
            $retired = $standardCode === null ? null : SoilTestClassifier::retiredStandard($standardCode);
            if ($retired !== null && $current['code'] !== null && $retired['parameter_code'] === $current['code']) {
                return ['soil_test_standard_code', __('fertilizer_recommendations.retired_standard.'.(SoilTestClassifier::isEquivalentToCurrent($standardCode) ? 'equivalent' : 'different'),
                    ['code' => $standardCode, 'current' => $current['code']])];
            }

            return ['soil_test_standard_code', $current['reason'] === null ? __('fertilizer_recommendations.invalid_standard')
                : __('fertilizer_recommendations.standard_unavailable.'.$current['reason'])];
        }
        if ($current['reason'] !== null) {
            return ['soil_test_standard_code', __('fertilizer_recommendations.standard_unavailable.'.$current['reason'])];
        }
        $standard = SoilTestClassifier::standard($standardCode);
        if (! $recommendation->standardApplies($standard['applicability'] ?? [], $input)) {
            return ['soil_test_standard_code', __('fertilizer_recommendations.standard_not_applicable')];
        }

        return in_array($soilStatus, array_column($standard['classification_ranges'], 'status'), true)
            ? null : ['soil_status', __('fertilizer_recommendations.unsupported_soil_status')];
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
