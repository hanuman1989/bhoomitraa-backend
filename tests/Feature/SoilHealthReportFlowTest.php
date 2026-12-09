<?php

use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\Fertilizer;
use App\Models\FertilizerRecommendation;
use App\Models\SoilTestResult;
use App\Models\User;
use App\Services\SoilReport\SoilReportSections;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * The Soil Health Report end to end through the farmer APIs, with the approved standards configured
 * in config/soil_test_standards.php (nitrogen, potassium): typed values saved with Confirm & Save, or a
 * report read by the mocked provider, checked and saved by the farmer. Lab values are never written
 * to the database directly.
 */

require_once __DIR__.'/../SoilHealthReportFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    Storage::fake('public');
});

/**
 * Rows against the configured standards: N by nitrogen (an explicit zero when high), K₂O by potassium;
 * P₂O₅ has a General row only.
 */
function flowRecommendation(array $setup): FertilizerRecommendation
{
    return healthReportRecommendation($setup, [
        ['N', 'general', '120', null], ['N', 'low', '150', 'nitrogen'], ['N', 'medium', '120', 'nitrogen'], ['N', 'high', '0', 'nitrogen'],
        ['P2O5', 'general', '60', null],
        ['K2O', 'general', '60', null], ['K2O', 'low', '80', 'potassium'], ['K2O', 'medium', '60', 'potassium'], ['K2O', 'high', '30', 'potassium'],
    ]);
}

/** @param  array<string, int|string>  $composition  nutrient code => percent by weight */
function flowProduct(string $english, string $hindi, array $composition): Fertilizer
{
    $fertilizer = Fertilizer::factory()->withTranslations($english, $hindi)
        ->create(['setup_status' => 'completed', 'completed_step' => 5, 'verification_status' => 'verified', 'is_active' => true]);
    foreach ($composition as $code => $percent) {
        $fertilizer->nutrients()->create(['nutrient_code' => $code, 'content_value' => $percent, 'content_unit_code' => 'percent_ww']);
    }

    return $fertilizer;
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

/** @return array<string, mixed> the soil condition card of a lab parameter */
function flowCard(array $report, string $code): array
{
    return collect($report['sections']['soil_condition']['lab'])->firstWhere('parameter_code', $code);
}

/** @return array<string, mixed>|null the fertilizer row shown for a nutrient, wherever it is listed */
function flowNutrient(array $report, string $code): ?array
{
    $fertilizer = $report['sections']['fertilizer'];

    return collect([...$fertilizer['soil_test_rows'], ...$fertilizer['general_rows'], ...$fertilizer['unavailable']])->firstWhere('nutrient_code', $code);
}

test('typed values with the lab’s basis and method are rated by the approved standards and drive problems and fertilizer', function () {
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $recommendation = flowRecommendation($setup);
    $urea = flowProduct('Urea', 'यूरिया', ['N' => 46]);
    $dap = flowProduct('DAP', 'डीएपी', ['N' => 18, 'P2O5' => 46]);
    $mop = flowProduct('MOP', 'एमओपी', ['K2O' => 60]);
    flowProduct('Zinc sulphate', 'जिंक सल्फेट', ['Zn' => 21]);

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
    expect(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen'])
        ->and(flowCard($report, 'potassium'))->toMatchArray(['state' => 'classified', 'status' => 'high', 'standard_code' => 'potassium'])
        ->and(flowCard($report, 'phosphorus'))->toMatchArray(['state' => 'unclassified', 'reason' => 'not_verified'])
        ->and($report['sections']['basis']['soil_test'])->toMatchArray(['state' => 'used', 'confirmed_count' => 3, 'classified_count' => 2,
            'pending_count' => 0, 'used_for' => ['soil_condition', 'problems', 'fertilizer']]);

    // The soil-test rule reads the classified status.
    $findings = $report['sections']['problems']['findings'];
    expect(array_column($findings, 'soil_problem_id'))->toBe([$problems['deficiency']->id])
        ->and($findings[0]['evidence'])->toBe('lab_supported')
        ->and($findings[0]['supporting_lab'][0])->toMatchArray(['parameter_code' => 'nitrogen', 'status' => 'low', 'standard_code' => 'nitrogen']);

    // One row per nutrient: soil test where rated, General apart with the reason and the warning.
    $fertilizer = $report['sections']['fertilizer'];
    expect($fertilizer['recommendation_id'])->toBe($recommendation->id)
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'low', 'standard_code' => 'nitrogen',
            'compared_standard_code' => 'nitrogen', 'recommended_quantity' => '150', 'crop_total' => '150', 'reason' => null])
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'high', 'recommended_quantity' => '30'])
        ->and(flowNutrient($report, 'P2O5'))->toMatchArray(['basis' => 'general', 'reason' => 'no_soil_test_rows', 'recommended_quantity' => '60',
            'compared_standard_code' => null])
        ->and($fertilizer['warning']['text']['en'])->toBe(__('soil_report.fertilizer.warning_partial', ['nutrients' => __('fertilizers.nutrient_codes.P2O5')]));

    // Products that contain a needed nutrient, by composition; alternatives without any amount.
    expect(array_column($fertilizer['nutrient_products'], 'id'))->toBe([$urea->id, $dap->id, $mop->id])
        ->and(array_column($fertilizer['nutrient_products'], 'supplies'))->toBe([['N'], ['N', 'P2O5'], ['K2O']])
        ->and($fertilizer['nutrient_products'][1]['composition_label']['en'])->toBe('N 18 %, P2O5 46 %')
        ->and($fertilizer['product_quantity'])->toBe(['state' => 'unavailable', 'reason' => 'no_approved_allocation_rule'])
        ->and($fertilizer['timing'])->toMatchArray(['state' => 'requires_confirmation', 'activities' => []])
        ->and($fertilizer['existing_plans']['items'])->toBe([])
        ->and($fertilizer['states'])->toBe(['approved_quantity_available', 'product_info_only', 'quantity_unavailable', 'timing_unavailable',
            'lab_confirmation_required', 'expert_review_required']);

    // A high value has an approved explicit zero: none needed, never a missing row.
    $this->patchJson("{$setup['test_url']}/reports/{$saved['id']}/results", ['expected_updated_at' => $saved['updated_at'],
        'results' => ['nitrogen' => flowNitrogen('600')]])->assertOk();
    $report = flowReport($this, $setup);
    expect(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'high', 'recommended_quantity' => '0', 'none_needed' => true])
        ->and($report['sections']['problems']['findings'])->toBe([])
        // Urea and DAP are still listed: DAP for P₂O₅; urea no longer supplies a needed nutrient.
        ->and(array_column($report['sections']['fertilizer']['nutrient_products'], 'id'))->toBe([$dap->id, $mop->id]);
});

test('a report read by the mocked provider is used only after the farmer checks, corrects and saves it', function () {
    // The job runs right after the upload commits, with a fixed provider answer; no external call.
    config(['soil_test_extraction.enabled' => true, 'soil_test_extraction.provider' => 'mock', 'soil_test_extraction.providers.mock.fixture' => 'lab_report']);
    $setup = healthReportCrop($this);
    healthReportKnowledge();
    flowRecommendation($setup);

    $id = soilTestCreate($this, $setup['test_url'], ['files' => [soilTestRealPdf()]])->assertCreated()->json('data.report.id');
    $reading = $this->getJson("{$setup['test_url']}/reports/$id/extraction")->assertOk()->json('data');
    $candidates = collect($reading['candidates'])->keyBy('parameter_code');
    // The printed basis and method are kept as read; a basis that is not printed stays unknown.
    expect($reading['status'])->toBe('review_required')
        ->and(Arr::only($candidates['nitrogen'], ['reported_value', 'unit_code', 'reporting_basis', 'test_method']))
        ->toBe(['reported_value' => '250', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'Alkaline KMnO4'])
        ->and($candidates['potassium']['reporting_basis'])->toBeNull()
        ->and($candidates['phosphorus']['reporting_basis'])->toBe('p2o5');

    // Read values are not results yet: the report is complete, without them.
    $report = flowReport($this, $setup);
    expect(SoilTestResult::query()->count())->toBe(0)
        ->and(array_keys($report['sections']))->toBe(SoilReportSections::ORDER)
        ->and($report['sections']['basis']['soil_test']['state'])->toBe('pending')
        ->and(flowCard($report, 'nitrogen')['state'])->toBe('not_tested')
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'not_tested', 'recommended_quantity' => '120'])
        ->and($report['sections']['fertilizer']['warning']['text'])->toBe(healthReportLang('soil_report.fertilizer.warning'));

    // The farmer adds the potassium basis printed elsewhere on the card, then Verify & Save.
    $fields = ['reported_value', 'unit_code', 'reporting_basis', 'test_method'];
    $this->postJson("{$setup['test_url']}/reports/$id/extraction/confirm", ['attempt_id' => $reading['attempt_id'],
        'report_revision' => $reading['report_revision'], 'confirmed' => true, 'results' => [
            'nitrogen' => Arr::only($candidates['nitrogen'], $fields),
            'phosphorus' => Arr::only($candidates['phosphorus'], $fields),
            'potassium' => [...Arr::only($candidates['potassium'], $fields), 'reporting_basis' => 'available_k'],
        ]])->assertOk();
    expect(SoilTestResult::query()->orderBy('parameter_code')->get(['parameter_code', 'entry_source'])->pluck('entry_source', 'parameter_code')->all())
        ->toBe(['nitrogen' => 'ai_extracted', 'phosphorus' => 'ai_extracted', 'potassium' => 'ai_corrected'])
        ->and(SoilTestResult::query()->whereNull('confirmed_at')->count())->toBe(0);

    $report = flowReport($this, $setup);
    expect(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen'])
        ->and(flowCard($report, 'potassium'))->toMatchArray(['state' => 'classified', 'status' => 'high', 'standard_code' => 'potassium'])
        ->and(flowCard($report, 'phosphorus'))->toMatchArray(['state' => 'unclassified', 'reason' => 'not_verified'])
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'soil_test', 'recommended_quantity' => '150'])
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'soil_test', 'recommended_quantity' => '30'])
        ->and(array_column($report['sections']['problems']['findings'], 'evidence'))->toBe(['lab_supported']);
});

test('a value that cannot be compared stays unclassified with its reason, and only its nutrient falls back to General', function (array $nitrogen, string $reason) {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);
    flowSaveTest($this, $setup, ['nitrogen' => $nitrogen, 'potassium' => flowPotassium('100')]);

    $report = flowReport($this, $setup);
    expect(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'unclassified', 'reason' => $reason])
        ->and(flowCard($report, 'potassium'))->toMatchArray(['state' => 'classified', 'status' => 'low'])
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'unclassified', 'reason_detail' => $reason,
            'compared_standard_code' => 'nitrogen', 'recommended_quantity' => '120'])
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'low', 'recommended_quantity' => '80'])
        // The partial warning names every nutrient on General advice.
        ->and($report['sections']['fertilizer']['warning']['text']['en'])
        ->toBe(__('soil_report.fertilizer.warning_partial', ['nutrients' => __('fertilizers.nutrient_codes.N').', '.__('fertilizers.nutrient_codes.P2O5')]))
        ->and($report['sections']['basis']['soil_test']['state'])->toBe('used');
})->with([
    'basis not given' => [flowNitrogen('250', ['reporting_basis' => null]), 'basis_unknown'],
    'method not given' => [flowNitrogen('250', ['test_method' => null]), 'method_unknown'],
    'unit not given' => [flowNitrogen('250', ['unit_code' => null]), 'unit_unknown'],
    'another unit' => [flowNitrogen('250', ['unit_code' => 'mg_kg']), 'unit_mismatch'],
    'another method (total N)' => [flowNitrogen('250', ['test_method' => 'Kjeldahl']), 'method_mismatch'],
    'a word, not a number' => [flowNitrogen('Trace'), 'no_number'],
    'an approximate value' => [flowNitrogen('~250'), 'approximate'],
    'a value that may be in two levels' => [flowNitrogen('<300'), 'crosses_boundary'],
]);

test('K₂O or elemental K is never compared with the available K standard', function (string $basis) {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);
    flowSaveTest($this, $setup, ['potassium' => flowPotassium('300', ['reporting_basis' => $basis])]);

    $report = flowReport($this, $setup);
    expect(flowCard($report, 'potassium'))->toMatchArray(['state' => 'unclassified', 'reason' => 'basis_mismatch'])
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'general', 'reason_detail' => 'basis_mismatch', 'recommended_quantity' => '60'])
        // Nothing could be compared, so the full warning is shown.
        ->and($report['sections']['fertilizer']['warning']['text'])->toBe(healthReportLang('soil_report.fertilizer.warning'))
        ->and($report['sections']['basis']['soil_test']['state'])->toBe('not_comparable');
})->with(['k2o', 'k']);

test('an unsupported unit is refused before anything is saved, and the report stays available', function () {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);

    soilTestCreate($this, $setup['test_url'], ['results' => ['nitrogen' => flowNitrogen('250', ['unit_code' => 'percent'])]])
        ->assertUnprocessable()->assertJsonValidationErrors('results.nitrogen.unit_code');

    $report = flowReport($this, $setup);
    expect(DB::table('soil_tests')->count())->toBe(0)
        ->and($report['basis'])->toBe('none')
        ->and($report['sections']['basis']['soil_test']['state'])->toBe('none')
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'no_soil_test']);
});

test('rows saved under a retired standard are kept but never matched to a current status: the General row is used', function () {
    $setup = healthReportCrop($this);
    // Saved before the parameter-keyed standards; n_v1 is archived (config/soil_test_standards_archive.php).
    healthReportRecommendation($setup, [['N', 'general', '120', null], ['N', 'low', '150', 'n_v1'], ['N', 'medium', '130', 'n_v1']]);
    flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen()]);

    $report = flowReport($this, $setup);
    expect(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen'])
        ->and(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'retired_standard', 'recommended_quantity' => '120'])
        ->and(flowNutrient($report, 'N')['reason_label']['en'])->toBe(__('soil_report.fertilizer.reasons.retired_standard'))
        ->and(DB::table('fertilizer_recommendation_nutrients')->where('soil_test_standard_code', 'n_v1')->count())->toBe(2);
});

test('a known level without its own row says so; a tested nutrient without any row is unavailable, never zero', function () {
    $setup = healthReportCrop($this);
    // No N row for "low", and no K₂O row at all.
    healthReportRecommendation($setup, [['N', 'general', '120', null], ['N', 'medium', '120', 'nitrogen']]);
    flowSaveTest($this, $setup, ['nitrogen' => flowNitrogen(), 'potassium' => flowPotassium()]);

    $report = flowReport($this, $setup);
    expect(flowNutrient($report, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'no_status_row', 'reason_detail' => 'low',
        'compared_standard_code' => 'nitrogen', 'recommended_quantity' => '120', 'none_needed' => false])
        ->and(flowNutrient($report, 'N')['reason_label']['en'])->toBe('Status-specific recommendation unavailable for “Low”')
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'unavailable', 'reason' => 'no_rows', 'recommended_quantity' => null, 'none_needed' => false])
        ->and($report['sections']['fertilizer']['warning']['text']['en'])
        ->toBe(__('soil_report.fertilizer.warning_partial', ['nutrients' => __('fertilizers.nutrient_codes.N')]));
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
    expect(flowCard($report, 'potassium')['state'])->toBe('pending')
        ->and(flowNutrient($report, 'K2O'))->toMatchArray(['basis' => 'general', 'reason' => 'pending'])
        ->and(flowCard($report, 'nitrogen'))->toMatchArray(['state' => 'classified', 'status' => 'medium'])
        ->and($report['sections']['basis']['soil_test'])->toMatchArray(['pending_count' => 1, 'confirmed_count' => 1]);
});

test('a soil test that disagrees keeps the assessment problem, which then needs confirmation; physical problems stay', function () {
    // Synthetic EC standard for this test only, in place of the shipped one (not approved yet).
    config()->set('soil_test_standards.sources.fixture', ['title' => 'Synthetic test fixture', 'url' => 'https://example.test/classification-fixture']);
    config()->set('soil_test_standards.method_aliases.fixture_method', []);
    config()->set('soil_test_standards.standards.electrical_conductivity', soilStandard(['unit_code' => 'ds_m',
        'reporting_basis' => 'water_extract_25c', 'compatible_nutrient_codes' => [], 'labels' => ['en' => 'Fixture EC standard']]));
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
    $findings = collect($report['sections']['problems']['findings'])->keyBy('soil_problem_id');
    expect($report['basis'])->toBe('combined')
        ->and($findings->keys()->all())->toBe([$problems['waterlogging']->id, $salinity->id, $problems['compaction']->id])
        ->and($findings[$salinity->id])->toMatchArray(['evidence' => 'requires_confirmation', 'evidence_all' => ['reported'],
            'lab_note' => healthReportLang('soil_report.problems.lab_notes.requires_confirmation')])
        ->and($findings[$salinity->id]['contradicting_lab'][0])->toMatchArray(['parameter_code' => 'electrical_conductivity', 'status' => 'low', 'expected' => ['high']])
        ->and($findings[$salinity->id]['treatments_count'])->toBe(1)
        ->and($findings[$problems['waterlogging']->id])->toMatchArray(['evidence' => 'reported',
            'lab_note' => healthReportLang('soil_report.problems.lab_notes.inconclusive')])
        ->and($report['sections']['basis']['soil_test']['used_for'])->toBe(['soil_condition', 'problems']);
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
    expect(array_keys($report['sections']))->toBe(SoilReportSections::ORDER)
        ->and($report['sections']['basis']['basis'])->toBe($basis)
        ->and($report['version_label'])->toBe($version)
        ->and($report['sections']['fertilizer']['state'])->toBe('available')
        ->and($report['sections']['technical']['collapsed'])->toBeTrue();
    $this->postJson($setup['report_url'])->assertSuccessful()
        ->assertJsonPath('message', __($version === 'live' ? 'soil_report.regenerate.live' : 'soil_report.regenerate.unchanged'));
})->with([
    'assessment only' => [true, false, 'assessment_only', 'saved'],
    'soil test only' => [false, true, 'lab_only', 'live'],
    'combined' => [true, true, 'combined', 'saved'],
    'no evidence' => [false, false, 'limited', 'live'],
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

test('timing comes only from the crop’s own fertilizer activities, and planned fertilizer is listed but never subtracted', function () {
    $setup = healthReportCrop($this);
    flowRecommendation($setup);
    $template = CropActivityTemplate::factory()->for($setup['crop'], 'crop')->withTitles('Top dressing', 'टॉप ड्रेसिंग')
        ->create(['category_id' => $setup['template']->category_id, 'is_active' => true, 'schedule_type' => 'after_sowing',
            'start_offset_days' => 30, 'end_offset_days' => 35, 'smart_actions' => ['fertilizer_recommendation']]);
    FarmCropActivity::query()->create(['farm_crop_cycle_id' => $setup['cycle_id'], 'crop_activity_template_id' => $template->id,
        'planned_start_date' => '2026-12-01', 'planned_end_date' => '2026-12-06', 'start_date' => '2026-12-03', 'end_date' => '2026-12-08']);
    FarmCropCycle::query()->findOrFail($setup['cycle_id'])->fertilizerPlans()
        ->create(['custom_name' => 'Farmyard manure', 'quantity_mode' => 'custom', 'planned_quantity' => '500', 'quantity_unit_code' => 'kg']);

    $fertilizer = flowReport($this, $setup)['sections']['fertilizer'];
    expect($fertilizer['timing'])->toMatchArray(['state' => 'timeline', 'note' => healthReportLang('soil_report.fertilizer.timing.no_split')])
        ->and($fertilizer['timing']['activities'])->toHaveCount(1)
        ->and($fertilizer['timing']['activities'][0])->toMatchArray(['title' => ['en' => 'Top dressing', 'hi' => 'टॉप ड्रेसिंग'],
            'start_date' => '2026-12-03', 'end_date' => '2026-12-08', 'planned_start_date' => '2026-12-01', 'planned_end_date' => '2026-12-06', 'status' => 'pending'])
        // The current window, as the farmer rescheduled it.
        ->and($fertilizer['timing']['activities'][0]['window_label']['en'])->toBe('3 Dec 2026 – 8 Dec 2026')
        ->and($fertilizer['states'])->not->toContain('timing_unavailable')
        // Shown as planned; the General amounts stay exactly as approved.
        ->and($fertilizer['existing_plans']['items'][0])->toMatchArray(['name' => ['en' => 'Farmyard manure', 'hi' => 'Farmyard manure'],
            'planned_quantity' => '500', 'quantity_unit_code' => 'kg'])
        ->and($fertilizer['existing_plans']['note'])->toBe(healthReportLang('soil_report.fertilizer.existing.not_subtracted'))
        ->and(collect($fertilizer['general_rows'])->firstWhere('nutrient_code', 'N')['recommended_quantity'])->toBe('120');
    // Reading the report never creates or changes a timeline activity.
    expect(FarmCropActivity::query()->where('farm_crop_cycle_id', $setup['cycle_id'])->where('status', '!=', 'pending')->count())->toBe(0);
});
