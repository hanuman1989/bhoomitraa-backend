<?php

use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FertilizerRecommendation;
use App\Models\SoilTestResult;
use App\Models\SoilTestStandard;
use App\Models\User;
use App\Services\SoilTest\SoilTestClassifier;
use Database\Seeders\SoilTestStandardSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Tests\TestCase;

/*
 * The Soil Health Report end to end through the farmer APIs, with the seeded standards
 * (SoilTestStandardSeeder: nitrogen_in and potassium_in approved). Lab values are entered and saved by the
 * farmer; they are never written to the database directly.
 */

require_once __DIR__.'/../SoilHealthReportFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    Storage::fake('public');
    $this->seed(SoilTestStandardSeeder::class);
});

/**
 * Rows against the configured standards: N by nitrogen (an explicit zero when high), K₂O by potassium;
 * P₂O₅ has a General row only.
 */
function flowRecommendation(array $setup): FertilizerRecommendation
{
    return healthReportRecommendation($setup, [
        ['N', 'general', '120', null], ['N', 'low', '150', 'nitrogen_in'], ['N', 'medium', '120', 'nitrogen_in'], ['N', 'high', '0', 'nitrogen_in'],
        ['P2O5', 'general', '60', null],
        ['K2O', 'general', '60', null], ['K2O', 'low', '80', 'potassium_in'], ['K2O', 'medium', '60', 'potassium_in'], ['K2O', 'high', '30', 'potassium_in'],
    ]);
}

/** Nitrogen as an Indian lab report prints it, with the basis and method of the nitrogen standard. @param  array<string, ?string>  $changes */
function flowNitrogen(string $value = '250', array $changes = []): array
{
    return array_filter([...['reported_value' => $value, 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'Alkaline KMnO4'], ...$changes],
        fn (?string $field): bool => $field !== null);
}

/** Potassium with the basis and method of the potassium standard. @param  array<string, ?string>  $changes */
function flowPotassium(string $value = '300', array $changes = []): array
{
    return array_filter([...['reported_value' => $value, 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_k', 'test_method' => 'neutral_ammonium_acetate'], ...$changes],
        fn (?string $field): bool => $field !== null);
}

/** @param  array<string, array<string, string>>  $results */
function flowSaveTest(TestCase $test, array $setup, array $results): array
{
    return soilTestCreate($test, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => $results])->assertCreated()->json('data.report');
}

/** @return array<string, mixed> the report as the farmer reads it */
function flowReport(TestCase $test, array $setup): array
{
    return $test->getJson($setup['report_url'])->assertOk()->json('data');
}

/** @return array<string, mixed> the soil tile of a lab parameter with the rating behind it */
function flowCard(array $report, string $code): array
{
    return [...healthReportTile($report, $code), ...array_intersect_key(healthReportMeasurement($report, $code) ?? [],
        array_flip(['status', 'standard_code', 'reason', 'confirmed']))];
}

/** @return array<string, mixed>|null the nutrient's approved row and why (technical), with the farmer's labels */
function flowNutrient(array $report, string $code): ?array
{
    $reason = healthReportNutrientReason($report, $code);

    return $reason === null ? null : [...$reason, ...array_intersect_key(healthReportNutrient($report, $code) ?? [],
        array_flip(['crop_total', 'crop_total_label', 'not_needed', 'unavailable_label', 'basis_label', 'light']))];
}

test('typed values with the lab’s basis and method are rated by the approved standards and drive problems and fertilizer', function () {
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $recommendation = flowRecommendation($setup);
    $urea = healthReportProduct('Urea', 'यूरिया', ['N' => 46], 'urea');
    $dap = healthReportProduct('DAP', 'डीएपी', ['N' => 18, 'P2O5' => 46]);
    $mop = healthReportProduct('MOP', 'एमओपी', ['K2O' => 60]);
    healthReportProduct('Zinc sulphate', 'जिंक सल्फेट', ['Zn' => 21]);

    // The dialog offers the bases and the methods of the approved standards, with plain labels.
    $parameters = collect($this->getJson($setup['test_url'])->assertOk()->json('data.parameters'))->keyBy('code');
    expect(array_column($parameters['nitrogen']['basis_options'], 'code'))->toBe(['available_n'])
        ->and($parameters['nitrogen']['method_options'])->toBe([['code' => 'alkaline_permanganate', 'label' => 'Alkaline permanganate']]);

    // Confirm & Save with a printed method name (an approved alias) and a chosen method code.
    $saved = flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen(), 'potassium' => flowPotassium(),
        'phosphorus' => ['reported_value' => '18', 'unit_code' => 'kg_ha', 'reporting_basis' => 'p2o5', 'test_method' => 'Olsen']]);
    expect(SoilTestResult::query()->whereNotNull('confirmed_at')->where('entry_source', 'manual')->count())->toBe(3);

    $report = null;
    expect(healthReportWrites(function () use ($setup, &$report): void {
        $report = flowReport($this, $setup);
    }))->toBe(0);
    expect($report)->toMatchArray(['version_label' => 'live', 'basis' => 'soil_test']);

    // Each parameter is rated on its own; one without an approved standard does not stop the others.
    expect(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen_in', 'light' => 'red',
        'level' => healthReportLang('soil_report.lab_statuses.low'), 'reason' => null])
        ->and(flowCard($report, 'potassium'))->toMatchArray(['state' => 'classified', 'status' => 'high', 'standard_code' => 'potassium_in', 'light' => 'green'])
        ->and(flowCard($report, 'phosphorus'))->toMatchArray(['state' => 'unclassified', 'reason' => 'not_verified', 'light' => 'grey',
            'level' => healthReportLang('soil_report.soil.ask_expert')])
        ->and($report['soil']['tip'])->toBeNull();

    // The soil-test rule reads the classified status.
    expect(array_column($report['problems'], 'soil_problem_id'))->toBe([$problems['deficiency']->id])
        ->and($report['problems'][0])->toMatchArray(['evidence' => 'lab_supported', 'message' => null,
            'evidence_label' => healthReportLang('soil_report.evidence.lab_supported')])
        ->and($report['problems'][0]['why'][0]['source'])->toBe('lab')
        ->and($report['technical']['matched_rules'][0]['supporting_lab'][0])->toMatchArray(['parameter_code' => 'nitrogen', 'status' => 'low', 'standard_code' => 'nitrogen_in']);

    // One row per nutrient: soil test where rated, General apart, the mixed note naming the General ones.
    $fertilizer = $report['fertilizer'];
    expect($report['technical']['recommendation']['id'])->toBe($recommendation->id)
        ->and($fertilizer['available'])->toBeTrue()
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'low', 'standard_code' => 'nitrogen_in',
            'compared_standard_code' => 'nitrogen_in', 'recommended_quantity' => '150', 'crop_total' => '150', 'reason' => null, 'not_needed' => false, 'light' => 'red'])
        ->and(flowNutrient($report, 'N')['basis_label']['en'])->toBe(__('soil_report.fertilizer.your_soil', ['level' => __('soil_report.lab_statuses.low')]))
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'high', 'recommended_quantity' => '30'])
        ->and(flowNutrient($report, 'P2O5'))->toMatchArray(['basis' => 'general', 'reason' => 'no_soil_test_rows', 'recommended_quantity' => '60',
            'compared_standard_code' => null, 'light' => null, 'basis_label' => healthReportLang('soil_report.fertilizer.general_advice')])
        ->and($fertilizer['basis_note']['en'])->toBe(__('soil_report.fertilizer.basis_notes.mixed', ['nutrients' => __('fertilizers.nutrient_codes.P2O5')]))
        ->and($fertilizer['expert_alert']['text'])->toBe(healthReportLang('soil_report.fertilizer.expert_alert.text'));

    // Products that give a needed nutrient, by composition, grouped per nutrient as "use any one", never with an amount.
    expect(array_column($fertilizer['crop_products'], 'nutrient'))->toBe(['N', 'P2O5', 'K2O'])
        ->and(array_column($fertilizer['crop_products'][0]['items'], 'fertilizer_id'))->toBe([$urea->id, $dap->id])
        ->and($fertilizer['crop_products'][0]['choice'])->toBe('any_one')
        ->and($fertilizer['crop_products'][0]['items'][1])->toMatchArray(['gives' => 'N', 'also_gives' => ['P2O5'], 'amount' => null,
            'amount_label' => healthReportLang('soil_report.fertilizer.amount_label')])
        ->and(array_column($fertilizer['crop_products'][1]['items'], 'fertilizer_id'))->toBe([$dap->id])
        ->and(healthReportCropProductIds($report))->toBe([$urea->id, $dap->id, $mop->id])
        ->and($report['counts']['fertilizers'])->toBe(3)
        ->and($fertilizer['timing'])->toBe([])
        ->and($fertilizer['timing_note'])->toBe(healthReportLang('soil_report.fertilizer.timing.requires_confirmation'))
        // Urea is shown and there is no lime treatment: seed contact and moisture, no lime line.
        ->and($fertilizer['precautions'])->toBe([healthReportLang('soil_report.fertilizer.precautions.seed_contact'),
            healthReportLang('soil_report.fertilizer.precautions.urea_moisture')])
        ->and(healthReportKeys($fertilizer))->not->toContain('existing_plans', 'warning');

    // A high value has an approved explicit zero: not needed, never a missing row.
    $this->patchJson("{$setup['test_url']}/reports/{$saved['id']}/results", ['expected_updated_at' => $saved['updated_at'],
        'results' => ['nitrogen' => flowNitrogen('600')]])->assertOk();
    $report = flowReport($this, $setup);
    expect(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'high', 'recommended_quantity' => '0', 'not_needed' => true,
        'crop_total_label' => healthReportLang('soil_report.fertilizer.not_needed')])
        ->and($report['problems'])->toBe([])
        // DAP is still listed for P₂O₅; urea no longer gives a needed nutrient.
        ->and(array_column($report['fertilizer']['crop_products'], 'nutrient'))->toBe(['P2O5', 'K2O'])
        ->and(healthReportCropProductIds($report))->toBe([$dap->id, $mop->id])
        ->and($report['counts'])->toBe(['problems' => 0, 'treatments' => 0, 'fertilizers' => 2]);
});

test('a value that cannot be compared stays unclassified with its reason, and only its nutrient falls back to General', function (array $nitrogen, string $reason, ?string $comparedStandard) {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);
    flowSaveTest($this, $setup, ['nitrogen' => $nitrogen, 'potassium' => flowPotassium('100')]);

    $report = flowReport($this, $setup);
    expect(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'unclassified', 'reason' => $reason, 'light' => 'grey'])
        ->and(flowCard($report, 'potassium'))->toMatchArray(['state' => 'classified', 'status' => 'low'])
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'unclassified', 'reason_detail' => $reason,
            'compared_standard_code' => $comparedStandard, 'recommended_quantity' => '120'])
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'low', 'recommended_quantity' => '80'])
        // The mixed note names every nutrient on General advice.
        ->and($report['fertilizer']['basis_note']['en'])
        ->toBe(__('soil_report.fertilizer.basis_notes.mixed', ['nutrients' => __('fertilizers.nutrient_codes.N').', '.__('fertilizers.nutrient_codes.P2O5')]))
        ->and($report['basis'])->toBe('soil_test');
})->with([
    // No standard is chosen until method, unit and basis match; a value-level reason names the chosen standard.
    'basis not given' => [flowNitrogen('250', ['reporting_basis' => null]), 'basis_unknown', null],
    'method not given' => [flowNitrogen('250', ['test_method' => null]), 'method_unknown', null],
    'unit not given' => [flowNitrogen('250', ['unit_code' => null]), 'unit_unknown', null],
    'another unit' => [flowNitrogen('250', ['unit_code' => 'mg_kg']), 'unit_mismatch', null],
    'another method (total N)' => [flowNitrogen('250', ['test_method' => 'Kjeldahl']), 'method_mismatch', null],
    'a word, not a number' => [flowNitrogen('Trace'), 'no_number', 'nitrogen_in'],
    'an approximate value' => [flowNitrogen('~250'), 'approximate', 'nitrogen_in'],
    'a value that may be in two levels' => [flowNitrogen('<300'), 'crosses_boundary', 'nitrogen_in'],
]);

test('K₂O or elemental K is never compared with the available K standard', function (string $basis) {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);
    flowSaveTest($this, $setup, ['potassium' => flowPotassium('300', ['reporting_basis' => $basis])]);

    $report = flowReport($this, $setup);
    expect(flowCard($report, 'potassium'))->toMatchArray(['state' => 'unclassified', 'reason' => 'basis_mismatch'])
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'general', 'reason_detail' => 'basis_mismatch', 'recommended_quantity' => '60'])
        // Nothing could be compared: everything is General advice, and the soil tip is shown.
        ->and($report['fertilizer']['basis_note'])->toBe(healthReportLang('soil_report.fertilizer.basis_notes.general'))
        ->and($report['soil']['tip'])->toBe(healthReportLang('soil_report.soil.tip'));
})->with(['k2o', 'k']);

test('an unsupported unit is refused before anything is saved, and the report stays available', function () {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);

    soilTestCreate($this, $setup['test_url'], ['results' => ['nitrogen' => flowNitrogen('250', ['unit_code' => 'percent'])]])
        ->assertUnprocessable()->assertJsonValidationErrors('results.nitrogen.unit_code');

    $report = flowReport($this, $setup);
    expect(DB::table('soil_tests')->count())->toBe(0)
        ->and($report['basis'])->toBe('none')
        ->and($report['soil']['lab'])->toBe([])
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'no_soil_test']);
});

test('rows saved under a retired standard are kept but never matched to a current status: the General row is used', function () {
    $setup = healthReportCrop($this);
    // Saved under n_v1, a code no soil test standard has any more.
    healthReportRecommendation($setup, [['N', 'general', '120', null], ['N', 'low', '150', 'n_v1'], ['N', 'medium', '130', 'n_v1']]);
    flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen()]);

    $report = flowReport($this, $setup);
    expect(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen_in'])
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'retired_standard', 'recommended_quantity' => '120'])
        ->and(flowNutrient($report, 'N')['reason_label']['en'])->toBe(__('soil_report.fertilizer.reasons.retired_standard'))
        ->and(DB::table('fertilizer_recommendation_nutrients')->where('soil_test_standard_code', 'n_v1')->count())->toBe(2);
});

test('a known level without its own row says so; a tested nutrient without any row is unavailable, never zero', function () {
    $setup = healthReportCrop($this);
    // No N row for "low", and no K₂O row at all.
    healthReportRecommendation($setup, [['N', 'general', '120', null], ['N', 'medium', '120', 'nitrogen_in']]);
    flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen(), 'potassium' => flowPotassium()]);

    $report = flowReport($this, $setup);
    expect(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'no_status_row', 'reason_detail' => 'low',
        'compared_standard_code' => 'nitrogen_in', 'recommended_quantity' => '120', 'not_needed' => false])
        ->and(flowNutrient($report, 'N')['reason_label']['en'])->toBe('Status-specific recommendation unavailable for “Low”')
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'unavailable', 'reason' => 'no_rows', 'recommended_quantity' => null, 'not_needed' => false,
            'crop_total_label' => null, 'unavailable_label' => healthReportLang('soil_report.fertilizer.ask_expert')])
        ->and($report['fertilizer']['basis_note'])->toBe(healthReportLang('soil_report.fertilizer.basis_notes.general'));
});

test('Confirm & Save confirms only the submitted values', function () {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);
    $saved = flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen(), 'potassium' => flowPotassium()]);
    // A value saved before confirmation existed: it waits for the farmer.
    SoilTestResult::query()->where('parameter_code', 'potassium')->update(['confirmed_at' => null]);

    $this->patchJson("{$setup['test_url']}/reports/{$saved['id']}/results", ['expected_updated_at' => $saved['updated_at'],
        'results' => ['nitrogen' => flowNitrogen('300')]])->assertOk();

    expect(SoilTestResult::query()->whereNull('confirmed_at')->pluck('parameter_code')->all())->toBe(['potassium']);
    $report = flowReport($this, $setup);
    expect(flowCard($report, 'potassium'))->toMatchArray(['state' => 'pending', 'confirmed' => false, 'light' => 'grey'])
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'general', 'reason' => 'pending'])
        ->and(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'classified', 'status' => 'medium', 'light' => 'amber']);
});

test('a soil test that disagrees keeps the assessment problem, which then needs confirmation; physical problems stay', function () {
    // Synthetic EC standard for this test only, in place of the seeded one (not approved yet).
    useSoilStandards(['electrical_conductivity' => soilStandard(['unit_code' => 'ds_m', 'reporting_basis' => 'water_extract_25c', 'compatible_nutrient_codes' => []])]);
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $salinity = healthReportProblem('Soil salinity', 'मिट्टी में लवणता', 'high');
    healthReportRule($salinity, [healthReportOption('surface_white_crust')], 'reported');
    healthReportRule($salinity, ['electrical_conductivity=high'], 'lab_supported');
    $treatments = healthReportTreatments($problems);
    healthReportLink($salinity, $treatments['ploughing']);
    flowSaveTest($this, $setup, ['electrical_conductivity' => ['reported_value' => '0.3', 'unit_code' => 'ds_m',
        'reporting_basis' => 'water_extract_25c', 'test_method' => 'fixture_method']]);
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'],
        array_replace(soilAssessmentFull(), [6 => ['waterlogging', 'soil_compaction', 'surface_white_crust']])));

    $report = flowReport($this, $setup);
    $shown = collect($report['problems'])->keyBy('soil_problem_id');
    $rules = collect($report['technical']['matched_rules'])->keyBy('soil_problem_id');
    expect($report['basis'])->toBe('combined')
        ->and($shown->keys()->all())->toBe([$problems['waterlogging']->id, $salinity->id, $problems['compaction']->id])
        ->and($shown[$salinity->id])->toMatchArray(['evidence' => 'requires_confirmation',
            'message' => healthReportLang('soil_report.problems.lab_notes.requires_confirmation')])
        ->and($rules[$salinity->id]['evidence_all'])->toBe(['reported'])
        ->and($rules[$salinity->id]['contradicting_lab'][0])->toMatchArray(['parameter_code' => 'electrical_conductivity', 'status' => 'low', 'expected' => ['high']])
        ->and(array_column($shown[$salinity->id]['treatments'], 'treatment_id'))->toBe([$treatments['ploughing']->id])
        ->and($shown[$problems['waterlogging']->id])->toMatchArray(['evidence' => 'reported',
            'message' => healthReportLang('soil_report.problems.lab_notes.inconclusive')])
        // Not confirmed by the soil test: listed apart, and still shown and counted as a problem.
        ->and(array_column($report['not_confirmed'], 'soil_problem_id'))->toBe([$salinity->id])
        ->and($report['counts']['problems'])->toBe(3);
});

test('the complete report is available in every mode, and Update report answers for a live report', function (bool $assessed, bool $tested, string $basis, string $version) {
    $setup = healthReportCrop($this);
    healthReportKnowledge();
    flowRecommendation($setup);
    if ($tested) {
        flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen()]);
    }
    if ($assessed) {
        soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    }

    $report = flowReport($this, $setup);
    $line = $tested ? __('soil_report.basis_line.with_test_date', ['basis' => __("soil_report.basis_line.$basis"), 'date' => '20 Nov 2026'])
        : __("soil_report.basis_line.$basis");
    expect(array_keys($report))->toContain('basis_line', 'counts', 'counts_labels', 'context', 'soil', 'problems', 'not_confirmed', 'treatments',
        'fertilizer', 'next_steps', 'actions', 'listen_text', 'technical')
        ->and($report['basis'])->toBe($basis)
        ->and($report['basis_line']['en'])->toBe($line)
        ->and($report['version_label'])->toBe($version)
        ->and($report['snapshot_version'])->toBe(4)
        ->and($report['update_notice'])->toBeNull()
        ->and($report['fertilizer']['available'])->toBeTrue()
        ->and($report['actions']['soil_test'])->toBe($tested ? 'view' : 'add')
        ->and(healthReportKeys($report))->not->toContain('locked', 'information_only', 'advisory', 'details_unavailable', 'sections', 'plan');
    $this->postJson($setup['report_url'])->assertSuccessful()
        ->assertJsonPath('message', __($version === 'live' ? 'soil_report.regenerate.live' : 'soil_report.regenerate.unchanged'));
})->with([
    'assessment only' => [true, false, 'assessment', 'saved'],
    'soil test only' => [false, true, 'soil_test', 'live'],
    'combined' => [true, true, 'combined', 'saved'],
    'no evidence' => [false, false, 'none', 'live'],
]);

test('another farmer cannot save a soil test on the crop or read its report', function () {
    $setup = healthReportCrop($this);
    flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen()]);

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    soilTestCreate($this, $setup['test_url'], ['results' => ['nitrogen' => flowNitrogen()]])->assertNotFound();
    $this->getJson($setup['report_url'])->assertNotFound();
    expect(DB::table('soil_tests')->count())->toBe(1);
});

test('timing comes only from the crop’s own fertilizer activities, and planned fertilizer is never subtracted', function () {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);
    $template = CropActivityTemplate::factory()->for($setup['crop'], 'crop')->withTitles('Top dressing', 'टॉप ड्रेसिंग')
        ->create(['category_id' => $setup['template']->category_id, 'is_active' => true, 'schedule_type' => 'after_sowing',
            'start_offset_days' => 30, 'end_offset_days' => 35, 'smart_actions' => ['fertilizer_recommendation']]);
    FarmCropActivity::query()->create(['farm_crop_cycle_id' => $setup['cycle_id'], 'crop_activity_template_id' => $template->id,
        'planned_start_date' => '2026-12-01', 'planned_end_date' => '2026-12-06', 'start_date' => '2026-12-03', 'end_date' => '2026-12-08']);
    FarmCropCycle::query()->findOrFail($setup['cycle_id'])->fertilizerPlans()
        ->create(['custom_name' => 'Farmyard manure', 'quantity_mode' => 'custom', 'planned_quantity' => '500', 'quantity_unit_code' => 'kg']);

    $report = flowReport($this, $setup);
    $fertilizer = $report['fertilizer'];
    expect($fertilizer['timing_note'])->toBe(healthReportLang('soil_report.fertilizer.timing.no_split'))
        ->and($fertilizer['timing'])->toHaveCount(1)
        ->and($fertilizer['timing'][0])->toMatchArray(['title' => ['en' => 'Top dressing', 'hi' => 'टॉप ड्रेसिंग'],
            'start_date' => '2026-12-03', 'end_date' => '2026-12-08'])
        // The current window, as the farmer rescheduled it.
        ->and($fertilizer['timing'][0]['window_label']['en'])->toBe('3 Dec 2026 – 8 Dec 2026')
        // The General amounts stay exactly as approved.
        ->and(flowNutrient($report, 'N')['recommended_quantity'])->toBe('120');
    // Reading the report never creates or changes a timeline activity.
    expect(FarmCropActivity::query()->where('farm_crop_cycle_id', $setup['cycle_id'])->where('status', '!=', 'pending')->count())->toBe(0);
});

test('a saved report keeps the level and range it was rated with after an admin changes the standard', function () {
    $setup = healthReportCrop($this);
    healthReportKnowledge();
    flowRecommendation($setup);
    flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen('250')]);
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $before = flowReport($this, $setup);
    $lowRange = ['status' => 'low', 'min_value' => '0', 'min_operator' => '>=', 'max_value' => '280', 'max_operator' => '<', 'light' => 'red'];
    expect($before['version_label'])->toBe('saved')
        ->and(healthReportMeasurement($before, 'nitrogen'))->toMatchArray(['status' => 'low', 'standard_code' => 'nitrogen_in', 'range' => $lowRange]);

    // The admin lowers the low/medium boundary to 200: 250 would now be medium.
    $ranges = SoilTestStandard::query()->firstWhere('code', 'nitrogen_in')->ranges->keyBy('status_code');
    $ranges['low']->update(['max_value' => '200']);
    $ranges['medium']->update(['min_value' => '200']);
    Once::flush();
    expect(SoilTestClassifier::classify(SoilTestResult::query()->firstWhere('parameter_code', 'nitrogen')->toArray())['status'])->toBe('medium');

    $after = flowReport($this, $setup);
    expect(healthReportMeasurement($after, 'nitrogen'))->toMatchArray(['status' => 'low', 'range' => $lowRange])
        ->and(flowCard($after, 'nitrogen')['status'])->toBe('low')
        ->and(collect($after['technical']['standards'])->firstWhere('code', 'nitrogen_in')['classification_ranges'][0])->toBe($lowRange)
        ->and(flowNutrient($after, 'N'))->toMatchArray(['basis' => 'soil_test', 'recommended_quantity' => '150']);
});
