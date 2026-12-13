<?php

use App\Models\Fertilizer;
use App\Models\FertilizerRecommendation;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * Helpers for the Soil Health Report tests: a crop with soil activities, synthetic knowledge,
 * treatments, recommendations and soil tests saved through the farmer API. Test data only.
 */

require_once __DIR__.'/SoilAssessmentFixtures.php';
require_once __DIR__.'/SoilProblemRuleFixtures.php';

/** An active 1 ha crop whose soil activity offers both the soil assessment and the soil test. Signs in a new farmer. */
function healthReportCrop(TestCase $test): array
{
    $setup = soilAssessmentSetup($test, ['soil_assessment', 'soil_test', 'weather_forecast']);

    return [...$setup, 'report_url' => "/api/account/farm-crops/{$setup['cycle_id']}/soil-health-report",
        'farm_report_url' => "/api/account/farms/{$setup['farm']->id}/soil-health-report",
        'test_url' => "/api/account/crop-activities/{$setup['activity']->id}/smart-actions/soil-test"];
}

function healthReportProblem(string $english, string $hindi, string $priority): SoilProblem
{
    return SoilProblem::factory()->withTranslations($english, $hindi)->active()->create(['default_priority' => $priority]);
}

/** @param  list<SoilAssessmentType|string>  $conditions  options, or "parameter=status" soil-test conditions */
function healthReportRule(SoilProblem $problem, array $conditions, string $evidence): void
{
    ruleRecord($problem, ruleConditions('all', [['all', $conditions]]), ['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => $evidence]);
}

function healthReportOption(string $slug): SoilAssessmentType
{
    return SoilAssessmentType::query()->where('assessment_type', 'soil_problems')->where('slug', $slug)->firstOrFail();
}

/**
 * Synthetic knowledge for these tests only. Soil Compaction (medium) and Waterlogging (high) are
 * physical problems reported in the standard answers, with no soil-test rule; Nitrogen deficiency
 * (high) needs a low nitrogen test.
 *
 * @return array{compaction: SoilProblem, deficiency: SoilProblem, waterlogging: SoilProblem}
 */
function healthReportKnowledge(): array
{
    $problems = [
        'compaction' => healthReportProblem('Soil Compaction', 'मिट्टी का संघनन', 'medium'),
        'deficiency' => healthReportProblem('Nitrogen deficiency', 'नाइट्रोजन की कमी', 'high'),
        'waterlogging' => healthReportProblem('Waterlogging', 'जलभराव', 'high'),
    ];
    healthReportRule($problems['compaction'], [healthReportOption('soil_compaction')], 'reported');
    healthReportRule($problems['deficiency'], ['nitrogen=low'], 'lab_supported');
    healthReportRule($problems['waterlogging'], [healthReportOption('waterlogging')], 'reported');

    return $problems;
}

/** @param  array<string, mixed>  $state */
function healthReportTreatment(string $english, string $hindi, array $state): SoilTreatment
{
    $treatment = SoilTreatment::factory()->published()->create($state);
    foreach (['en' => $english, 'hi' => $hindi] as $locale => $name) {
        $treatment->translations()->where('locale', $locale)->update(['name' => $name]);
    }

    return $treatment;
}

function healthReportLink(SoilProblem $problem, SoilTreatment $treatment, string $type = 'primary'): void
{
    (new SoilProblemTreatment)->forceFill(['soil_problem_id' => $problem->id, 'soil_treatment_id' => $treatment->id, 'recommendation_type' => $type,
        'allowed_evidence' => ['reported', 'suspected', 'lab_supported'], 'verification_status' => 'verified', 'is_active' => true])->save();
}

/**
 * Deep ploughing (before sowing, 5 days, ask an expert) for Soil Compaction; Gypsum check (needs a
 * soil test first) also for Soil Compaction; Nitrogen top-up (before sowing, 2 days) for the
 * deficiency. Compost is linked to the gypsum check and the top-up.
 *
 * @param  array{compaction: SoilProblem, deficiency: SoilProblem}  $problems
 * @return array<string, SoilTreatment|Fertilizer>
 */
function healthReportTreatments(array $problems): array
{
    $treatments = [
        'ploughing' => healthReportTreatment('Deep ploughing', 'गहरी जुताई', ['application_timing' => 'before_sowing', 'application_days' => 5, 'requires_expert_review' => true]),
        'gypsum' => healthReportTreatment('Gypsum check', 'जिप्सम जांच', ['application_timing' => 'immediate', 'requires_soil_test' => true]),
        'top_up' => healthReportTreatment('Nitrogen top-up', 'नाइट्रोजन पूर्ति', ['application_timing' => 'before_sowing', 'application_days' => 2]),
    ];
    healthReportLink($problems['compaction'], $treatments['ploughing']);
    healthReportLink($problems['compaction'], $treatments['gypsum'], 'confirmation');
    healthReportLink($problems['deficiency'], $treatments['top_up']);
    $compost = Fertilizer::factory()->withTranslations('Compost', 'कम्पोस्ट')
        ->create(['fertilizer_type' => 'organic', 'setup_status' => 'completed', 'completed_step' => 5, 'verification_status' => 'verified', 'is_active' => true]);
    $treatments['gypsum']->fertilizers()->attach($compost->id);
    $treatments['top_up']->fertilizers()->attach($compost->id);

    return [...$treatments, 'compost' => $compost];
}

/**
 * An approved, active recommendation for the crop. Soil-test rows use the nitrogen standard unless
 * another code is given (stored as is, e.g. a retired code saved before the parameter-keyed standards).
 *
 * @param  list<array{0: string, 1: string, 2: string, 3: ?string}>  $rows  nutrient code, soil status, kg per hectare, standard code
 */
function healthReportRecommendation(array $setup, array $rows, ?int $varietyId = null): FertilizerRecommendation
{
    $recommendation = FertilizerRecommendation::factory()->active()->create(['crop_id' => $setup['crop']->id, 'variety_scope' => $varietyId === null ? 'all' : 'specific']);
    if ($varietyId !== null) {
        $recommendation->varieties()->attach($varietyId);
    }
    foreach ($rows as [$code, $status, $quantity, $standard]) {
        $recommendation->nutrients()->create(['nutrient_code' => $code, 'soil_status' => $status, 'recommended_quantity' => $quantity,
            'soil_test_standard_code' => $status === 'general' ? null : ($standard ?? 'nitrogen'), 'unit_code' => 'kg', 'area_unit_code' => 'ha']);
    }

    return $recommendation;
}

/**
 * Saves the farmer's typed nitrogen value on the crop through the Soil Test API (Confirm & Save),
 * with the unit, basis and method the fixture standard expects.
 *
 * @return array<string, mixed> the saved soil test
 */
function healthReportSoilTest(TestCase $test, array $setup, string $nitrogen, string $date = '2026-11-20'): array
{
    return soilTestCreate($test, $setup['test_url'], ['test_date' => $date, 'results' => [
        'nitrogen' => ['reported_value' => $nitrogen, 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'fixture_method']]])
        ->assertCreated()->json('data.report');
}

/** The number of database writes the callback makes, apart from Sanctum's token "last used" time. */
function healthReportWrites(callable $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $writes = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/^\s*(insert|update|delete|replace)\b/i', $query['query']) === 1
        && ! str_contains($query['query'], 'personal_access_tokens'))->count();
    DB::disableQueryLog();

    return $writes;
}

/** @return array{en: string, hi: string} */
function healthReportLang(string $key, array $replace = []): array
{
    return ['en' => __($key, $replace, 'en'), 'hi' => __($key, $replace, 'hi')];
}

/** @return array<string, mixed>|null the soil tile of a lab parameter */
function healthReportTile(array $report, string $code): ?array
{
    return collect($report['soil']['lab'])->firstWhere('parameter_code', $code);
}

/** @return array<string, mixed>|null the rated lab value behind a tile (technical details) */
function healthReportMeasurement(array $report, string $code): ?array
{
    return collect($report['technical']['measurements'])->firstWhere('parameter_code', $code);
}

/** @return array<string, mixed>|null the fertilizer row of a nutrient */
function healthReportNutrient(array $report, string $code): ?array
{
    return collect($report['fertilizer']['nutrients'])->firstWhere('nutrient', $code);
}

/** @return array<string, mixed>|null why a nutrient shows its row (technical details) */
function healthReportNutrientReason(array $report, string $code): ?array
{
    return collect($report['technical']['recommendation']['nutrients'] ?? [])->firstWhere('nutrient_code', $code);
}

/** @return list<int> the fertilizer ids of the crop products */
function healthReportCropProductIds(array $report): array
{
    return array_values(array_unique(collect($report['fertilizer']['crop_products'])->pluck('items')->flatten(1)->pluck('fertilizer_id')->all()));
}

/**
 * A published fertilizer. Give the slug for one the report recognises (config/soil_report.php), e.g. "urea".
 *
 * @param  array<string, int|string>  $composition  nutrient code => percent by weight
 */
function healthReportProduct(string $english, string $hindi, array $composition, ?string $slug = null): Fertilizer
{
    $fertilizer = Fertilizer::factory()->withTranslations($english, $hindi)
        ->create(['setup_status' => 'completed', 'completed_step' => 5, 'verification_status' => 'verified', 'is_active' => true, ...array_filter(['slug' => $slug])]);
    foreach ($composition as $code => $percent) {
        $fertilizer->nutrients()->create(['nutrient_code' => $code, 'content_value' => $percent, 'content_unit_code' => 'percent_ww']);
    }

    return $fertilizer;
}

/**
 * Every array key anywhere in the payload, to prove that no locking field is left.
 *
 * @return list<string>
 */
function healthReportKeys(array $data): array
{
    $keys = [];
    $walk = function (array $value) use (&$walk, &$keys): void {
        foreach ($value as $key => $item) {
            $keys[] = (string) $key;
            if (is_array($item)) {
                $walk($item);
            }
        }
    };
    $walk($data);

    return array_values(array_unique($keys));
}

/**
 * The `soil_report_summary` of each smart action of the crop's soil activity on the timeline.
 *
 * @return array<string, array<string, mixed>> keyed by smart action
 */
function healthReportTimelineSummaries(TestCase $test, array $setup): array
{
    $data = $test->getJson("/api/account/farm-crops/{$setup['cycle_id']}/timeline")->assertOk()->json('data');
    $activity = collect($data['sections'])->pluck('activities')->flatten(1)->firstWhere('id', $setup['activity']->id);

    return collect($activity['smart_actions'])->filter(fn (array $action): bool => array_key_exists('soil_report_summary', $action))
        ->mapWithKeys(fn (array $action): array => [$action['key'] => $action['soil_report_summary']])->all();
}
