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

    /** Organic carbon is a soil property, not a fertilizer nutrient dose. @return list<string> */
    public static function doseCodes(): array
    {
        return array_values(array_diff(self::CODES, ['OC']));
    }

    /**
     * General, then every status a dose nutrient's soil test parameter can be rated with
     * (config/soil_test.php `parameters.*.statuses`): low/medium/high and the six micronutrient levels.
     *
     * @return list<string>
     */
    public static function soilStatuses(): array
    {
        $statuses = collect(config('soil_test.parameters'))
            ->filter(fn (array $parameter): bool => in_array($parameter['nutrient_code'] ?? null, self::doseCodes(), true))
            ->flatMap(fn (array $parameter): array => $parameter['statuses']);

        return ['general', ...$statuses->unique()->values()->all()];
    }

    /** A row's status name: "General", else the soil test status name (lang soil_test.statuses). */
    public static function statusLabel(string $status, ?string $locale = null): string
    {
        return $status === 'general' ? __('fertilizer_recommendations.labels.general', [], $locale) : __('soil_test.statuses.'.$status, [], $locale);
    }

    /** @return array{en: string, hi: string} */
    public static function statusName(string $status): array
    {
        return ['en' => self::statusLabel($status, 'en'), 'hi' => self::statusLabel($status, 'hi')];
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
            && array_diff($standard->ranges->pluck('status_code')->all(), self::soilStatuses()) === [])->values();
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
     * What the admin form shows for a nutrient's soil-test quantities: its linked standard (the
     * active, verified All India one), that standard's levels in order, or why there is none. The
     * admin then fills only the General quantity.
     *
     * @return array{available: bool, standard: ?array{code: string, parameter_label: string, method_label: ?string, unit_label: string}, levels: list<array<string, mixed>>, reason: ?string}
     */
    public static function soilTestFor(string $nutrientCode): array
    {
        ['code' => $code, 'reason' => $reason] = self::standardFor($nutrientCode);
        $standard = $reason === null ? SoilTestClassifier::findByCode($code) : null;

        return [
            'available' => $standard !== null,
            'standard' => $standard === null ? null : [
                'code' => $standard->code,
                'parameter_label' => __('soil_test.parameters.'.$standard->parameter_code.'.label'),
                'method_label' => $standard->test_method === null ? null : config('soil_test.methods.'.$standard->test_method.'.label'),
                'unit_label' => __('soil_test.units.'.$standard->unit_code),
            ],
            'levels' => $standard === null ? [] : $standard->levels(),
            'reason' => $reason === null ? null : self::unavailableMessage($nutrientCode, $reason),
        ];
    }

    /** "The Zn standard is not active.": why a nutrient has no soil-test levels. */
    public static function unavailableMessage(string $nutrientCode, string $reason): string
    {
        return __('fertilizer_recommendations.soil_test_unavailable.'.$reason, ['nutrient' => $nutrientCode]);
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
        $current = self::standardFor($nutrientCode);
        if ($current['reason'] !== null) {
            return ['soil_test_standard_code', self::unavailableMessage($nutrientCode, $current['reason'])];
        }
        if ($standardCode !== $current['code']) {
            return ['soil_test_standard_code', __('fertilizer_recommendations.invalid_standard')];
        }
        $statuses = SoilTestClassifier::findByCode($standardCode)->ranges->pluck('status_code')->all();

        return in_array($soilStatus, $statuses, true) ? null : ['soil_status', __('fertilizer_recommendations.unsupported_soil_status')];
    }

    /**
     * Why a saved soil-test row no longer fits the nutrient's linked standard, or null when it
     * does: its level was removed from its standard, the standard cannot be used now, or the row
     * names another standard than the linked one. A stale row is shown for review, never used.
     */
    public static function staleMessage(string $nutrientCode, string $soilStatus, ?string $standardCode): ?string
    {
        if ($soilStatus === 'general') {
            return null;
        }
        $saved = $standardCode === null ? null : SoilTestClassifier::findByCode($standardCode);
        $current = self::standardFor($nutrientCode);

        return match (true) {
            $saved !== null && ! $saved->ranges->contains('status_code', $soilStatus) => __('fertilizer_recommendations.stale.level', ['nutrient' => $nutrientCode]),
            $current['reason'] !== null => self::unavailableMessage($nutrientCode, $current['reason']),
            $standardCode !== $current['code'] => __('fertilizer_recommendations.stale.standard', ['nutrient' => $nutrientCode, 'code' => (string) $standardCode]),
            default => null,
        };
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
