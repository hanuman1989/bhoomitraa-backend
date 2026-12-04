<?php

namespace App\Services\SoilAssessment;

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilTestResult;
use App\Services\SoilTest\SoilTestService;
use Carbon\CarbonImmutable;

/**
 * Read-only soil context for other smart actions and the Farm Manager: the farmer's own observations
 * from the latest applicable finalized Soil Assessment, and the farmer-reported lab report
 * (soilTestForCycle). Drafts are never used; nothing is written; no nutrient or fertility is
 * inferred from assessment answers.
 */
class SoilContextService
{
    /** Moisture and problems describe the field on the day it was assessed, not today. */
    public const HISTORICAL_FIELDS = ['soil_moisture', 'soil_problems'];

    public function __construct(private SoilAssessmentContextResolver $contexts, private SoilTestService $soilTests) {}

    /**
     * Priority: this crop's latest applicable assessment, then the farm's or a previous crop's, else null.
     *
     * @return array<string, mixed>|null
     */
    public function forCycle(FarmCropCycle $cycle): ?array
    {
        $context = $this->contexts->forCycle($cycle);
        $query = FarmerSoilAssessment::query()->completed()->where('user_id', $context->farm->user_id)
            ->where('farm_id', $context->farm->id)->with('results.option.translations')->orderByDesc('assessed_at')->orderByDesc('id');
        $assessment = (clone $query)->where('farm_crop_cycle_id', $context->cycle->id)->lazy(25)
            ->first(fn (FarmerSoilAssessment $assessment): bool => $context->isApplicable($assessment))
            ?? $query->lazy(25)->first(fn (FarmerSoilAssessment $assessment): bool => $context->isApplicable($assessment));
        if ($assessment === null) {
            return null;
        }
        $answers = $assessment->answers();
        $fields = SoilAssessmentOptions::fields();

        // SRS §7.1 consumer contract.
        return [
            'farm_id' => $context->farm->id,
            'farm_crop_cycle_id' => $context->cycle->id,
            'source_crop_cycle_id' => $assessment->area_snapshot['source_crop_cycle_id'] ?? $assessment->farm_crop_cycle_id,
            'area_scope' => $assessment->area_scope,
            'assessment_id' => $assessment->id,
            'profile_id' => null,
            'assessed_at' => $assessment->assessed_at->toIso8601String(),
            'assessed_on_label' => CarbonImmutable::instance($assessment->assessed_at)->setTimezone(config('crop_timeline.timezone'))
                ->locale(app()->getLocale())->translatedFormat('j M Y'),
            'origin' => $context->origin($assessment),
            'applicability' => 'applicable',
            'values' => collect($fields)->mapWithKeys(fn (string $field): array => [$field => [
                'code' => SoilAssessmentOptions::toUi($field, $answers[$field]),
                'label' => SoilAssessmentOptions::answer($field, $answers[$field])['label'],
                'historical' => in_array($field, self::HISTORICAL_FIELDS, true),
            ]])->all(),
            'missing' => array_values(array_filter($fields, fn (string $field): bool => $answers[$field] === null)),
            'uncertain' => array_values(array_filter($fields, fn (string $field): bool => SoilAssessmentOptions::isUnknown($answers[$field]))),
            'historical' => self::HISTORICAL_FIELDS,
        ];
    }

    /**
     * The farmer-reported lab report this crop shows (Soil Test's order: this crop's, then an
     * applicable farm or previous-crop report), with its results as written. A consumer uses the
     * values only when `applicability` is `applicable` and the date is known; a file-only report
     * has no values. Nothing is inferred from Soil Assessment answers.
     *
     * @return array<string, mixed>|null
     */
    public function soilTestForCycle(FarmCropCycle $cycle): ?array
    {
        $context = $this->contexts->forCycle($cycle);
        $test = $this->soilTests->displayed($context);
        if ($test === null) {
            return null;
        }

        return [
            'soil_test_id' => $test->id,
            'farm_id' => $test->farm_id,
            'source' => SoilTestService::origin($context, $test),
            'source_crop_cycle_id' => $test->area_snapshot['source_crop_cycle_id'] ?? $test->farm_crop_cycle_id,
            'area_scope' => $test->area_scope,
            'applicability' => SoilTestService::areaMatch($context, $test) === 'applicable' ? 'applicable' : 'uncertain',
            'test_date' => $test->test_date?->toDateString(),
            'date_known' => $test->test_date !== null,
            'completeness' => $test->results->isEmpty() ? 'file_only' : 'has_results',
            'farmer_reported' => true,
            'results' => $test->results->mapWithKeys(fn (SoilTestResult $result): array => [$result->parameter_code => [
                'reported_value' => $result->reported_value,
                'numeric_value' => $result->numeric_value,
                'qualifier' => $result->qualifier,
                'unit_code' => $result->unit_code,
                'reporting_basis' => $result->reporting_basis,
            ]])->all(),
        ];
    }
}
