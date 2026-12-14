<?php

namespace App\Models;

use App\Services\SoilTest\SoilTestClassifier;
use Database\Factories\FertilizerRecommendationNutrientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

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
     * Approved All India standards that can carry a fertilizer dose: linked to at least one nutrient
     * (soil_test_standard_nutrients) and every status a dose row status. State standards are not
     * offered here yet: a recommendation row names the All India standard of its nutrient.
     *
     * @return Collection<int, SoilTestStandard>
     */
    public static function availableStandards(): Collection
    {
        return SoilTestClassifier::approvedStandards()->filter(fn (SoilTestStandard $standard): bool => $standard->region_scope === 'all'
            && $standard->nutrientCodes() !== []
            && array_diff($standard->ranges->pluck('status_code')->all(), self::SOIL_STATUSES) === [])->values();
    }

    /**
     * The All India standard of a dose nutrient's soil-test rows, found through the standards'
     * nutrient links (N → nitrogen_in), and why it cannot be used yet: null when it can;
     * `no_association` (no All India standard names the nutrient, or its statuses are not dose row
     * statuses), `ambiguous_association` (more than one available standard does), `not_verified`
     * or `inactive`.
     *
     * @return array{code: ?string, reason: ?string}
     */
    public static function standardFor(string $nutrientCode): array
    {
        $names = fn (SoilTestStandard $standard): bool => in_array($nutrientCode, $standard->nutrientCodes(), true);
        $available = self::availableStandards()->filter($names);
        if ($available->count() > 1) {
            return ['code' => null, 'reason' => 'ambiguous_association'];
        }
        if ($available->count() === 1) {
            return ['code' => $available->first()->code, 'reason' => null];
        }
        $linked = SoilTestClassifier::standards()->where('region_scope', 'all')->filter($names)->first();

        return ['code' => $linked?->code, 'reason' => $linked?->unavailableReason() ?? 'no_association'];
    }

    /**
     * Why this soil-test row's standard cannot be used for the recommendation, as [field, message],
     * or null when it can. The standard must be the nutrient's available All India standard and
     * rate the row's status. A code saved before (an older or another standard) is never used, and a
     * soil-test row without a code (the nutrient has no standard to fill in) is refused.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function standardError(string $nutrientCode, string $soilStatus, ?string $standardCode): ?array
    {
        if ($soilStatus === 'general') {
            return $standardCode === null ? null : ['soil_test_standard_code', __('fertilizer_recommendations.general_standard_forbidden')];
        }
        if ($standardCode === null) {
            return ['soil_test_standard_code', __('fertilizer_recommendations.no_active_standard', ['nutrient' => $nutrientCode])];
        }
        $current = self::standardFor($nutrientCode);
        if ($standardCode !== $current['code']) {
            return ['soil_test_standard_code', $current['reason'] === null ? __('fertilizer_recommendations.invalid_standard')
                : __('fertilizer_recommendations.standard_unavailable.'.$current['reason'])];
        }
        if ($current['reason'] !== null) {
            return ['soil_test_standard_code', __('fertilizer_recommendations.standard_unavailable.'.$current['reason'])];
        }
        $statuses = SoilTestClassifier::findByCode($standardCode)->ranges->pluck('status_code')->all();

        return in_array($soilStatus, $statuses, true) ? null : ['soil_status', __('fertilizer_recommendations.unsupported_soil_status')];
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
