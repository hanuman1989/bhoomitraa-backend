<?php

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\Fertilizer;
use App\Models\FertilizerRecommendation;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTestResult;
use App\Models\SoilTreatment;
use App\Services\Fertilizer\FertilizerRecommendationService;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilTest\SoilTestParameters;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/SoilProblemRuleFixtures.php';

/*
 * Synthetic data for the Soil Report tests. Every standard, quantity and product here is test data
 * only, never an agricultural recommendation.
 */

/** An unsaved confirmed result, read the way the Soil Test saves it. */
function reportResult(string $code, string $value, ?string $unit = null, ?string $basis = null, ?string $method = null): SoilTestResult
{
    $parsed = SoilTestParameters::parse($value);

    return new SoilTestResult(['parameter_code' => $code, 'reported_value' => $value, 'numeric_value' => $parsed['numeric_value'],
        'qualifier' => $parsed['qualifier'], 'unit_code' => $unit, 'reporting_basis' => $basis, 'test_method' => $method, 'confirmed_at' => now()]);
}

/** Synthetic phosphorus ranges (low < 10 ≤ medium < 25 ≤ high, kg_ha, available_p), linked to P₂O₅. */
function reportPhosphorusStandard(array $overrides = []): array
{
    return soilStandard(['parameter_code' => 'phosphorus', 'reporting_basis' => 'available_p', 'compatible_nutrient_codes' => ['P2O5'],
        'test_method' => 'olsen', 'classification_ranges' => [
            ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
            ['status' => 'medium', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => 25, 'max_operator' => '<'],
            ['status' => 'high', 'min_value' => 25, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
        ], ...$overrides]);
}

/** Synthetic EC and pH standards, for the salt build-up rule. */
function reportSaltStandards(): array
{
    return [
        'electrical_conductivity_in' => soilStandard(['parameter_code' => 'electrical_conductivity', 'unit_code' => 'ds_m',
            'reporting_basis' => 'water_extract_25c', 'test_method' => null, 'compatible_nutrient_codes' => [], 'classification_ranges' => [
                ['status' => 'non_saline', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 2, 'max_operator' => '<'],
                ['status' => 'slightly_saline', 'min_value' => 2, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
            ]]),
        'soil_ph_in' => soilStandard(['parameter_code' => 'soil_ph', 'unit_code' => 'unitless', 'reporting_basis' => 'water_suspension',
            'test_method' => null, 'compatible_nutrient_codes' => [], 'classification_ranges' => [
                ['status' => 'neutral', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 8.5, 'max_operator' => '<='],
                ['status' => 'strongly_alkaline', 'min_value' => 8.5, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ]]),
    ];
}

/** A published fertilizer with the given composition: [code => [content, unit]]. */
function reportFertilizer(string $english, array $composition, string $hindi = 'उर्वरक'): Fertilizer
{
    $fertilizer = Fertilizer::factory()->withTranslations($english, $hindi)
        ->create(['setup_status' => 'completed', 'completed_step' => 5, 'verification_status' => 'verified', 'is_active' => true]);
    foreach ($composition as $code => [$content, $unit]) {
        $fertilizer->nutrients()->create(['nutrient_code' => $code, 'content_value' => $content, 'content_unit_code' => $unit]);
    }

    return $fertilizer;
}

/**
 * An active, verified recommendation for the cycle's crop. `nutrients`: [code => [general, [level => quantity]]];
 * level rows use the nutrient's current standard.
 *
 * @param  array<string, mixed>  $state
 */
function reportRecommendation(FarmCropCycle $cycle, array $nutrients, array $state = [], array $scopes = []): FertilizerRecommendation
{
    $recommendation = FertilizerRecommendation::factory()->active()->create(['crop_id' => $cycle->crop_id, ...$state]);
    foreach ($scopes as $relation => $ids) {
        $recommendation->{$relation}()->sync($ids);
    }
    $standards = app(FertilizerRecommendationService::class)->soilTests();
    foreach ($nutrients as $code => [$general, $levels]) {
        $recommendation->nutrients()->create(['nutrient_code' => $code, 'recommended_quantity' => $general, 'unit_code' => 'kg', 'area_unit_code' => 'ha']);
        foreach ($levels as $status => $quantity) {
            $recommendation->nutrients()->create(['nutrient_code' => $code, 'soil_status' => $status, 'recommended_quantity' => $quantity,
                'soil_test_standard_code' => $standards[$code]['standard']['code'], 'unit_code' => 'kg', 'area_unit_code' => 'ha']);
        }
    }

    return $recommendation;
}

/**
 * A completed assessment of the cycle's area with the given answers: [category => [options]].
 *
 * @param  array<string, list<SoilAssessmentType>>  $answers
 */
function reportAssessment(FarmCropCycle $cycle, array $answers, string $assessedAt = '2026-12-02 10:00:00'): FarmerSoilAssessment
{
    $context = app(SoilAssessmentContextResolver::class)->forCycle($cycle);
    $assessment = FarmerSoilAssessment::factory()->completed()->create(['user_id' => $cycle->farm->user_id, 'farm_id' => $cycle->farm_id,
        'crop_id' => $cycle->crop_id, 'farm_crop_cycle_id' => $cycle->id, 'area_scope' => $context->areaScope,
        'area_snapshot' => $context->areaSnapshot, 'assessed_at' => $assessedAt]);
    foreach ($answers as $category => $options) {
        foreach ($options as $option) {
            $assessment->results()->create(['assessment_type' => $category, 'soil_assessment_type_id' => $option->id]);
        }
    }

    return $assessment;
}

/** A published treatment linked to the problem. */
function reportTreatment(SoilProblem $problem, string $english, string $type = 'physical', array $link = []): SoilTreatment
{
    $treatment = SoilTreatment::factory()->published()->create(['treatment_type' => $type, 'application_timing' => 'before_sowing']);
    $treatment->translations()->where('locale', 'en')->update(['name' => $english]);
    $record = new SoilProblemTreatment(['soil_problem_id' => $problem->id, 'recommendation_type' => 'primary',
        'allowed_evidence' => ['reported', 'suspected', 'lab_supported'], ...$link]);
    $record->forceFill(['soil_treatment_id' => $treatment->id, 'verification_status' => 'verified', 'is_active' => true])->save();

    return $treatment;
}

/** Saves a soil test with confirmed results through the Soil Test API. */
function reportSoilTest(TestCase $test, array $setup, array $results, string $date = '2026-12-10'): TestResponse
{
    return soilTestCreate($test, $setup['url'], ['test_date' => $date, 'results' => $results])->assertCreated();
}

function reportUrl(int $activityId): string
{
    return "/api/account/crop-activities/$activityId/soil-report";
}

/**
 * Four problems from verified rules (test data only):
 * waterlogging (reported), hard soil (suspected, needs checking), salt build-up (suspected, with a
 * lab rule on EC) and low phosphorus (soil test only).
 *
 * @return array{options: array<string, SoilAssessmentType>, problems: array<string, SoilProblem>}
 */
function reportProblems(): array
{
    $options = [
        'accumulates' => ruleOption('water_behavior', 'Water Accumulates', 'पानी जमा रहता है'),
        'hard' => ruleOption('soil_problems', 'Hard Soil', 'कठोर मिट्टी'),
        'white' => ruleOption('soil_problems', 'White Surface Deposits', 'सफेद परत'),
    ];
    $live = ['verification_status' => 'verified', 'is_active' => true];
    $problems = [
        'waterlogging' => ruleProblem(true, 'Waterlogging', 'जलभराव'),
        'hard' => ruleProblem(true, 'Hard soil', 'सख्त मिट्टी'),
        'salt' => ruleProblem(true, 'Possible salt build-up', 'खारापन हो सकता है'),
        'phosphorus' => ruleProblem(true, 'Low phosphorus', 'फॉस्फोरस की कमी'),
    ];
    ruleRecord($problems['waterlogging'], ruleConditions('all', [['all', [$options['accumulates']]]]), [...$live, 'evidence_status' => 'reported']);
    ruleRecord($problems['hard'], ruleConditions('all', [['all', [$options['hard']]]]), $live);
    ruleRecord($problems['salt'], ruleConditions('all', [['all', [$options['white']]]]), $live);
    ruleRecord($problems['salt'], ruleConditions('all', [['all', [$options['white']]], ['any', ['electrical_conductivity=slightly_saline']]]),
        [...$live, 'input_type' => 'combined', 'evidence_status' => 'lab_supported']);
    ruleRecord($problems['phosphorus'], ruleConditions('all', [['all', ['phosphorus=low']]]),
        [...$live, 'input_type' => 'soil_test', 'evidence_status' => 'lab_supported']);
    reportTreatment($problems['waterlogging'], 'Make drainage channels');
    reportTreatment($problems['waterlogging'], 'Add compost', 'organic', ['sort_order' => 1]);
    reportTreatment($problems['hard'], 'Deep ploughing');
    reportTreatment($problems['salt'], 'Irrigate with good water');

    return compact('options', 'problems');
}

/** pH 7.5, EC 0.6 (normal) and phosphorus 8 kg/ha (low), confirmed through the Soil Test API. */
function reportLabValues(TestCase $test, array $setup): void
{
    reportSoilTest($test, $setup, [
        'soil_ph' => ['reported_value' => '7.5'],
        'electrical_conductivity' => ['reported_value' => '0.6', 'unit_code' => 'ds_m'],
        'phosphorus' => ['reported_value' => '8', 'unit_code' => 'kg_ha'],
    ]);
}
