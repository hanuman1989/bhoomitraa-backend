<?php

namespace App\Services\SoilReport;

use App\Helpers\AreaHelper;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropFertilizerPlan;
use App\Models\Fertilizer;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilTest\SoilTestClassifier;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Fertilizer guidance for the Soil Health Report: the crop's one applicable recommendation and,
 * for each nutrient, the one row to show.
 *
 * - Soil test: the confirmed lab value, rated by the nutrient's current standard, has a row of that
 *   standard for its status.
 * - General: otherwise the nutrient's General row, shown apart, with the reason and a warning.
 * - Unavailable: no row to show, with the reason.
 *
 * Quantities are copied exactly as approved and never added together; an explicit zero means
 * "none needed", a missing row is not zero. Products are listed by their composition as
 * alternatives, never as a plan: no approved rule turns a nutrient amount into a product amount
 * yet. Timing comes only from the crop's own timeline. Read-only.
 */
final class SoilFertilizerGuidance
{
    public const SOIL_TEST = 'soil_test';

    public const GENERAL = 'general';

    public const UNAVAILABLE = 'unavailable';

    /** Timeline smart actions that mark a fertilizer activity (config/crop_activity_templates.php). */
    private const FERTILIZER_ACTIONS = ['fertilizer_recommendation', 'fertilizer_record'];

    /**
     * @param  array{crop_id?: int, crop_variety_id?: ?int, season_id?: ?int, irrigation_condition?: ?string, region_ids?: list<int>}  $crop  [] for the whole farm
     * @param  list<array<string, mixed>>|null  $labResults  the report's lab results (with `confirmed`); null without a soil test
     * @return array<string, mixed>
     */
    public function forContext(SoilAssessmentContext $context, array $crop, ?array $labResults): array
    {
        $cycle = $context->cycle;
        if ($cycle === null) {
            return ['state' => 'no_crop'];
        }
        $candidates = FertilizerRecommendation::query()->applicableTo($crop, $crop['region_ids'])->with('nutrients')->orderBy('id')->get();
        $chosen = FertilizerRecommendation::mostSpecific($candidates);
        if ($chosen->count() !== 1) {
            return ['state' => $chosen->isEmpty() ? 'no_recommendation' : 'conflicting', 'recommendation_ids' => $chosen->modelKeys()];
        }
        $recommendation = $chosen->first();
        $rows = $recommendation->nutrients->groupBy('nutrient_code');
        $codes = array_values(array_intersect(FertilizerRecommendationNutrient::CODES, [...$rows->keys()->all(), ...$this->testedNutrients($labResults)]));
        $nutrients = array_map(fn (string $code): array => $this->nutrient($code, $rows->get($code, collect()), $labResults, $cycle), $codes);
        $compatibleTest = collect($labResults ?? [])->contains('state', SoilTestClassifier::CLASSIFIED);

        return [
            'state' => 'available',
            'recommendation_id' => $recommendation->id,
            'nutrients' => $nutrients,
            // Full: no soil test value could be compared at all. Partial: the General nutrients are named.
            'warning' => match (true) {
                ! in_array(self::GENERAL, array_column($nutrients, 'basis'), true) => null,
                ! $compatibleTest => 'full',
                default => 'partial',
            },
            'crop_area' => ['cultivated_area' => $this->exact($cycle->cultivated_area), 'area_unit' => $cycle->area_unit],
            'products' => $this->products($nutrients),
            'timeline_activities' => $this->timelineActivities($cycle),
            'existing_plans' => $this->existingPlans($cycle),
        ];
    }

    /**
     * The one row a nutrient shows and why, with the standard used or tried.
     *
     * @param  Collection<int, FertilizerRecommendationNutrient>  $rows
     * @param  list<array<string, mixed>>|null  $labResults
     * @return array<string, mixed>
     */
    private function nutrient(string $code, Collection $rows, ?array $labResults, FarmCropCycle $cycle): array
    {
        $choice = $this->soilTestRow($code, $rows->where('soil_status', '!=', 'general'), $labResults);
        if ($choice['row'] !== null) {
            return ['nutrient_code' => $code, 'basis' => self::SOIL_TEST, 'reason' => null, 'reason_detail' => null,
                'standard_code' => $choice['standard_code'], 'lab' => $choice['lab'], 'row' => $this->row($choice['row'], $cycle)];
        }
        $general = $rows->firstWhere('soil_status', 'general');

        return ['nutrient_code' => $code, 'basis' => $general === null ? self::UNAVAILABLE : self::GENERAL,
            'reason' => $rows->isEmpty() ? 'no_rows' : $choice['reason'], 'reason_detail' => $choice['detail'],
            'standard_code' => $choice['standard_code'], 'lab' => null, 'row' => $general === null ? null : $this->row($general, $cycle)];
    }

    /**
     * The soil-test row for the status the report rated the nutrient's parameter with, under the
     * nutrient's current standard. Only rows saved with that standard can match: a row that names
     * a retired standard has another scientific meaning and is never used.
     *
     * @param  Collection<int, FertilizerRecommendationNutrient>  $rows  the nutrient's soil-test rows
     * @param  list<array<string, mixed>>|null  $labResults  rated by the report (SoilReportBuilder::lab())
     * @return array{row: ?FertilizerRecommendationNutrient, lab: ?array<string, string>, reason: ?string, detail: ?string, standard_code: ?string}
     */
    private function soilTestRow(string $nutrientCode, Collection $rows, ?array $labResults): array
    {
        if ($rows->isEmpty()) {
            return self::miss('no_soil_test_rows');
        }
        $standardCode = FertilizerRecommendationNutrient::standardFor($nutrientCode)['code'];
        $rows = $rows->where('soil_test_standard_code', $standardCode);
        if ($standardCode === null || $rows->isEmpty()) {
            return self::miss('retired_standard');
        }
        if ($labResults === null) {
            return self::miss('no_soil_test');
        }
        // The standard's key is its parameter code (nitrogen for N).
        $result = collect($labResults)->firstWhere('parameter_code', $standardCode);
        if ($result === null) {
            return self::miss('not_tested', null, $standardCode);
        }
        if (! $result['confirmed']) {
            return self::miss('pending', null, $standardCode);
        }
        if ($result['state'] !== SoilTestClassifier::CLASSIFIED || $result['standard_code'] !== $standardCode) {
            return self::miss('unclassified', $result['reason'] ?? 'no_standard', $standardCode);
        }
        $row = $rows->firstWhere('soil_status', $result['status']);
        if ($row === null) {
            // The status is known but has no approved row: the General row is never shown as if it were for this status.
            return self::miss('no_status_row', $result['status'], $standardCode);
        }

        return ['row' => $row, 'lab' => ['parameter_code' => $standardCode, 'status' => $result['status'], 'standard_code' => $standardCode],
            'reason' => null, 'detail' => null, 'standard_code' => $standardCode];
    }

    /** @return array{row: null, lab: null, reason: string, detail: ?string, standard_code: ?string} */
    private static function miss(string $reason, ?string $detail = null, ?string $standardCode = null): array
    {
        return ['row' => null, 'lab' => null, 'reason' => $reason, 'detail' => $detail, 'standard_code' => $standardCode];
    }

    /**
     * Nutrients the soil test measured with a standard that can carry a dose, so a nutrient the
     * recommendation has no row for is still listed as unavailable.
     *
     * @param  list<array<string, mixed>>|null  $labResults
     * @return list<string>
     */
    private function testedNutrients(?array $labResults): array
    {
        $measured = array_column(array_filter($labResults ?? [], fn (array $result): bool => $result['confirmed']), 'parameter_code');
        $standards = array_intersect_key(FertilizerRecommendationNutrient::availableStandards(), array_flip($measured));

        return array_values(array_unique(array_merge([], ...array_column($standards, 'compatible_nutrient_codes'))));
    }

    /**
     * The approved row as stored, with its total for the crop's own area when the crop's unit
     * converts to the row's area unit (AreaHelper). Never the whole farm's area.
     *
     * @return array<string, mixed>
     */
    private function row(FertilizerRecommendationNutrient $row, FarmCropCycle $cycle): array
    {
        $area = AreaHelper::convert($cycle->cultivated_area === null ? null : (string) $cycle->cultivated_area, $cycle->area_unit, $row->area_unit_code);
        $quantity = $this->exact($row->recommended_quantity);

        return [
            'id' => $row->id,
            'soil_status' => $row->soil_status,
            'soil_test_standard_code' => $row->soil_test_standard_code,
            'recommended_quantity' => $quantity,
            'unit_code' => $row->unit_code,
            'area_unit_code' => $row->area_unit_code,
            'crop_total' => $area === null ? null : (string) BigDecimal::of($quantity)->multipliedBy($area)->stripTrailingZeros(),
        ];
    }

    /**
     * Published products that contain a nutrient the crop needs (a shown, non-zero row), with
     * their full composition. They are alternatives: never added up, never allocated, no amount.
     *
     * @param  list<array<string, mixed>>  $nutrients
     * @return list<array<string, mixed>>
     */
    private function products(array $nutrients): array
    {
        $needed = array_column(array_filter($nutrients, fn (array $nutrient): bool => $nutrient['row'] !== null
            && ! BigDecimal::of($nutrient['row']['recommended_quantity'])->isZero()), 'nutrient_code');
        if ($needed === []) {
            return [];
        }
        $order = array_flip(FertilizerNutrient::CODES);

        return Fertilizer::query()->published()
            ->whereHas('nutrients', fn (Builder $content): Builder => $content->whereIn('nutrient_code', $needed)->where('content_value', '>', 0))
            ->with(['translations', 'primaryImage', 'nutrients'])->orderBy('fertilizers.id')->get()
            ->map(function (Fertilizer $fertilizer) use ($needed, $order): array {
                $composition = $fertilizer->nutrients->sortBy(fn (FertilizerNutrient $content): int => $order[$content->nutrient_code] ?? PHP_INT_MAX)->values();

                return [
                    'id' => $fertilizer->id,
                    'name' => SoilReportText::field($fertilizer->translations, 'name'),
                    'image' => $fertilizer->primaryImage?->image_path,
                    'composition' => $composition->map(fn (FertilizerNutrient $content): array => ['nutrient_code' => $content->nutrient_code,
                        'content_value' => $this->exact($content->content_value), 'content_unit_code' => $content->content_unit_code])->all(),
                    'supplies' => array_values(array_intersect($needed, $composition->filter(fn (FertilizerNutrient $content): bool => BigDecimal::of((string) $content->content_value)
                        ->isPositive())->pluck('nutrient_code')->all())),
                ];
            })->all();
    }

    /**
     * The crop's own timeline activities for fertilizer, with their current window (as rescheduled)
     * and the planned one. The timeline does not say which nutrient goes when, so no split is made.
     *
     * @return list<array<string, mixed>>
     */
    private function timelineActivities(FarmCropCycle $cycle): array
    {
        return $cycle->activities()->with(['template.translations', 'template.cropStage.translations'])
            ->orderBy('start_date')->orderBy('id')->get()
            ->filter(fn (FarmCropActivity $activity): bool => array_intersect(self::FERTILIZER_ACTIONS, $activity->template?->smart_actions ?? []) !== [])
            ->map(fn (FarmCropActivity $activity): array => [
                'activity_id' => $activity->id,
                'title' => SoilReportText::field($activity->template->translations, 'title'),
                'stage' => $activity->template->cropStage === null ? null : SoilReportText::field($activity->template->cropStage->translations, 'name'),
                'start_date' => $activity->start_date?->toDateString(),
                'end_date' => $activity->end_date?->toDateString(),
                'planned_start_date' => $activity->planned_start_date?->toDateString(),
                'planned_end_date' => $activity->planned_end_date?->toDateString(),
                'status' => $activity->status,
            ])->values()->all();
    }

    /**
     * Fertilizer the farmer already planned for this crop: shown, never subtracted from the advice.
     *
     * @return list<array<string, mixed>>
     */
    private function existingPlans(FarmCropCycle $cycle): array
    {
        return $cycle->fertilizerPlans()->with('fertilizer.translations')->orderBy('id')->get()
            ->map(fn (FarmCropFertilizerPlan $plan): array => [
                'id' => $plan->id,
                'fertilizer_id' => $plan->fertilizer_id,
                'name' => $plan->fertilizer === null ? ['en' => $plan->custom_name, 'hi' => $plan->custom_name]
                    : SoilReportText::field($plan->fertilizer->translations, 'name'),
                'planned_quantity' => $this->exact($plan->planned_quantity),
                'quantity_unit_code' => $plan->quantity_unit_code,
            ])->all();
    }

    /** A stored decimal without its padding zeros ("80.0000" → "80"); the value is unchanged. */
    private function exact(mixed $value): ?string
    {
        return $value === null ? null : (string) BigDecimal::of((string) $value)->stripTrailingZeros();
    }
}
