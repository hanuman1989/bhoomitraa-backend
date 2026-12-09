<?php

use App\Models\FarmerSoilReport;
use App\Models\FertilizerRecommendation;
use App\Models\User;
use App\Services\SoilReport\SoilReportBuilder;
use App\Services\SoilReport\SoilReportSections;
use App\Services\SoilTest\SoilTestClassifier;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../SoilHealthReportFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    Storage::fake('public');
    useSoilStandards(['nitrogen' => soilStandard()]);
});

test('a crop with an assessment only shows its stored report with every section and the summary', function () {
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $treatments = healthReportTreatments($problems);
    healthReportRecommendation($setup, [['N', 'general', '80.0000', null], ['N', 'low', '100', null], ['P2O5', 'general', '40', null]]);
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $stored = FarmerSoilReport::query()->sole();

    $data = null;
    expect(healthReportWrites(function () use ($setup, &$data): void {
        $data = $this->getJson($setup['report_url'])->assertOk()->assertJsonPath('message', __('soil_report.messages.retrieved'))
            ->assertJsonPath('pagination', null)->json('data');
    }))->toBe(0);

    expect($data)->toMatchArray(['id' => $stored->id, 'version_label' => 'saved', 'basis' => 'assessment', 'revision' => 1, 'can_regenerate' => true,
        'newer_evidence_available' => false, 'newer_evidence_notice' => null]);
    expect(array_keys($data['sections']))->toBe(SoilReportSections::ORDER);
    foreach (array_values($data['sections']) as $index => $section) {
        expect(array_slice(array_keys($section), 0, 4))->toBe(['number', 'key', 'title', 'empty_state'])
            ->and($section['number'])->toBe($index + 1);
    }
    $sections = $data['sections'];
    expect($sections['header'])->toMatchArray(['soil_test' => null, 'soil_test_date_label' => healthReportLang('soil_report.header.not_available')])
        ->and($sections['header']['area'])->toMatchArray(['scope' => 'crop_area', 'cultivated_area' => '1', 'area_unit' => 'hectare',
            'text' => ['en' => '1 Hectare', 'hi' => '1 हेक्टेयर']])
        ->and($sections['header']['assessed_at_label']['en'])->toBe('24 Nov 2026');
    expect($sections['basis'])->toMatchArray(['basis' => 'assessment_only', 'soil_test_note' => healthReportLang('soil_report.basis.soil_test_optional')]);
    expect($sections['soil_condition'])->toMatchArray(['lab' => [], 'answers_empty_state' => null,
        'lab_empty_state' => healthReportLang('soil_report.sections.soil_condition.empty_state.not_tested')]);
    expect(array_column(array_column($sections['problems']['findings'], 'name'), 'en'))->toBe(['Waterlogging', 'Soil Compaction'])
        ->and(array_column($sections['problems']['findings'], 'lab_note'))->toBe([null, null]);

    // Without a soil test every nutrient uses its General row, shown apart with the warning; never the low row.
    $fertilizer = $sections['fertilizer'];
    expect($fertilizer)->toMatchArray(['state' => 'available', 'soil_test_rows' => [], 'unavailable' => [], 'crop_total_note' => null, 'update_report' => false,
        'warning' => ['title' => healthReportLang('soil_report.fertilizer.warning_title'), 'text' => healthReportLang('soil_report.fertilizer.warning')]]);
    expect(Arr::map($fertilizer['general_rows'], fn (array $row): array => Arr::only($row, ['nutrient_code', 'basis', 'recommended_quantity', 'crop_total', 'reason'])))->toBe([
        ['nutrient_code' => 'N', 'basis' => 'general', 'recommended_quantity' => '80', 'crop_total' => '80', 'reason' => 'no_soil_test'],
        ['nutrient_code' => 'P2O5', 'basis' => 'general', 'recommended_quantity' => '40', 'crop_total' => '40', 'reason' => 'no_soil_test_rows'],
    ]);
    expect($fertilizer['general_rows'][0]['quantity_label']['en'])->toBe('80 kg per hectare')
        ->and($fertilizer['general_rows'][0]['crop_total_label']['en'])->toBe('For your 1 Hectare crop: about 80 kg');
    // Compost is linked only through the gypsum check, which waits for a soil test.
    expect($fertilizer['products'])->toHaveCount(1)
        ->and($fertilizer['products'][0])->toMatchArray(['id' => $treatments['compost']->id, 'conditional' => true]);

    $summary = $data['summary'];
    expect(array_column($summary['questions'], 'key'))->toBe(['soil_status', 'problems', 'what_when', 'take_care']);
    expect(healthReportAnswer($data, 'soil_status'))->toMatchArray(['light' => 'yellow', 'note' => null]);
    expect(array_column(healthReportAnswer($data, 'what_when')['tasks'], 'treatment_id'))->toBe([$treatments['ploughing']->id]);
    expect(array_column(healthReportAnswer($data, 'take_care')['lines'], 'en'))->toBe([
        __('soil_report.fertilizer.warning'), 'Do these only after a soil test: Gypsum check.', 'Ask an expert first: Deep ploughing.']);
    expect($summary['listen_text']['en'])->toStartWith('Needs some care. Waterlogging, Soil Compaction. 1. 5 days before sowing: Deep ploughing. No compatible soil laboratory test')
        ->and($summary['listen_text']['en'])->toEndWith('Gypsum check. Ask an expert first: Deep ploughing.')
        ->and($summary['listen_text']['hi'])->toStartWith('थोड़ी देखभाल चाहिए। जलभराव, मिट्टी का संघनन। 1. ');

    expect(healthReportAction($data, 'add_soil_test'))->toMatchArray(['available' => true, 'optional' => true])
        ->and(healthReportAction($data, 'update_report'))->toMatchArray(['available' => true, 'highlight' => false]);
    $this->assertDatabaseCount('farmer_soil_reports', 1);
});

test('a crop with only a soil test gets a report built on read that is never stored', function () {
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $treatments = healthReportTreatments($problems);
    $recommendation = healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', null], ['N', 'medium', '80', null], ['P2O5', 'general', '40', null]]);
    $test = healthReportSoilTest($this, $setup, '8');

    $data = null;
    expect(healthReportWrites(function () use ($setup, &$data): void {
        $data = $this->getJson($setup['report_url'])->assertOk()->json('data');
    }))->toBe(0);

    expect($data)->toMatchArray(['id' => null, 'assessment_id' => null, 'revision' => null, 'version_label' => 'live', 'basis' => 'soil_test',
        'can_regenerate' => false, 'newer_evidence_available' => false, 'not_checked' => null, 'soil_test_cta' => null]);
    $sections = $data['sections'];
    expect($sections['basis']['basis'])->toBe('lab_only')
        ->and($sections['header']['soil_test'])->toMatchArray(['soil_test_id' => $test['id'], 'date' => '2026-11-20', 'is_old' => false])
        ->and($sections['header']['assessed_at_label'])->toBe(healthReportLang('soil_report.header.not_done'))
        ->and($sections['soil_condition']['answers_empty_state'])->toBe(healthReportLang('soil_report.sections.soil_condition.empty_state.no_assessment'));
    expect($sections['soil_condition']['lab'][0])->toMatchArray(['parameter_code' => 'nitrogen', 'state' => 'classified', 'status' => 'low', 'light' => 'red',
        'standard_code' => 'nitrogen', 'reason' => null, 'status_label' => healthReportLang('soil_report.lab_statuses.low')])
        ->and($sections['soil_condition']['lab'][0]['value_label']['en'])->toBe('8 kg/ha');

    expect($sections['problems']['findings'])->toHaveCount(1)
        ->and($sections['problems']['findings'][0])->toMatchArray(['soil_problem_id' => $problems['deficiency']->id, 'evidence' => 'lab_supported', 'light' => 'red'])
        ->and($sections['problems']['findings'][0]['supporting_lab'][0])->toMatchArray(['parameter_code' => 'nitrogen', 'status' => 'low']);

    // Nitrogen uses the row of its own tested level; phosphorus has only a General row and is shown apart.
    $fertilizer = $sections['fertilizer'];
    expect($fertilizer['recommendation_id'])->toBe($recommendation->id)
        ->and(Arr::only($fertilizer['soil_test_rows'][0], ['nutrient_code', 'basis', 'soil_status', 'standard_code', 'recommended_quantity', 'reason']))
        ->toBe(['nutrient_code' => 'N', 'basis' => 'soil_test', 'soil_status' => 'low', 'standard_code' => 'nitrogen', 'recommended_quantity' => '100', 'reason' => null])
        ->and(array_column($fertilizer['general_rows'], 'nutrient_code'))->toBe(['P2O5'])
        ->and($fertilizer['warning']['text']['en'])->toBe(__('soil_report.fertilizer.warning_partial', ['nutrients' => __('fertilizers.nutrient_codes.P2O5')]))
        ->and($fertilizer['products'][0])->toMatchArray(['id' => $treatments['compost']->id, 'conditional' => false]);

    expect(healthReportAnswer($data, 'soil_status')['light'])->toBe('red')
        ->and(array_column(healthReportAnswer($data, 'what_when')['tasks'], 'treatment_id'))->toBe([$treatments['top_up']->id]);
    expect(healthReportAction($data, 'add_soil_test')['available'])->toBeFalse()
        ->and(healthReportAction($data, 'review_soil_test'))->toMatchArray(['available' => true, 'pending_count' => 0])
        ->and(healthReportAction($data, 'new_assessment')['label'])->toBe(healthReportLang('soil_report.next_actions.do_assessment'))
        ->and(healthReportAction($data, 'update_report')['available'])->toBeFalse();
    // The report keeps the exact definition it compared with, so its meaning survives a later change of the standard.
    expect($sections['technical']['standards'])->toBe([['code' => 'nitrogen', 'source' => 'Synthetic test fixture',
        'source_reference' => 'Synthetic test fixture only; not an agricultural standard.', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n',
        'test_method' => 'fixture_method', 'classification_ranges' => soilStandard()['classification_ranges'],
        'fingerprint' => SoilTestClassifier::fingerprint(soilStandard()), 'retired' => false]]);

    // "Update report" has nothing to store: the report is built on read, and the message says so.
    expect(healthReportWrites(fn () => $this->postJson($setup['report_url'])->assertOk()
        ->assertJsonPath('message', __('soil_report.regenerate.live'))->assertJsonPath('data.version_label', 'live')))->toBe(0);
    $this->assertDatabaseCount('farmer_soil_reports', 0);
});

test('an assessment and a soil test make one combined report, and the test never removes a physical problem it cannot measure', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'potassium' => soilStandard(['reporting_basis' => 'available_k',
        'compatible_nutrient_codes' => ['K2O'], 'labels' => ['en' => 'Fixture potassium standard']])]);
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    // Potassium is not tested, so this rule stays unknown and does not move Soil Compaction.
    healthReportRule($problems['compaction'], ['potassium=high'], 'lab_supported');
    $treatments = healthReportTreatments($problems);
    healthReportSoilTest($this, $setup, '8');
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data');
    expect($data)->toMatchArray(['version_label' => 'saved', 'basis' => 'combined', 'newer_evidence_available' => false]);
    expect(FarmerSoilReport::query()->sole()->only(['basis', 'farm_crop_cycle_id']))->toBe(['basis' => 'combined', 'farm_crop_cycle_id' => $setup['cycle_id']]);
    $sections = $data['sections'];
    expect($sections['basis']['basis'])->toBe('combined')
        ->and(array_column($sections['problems']['findings'], 'soil_problem_id'))->toBe([$problems['deficiency']->id, $problems['waterlogging']->id, $problems['compaction']->id])
        ->and(array_column($sections['problems']['findings'], 'evidence'))->toBe(['lab_supported', 'reported', 'reported'])
        ->and($sections['problems']['findings'][2]['sources'])->toBe(['assessment'])
        // The physical problems stay; the test can neither confirm nor rule them out.
        ->and(array_column($sections['problems']['findings'], 'lab_note'))->toBe([null,
            healthReportLang('soil_report.problems.lab_notes.inconclusive'), healthReportLang('soil_report.problems.lab_notes.inconclusive')])
        ->and($sections['basis']['soil_test'])->toMatchArray(['state' => 'used', 'used_for' => ['soil_condition', 'problems']]);
    expect(array_map(fn (array $card): array => Arr::only($card, ['parameter_code', 'state']), $sections['soil_condition']['lab']))
        ->toBe([['parameter_code' => 'nitrogen', 'state' => 'classified'], ['parameter_code' => 'potassium', 'state' => 'not_tested']]);

    // Each treatment is in the plan once, by plan column, then day count; the conditional one is not a task.
    expect(array_column(healthReportAnswer($data, 'what_when')['tasks'], 'treatment_id'))->toBe([$treatments['top_up']->id, $treatments['ploughing']->id])
        ->and($data['treatments'][$treatments['gypsum']->id])->toMatchArray(['conditional' => true, 'conditional_label' => healthReportLang('soil_report.treatments.conditional')]);
    // Compost is usable now through the top-up, even though the gypsum check waits for a soil test.
    expect($sections['fertilizer']['products'])->toHaveCount(1)
        ->and($sections['fertilizer']['products'][0])->toMatchArray(['conditional' => false, 'treatment_ids' => [$treatments['top_up']->id, $treatments['gypsum']->id]]);
    expect(healthReportAnswer($data, 'soil_status')['light'])->toBe('red')
        ->and(array_column(healthReportAnswer($data, 'problems')['items'], 'evidence'))->toBe(['lab_supported', 'reported', 'reported']);
});

test('newer evidence is flagged, and Update report adds a version and keeps the old one', function () {
    $setup = healthReportCrop($this);
    healthReportTreatments(healthReportKnowledge());
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $first = FarmerSoilReport::query()->sole();
    $test = healthReportSoilTest($this, $setup, '8');

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data');
    expect($data)->toMatchArray(['id' => $first->id, 'basis' => 'assessment', 'newer_evidence_available' => true,
        'newer_evidence_notice' => healthReportLang('soil_report.newer_evidence')])
        ->and(healthReportAction($data, 'update_report'))->toMatchArray(['available' => true, 'highlight' => true]);

    $updated = $this->postJson($setup['report_url'])->assertCreated()->assertJsonPath('message', __('soil_report.regenerate.updated'))->json('data');
    expect($updated)->toMatchArray(['revision' => 2, 'basis' => 'combined', 'newer_evidence_available' => false]);
    expect($first->fresh()->superseded_at)->not->toBeNull();
    $this->assertDatabaseCount('farmer_soil_reports', 2);
    $this->postJson($setup['report_url'])->assertOk()->assertJsonPath('message', __('soil_report.regenerate.unchanged'))->assertJsonPath('data.revision', 2);

    // A corrected value is newer evidence; the same values saved again are not.
    $this->patchJson("{$setup['test_url']}/reports/{$test['id']}/results", ['expected_updated_at' => $test['updated_at'],
        'results' => ['nitrogen' => ['reported_value' => '25', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method']]])->assertOk();
    $this->getJson($setup['report_url'])->assertOk()->assertJsonPath('data.newer_evidence_available', true);
    // A new assessment is newer evidence too, and its own report is the crop's report from then on.
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->getJson($setup['report_url'])->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('data.newer_evidence_available', false);
});

test('a soil test value waiting for confirmation is not used until the farmer saves it', function () {
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', null]]);
    $test = healthReportSoilTest($this, $setup, '8');
    expect(DB::table('soil_test_results')->value('confirmed_at'))->not->toBeNull();
    // A manual value saved before typed values counted as confirmed.
    DB::table('soil_test_results')->update(['confirmed_at' => null]);

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data');
    expect($data['sections']['soil_condition']['lab'][0])->toMatchArray(['state' => 'pending', 'status' => null, 'light' => 'grey',
        'status_label' => healthReportLang('soil_report.soil_condition.states.pending')])
        ->and($data['sections']['basis']['basis'])->toBe('limited')
        ->and(healthReportAction($data, 'review_soil_test'))->toMatchArray(['available' => true, 'pending_count' => 1])
        ->and($data['sections']['fertilizer']['general_rows'][0])->toMatchArray(['nutrient_code' => 'N', 'reason' => 'pending'])
        ->and(healthReportAnswer($data, 'soil_status')['light'])->toBe('grey');

    // Saving the value again confirms it. A typed nitrogen value has no reporting basis, so it is not compared.
    $this->patchJson("{$setup['test_url']}/reports/{$test['id']}/results", ['expected_updated_at' => $test['updated_at'],
        'results' => ['nitrogen' => ['reported_value' => '8', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method']]])->assertOk();
    expect(DB::table('soil_test_results')->value('confirmed_at'))->not->toBeNull();
    $card = $this->getJson($setup['report_url'])->assertOk()->json('data.sections.soil_condition.lab.0');
    expect($card)->toMatchArray(['state' => 'unclassified', 'reason' => 'basis_unknown',
        'reason_label' => ['en' => 'Could not compare: '.__('soil_report.soil_condition.reasons.basis_unknown'),
            'hi' => __('soil_report.soil_condition.could_not_compare', ['reason' => __('soil_report.soil_condition.reasons.basis_unknown', [], 'hi')], 'hi')]]);
});

test('fertilizer guidance uses the one most specific recommendation and none when two fit equally', function () {
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    $variety = healthReportRecommendation($setup, [['N', 'general', '90', null]], $setup['variety']->id);

    $fertilizer = $this->getJson($setup['report_url'])->assertOk()->json('data.sections.fertilizer');
    expect($fertilizer)->toMatchArray(['state' => 'available', 'recommendation_id' => $variety->id, 'empty_state' => null])
        ->and($fertilizer['general_rows'][0]['recommended_quantity'])->toBe('90');

    $other = healthReportRecommendation($setup, [['N', 'general', '70', null]], $setup['variety']->id);
    $fertilizer = $this->getJson($setup['report_url'])->assertOk()->json('data.sections.fertilizer');
    expect($fertilizer)->toMatchArray(['state' => 'conflicting', 'recommendation_id' => null, 'general_rows' => [], 'soil_test_rows' => [],
        'empty_state' => healthReportLang('soil_report.fertilizer.unavailable.conflicting')])
        ->and($this->getJson($setup['report_url'])->json('data.sections.technical.recommendation'))->toBeNull();

    $variety->delete();
    $other->delete();
    FertilizerRecommendation::query()->delete();
    expect($this->getJson($setup['report_url'])->assertOk()->json('data.sections.fertilizer.empty_state'))
        ->toBe(healthReportLang('soil_report.fertilizer.unavailable.no_recommendation'));
});

test('each nutrient shows one row: an explicit zero is none needed, a missing row is never zero, amounts are never added', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'potassium' => soilStandard(['reporting_basis' => 'available_k',
        'compatible_nutrient_codes' => ['K2O'], 'labels' => ['en' => 'Fixture potassium standard']])]);
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '0', null], ['N', 'medium', '60', null]]);
    $test = soilTestCreate($this, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        'nitrogen' => ['reported_value' => '8', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method'],
        'potassium' => ['reported_value' => '30', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'nitrogen')->update(['reporting_basis' => 'available_n']);
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'potassium')->update(['reporting_basis' => 'available_k']);

    $fertilizer = $this->getJson($setup['report_url'])->assertOk()->json('data.sections.fertilizer');
    expect($fertilizer['soil_test_rows'])->toHaveCount(1)
        ->and($fertilizer['soil_test_rows'][0])->toMatchArray(['nutrient_code' => 'N', 'soil_status' => 'low', 'recommended_quantity' => '0', 'crop_total' => '0',
            'none_needed' => true, 'none_needed_label' => healthReportLang('soil_report.fertilizer.none_needed')])
        // The General nitrogen row is not shown next to the soil-test row, and nothing is added up.
        ->and($fertilizer['general_rows'])->toBe([])
        ->and($fertilizer['warning'])->toBeNull();
    // Potassium was tested, but the recommendation has no row for K2O: unavailable, not zero.
    expect($fertilizer['unavailable'])->toHaveCount(1)
        ->and($fertilizer['unavailable'][0])->toMatchArray(['nutrient_code' => 'K2O', 'basis' => 'unavailable', 'recommended_quantity' => null,
            'none_needed' => false, 'reason' => 'no_rows', 'reason_label' => healthReportLang('soil_report.fertilizer.reasons.no_rows')]);

    // No row for the tested level: the General row, with the reason and the partial warning.
    DB::table('fertilizer_recommendation_nutrients')->where('soil_status', 'low')->delete();
    $fertilizer = $this->getJson($setup['report_url'])->assertOk()->json('data.sections.fertilizer');
    expect($fertilizer['general_rows'][0])->toMatchArray(['nutrient_code' => 'N', 'recommended_quantity' => '80', 'reason' => 'no_status_row'])
        ->and($fertilizer['general_rows'][0]['reason_label']['en'])->toBe('Status-specific recommendation unavailable for “Low”')
        ->and($fertilizer['warning']['text']['en'])->toBe(__('soil_report.fertilizer.warning_partial', ['nutrients' => __('fertilizers.nutrient_codes.N')]));
});

test('a row saved under a retired standard is never matched to a current status: the General row is used until it is reviewed', function () {
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', 'n_v1']]);
    healthReportSoilTest($this, $setup, '8');

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data.sections');
    expect($data['soil_condition']['lab'][0])->toMatchArray(['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen'])
        ->and($data['fertilizer']['soil_test_rows'])->toBe([])
        ->and($data['fertilizer']['general_rows'][0])->toMatchArray(['nutrient_code' => 'N', 'recommended_quantity' => '80', 'reason' => 'retired_standard',
            'reason_label' => healthReportLang('soil_report.fertilizer.reasons.retired_standard')]);
});

test('each result is rated on its own: a parameter without an approved standard never blocks another', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'potassium' => soilStandard(['reporting_basis' => 'available_k', 'is_verified' => false])]);
    $setup = healthReportCrop($this);
    $test = soilTestCreate($this, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        'nitrogen' => ['reported_value' => '8', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method'],
        'potassium' => ['reported_value' => '30', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method'],
        'zinc' => ['reported_value' => '0.4', 'unit_code' => 'mg_kg', 'test_method' => 'DTPA']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'nitrogen')->update(['reporting_basis' => 'available_n']);
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'potassium')->update(['reporting_basis' => 'available_k']);

    $sections = $this->getJson($setup['report_url'])->assertOk()->json('data.sections');
    $lab = collect($sections['soil_condition']['lab'])->keyBy('parameter_code');
    expect($lab['nitrogen'])->toMatchArray(['state' => 'classified', 'status' => 'low', 'light' => 'red'])
        ->and($lab['potassium'])->toMatchArray(['state' => 'unclassified', 'reason' => 'not_verified', 'standard_code' => null, 'light' => 'grey',
            'reason_label' => SoilReportSections::reasonLabel('not_verified')])
        ->and($lab['zinc'])->toMatchArray(['state' => 'unclassified', 'reason' => 'no_standard', 'light' => 'grey'])
        ->and($sections['basis']['basis'])->toBe('lab_only');
});

test('a status whose scale has no approved severity has no light, and an ICAR high is never shown as excess', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'zinc' => soilStandard(['unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_zn',
        'compatible_nutrient_codes' => [], 'classification_ranges' => [
            ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.6, 'max_operator' => '<='],
            ['status' => 'adequate', 'min_value' => 0.6, 'min_operator' => '>', 'max_value' => 1.8, 'max_operator' => '<='],
            ['status' => 'high', 'min_value' => 1.8, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
        ]])]);
    $setup = healthReportCrop($this);
    $test = soilTestCreate($this, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        'nitrogen' => ['reported_value' => '25', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method'],
        'zinc' => ['reported_value' => '2.5', 'unit_code' => 'mg_kg', 'test_method' => 'fixture_method']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'nitrogen')->update(['reporting_basis' => 'available_n']);
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'zinc')->update(['reporting_basis' => 'extractable_zn']);

    $sections = $this->getJson($setup['report_url'])->assertOk()->json('data.sections');
    $lab = collect($sections['soil_condition']['lab'])->keyBy('parameter_code');
    expect($lab['nitrogen'])->toMatchArray(['state' => 'classified', 'status' => 'high', 'light' => 'green'])
        ->and($lab['zinc'])->toMatchArray(['state' => 'classified', 'status' => 'high', 'light' => null,
            'status_label' => healthReportLang('soil_report.lab_statuses.high')])
        ->and(collect($sections['technical']['standards'])->firstWhere('code', 'zinc'))->toMatchArray(['retired' => false,
            'fingerprint' => SoilTestClassifier::fingerprint(config('soil_test_standards.standards.zinc'))]);
});

test('the crop total uses the crop area only, and is left out for an area unit with no approved conversion', function () {
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    DB::table('farm_crop_cycles')->where('id', $setup['cycle_id'])->update(['cultivated_area' => '1.36', 'area_unit' => 'acre']);

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data.sections');
    $row = $data['fertilizer']['general_rows'][0];
    expect($row['crop_total'])->toStartWith('44.0297978')
        ->and($row['crop_total_label'])->toBe(['en' => 'For your 1.36 Acre crop: about 44.03 kg', 'hi' => __('soil_report.fertilizer.crop_total',
            ['area' => '1.36 एकड़', 'total' => '44.03', 'unit' => __('soil_report.fertilizer.units.kg', [], 'hi')], 'hi')])
        ->and($data['header']['area']['text']['en'])->toBe('1.36 Acre');

    DB::table('farm_crop_cycles')->where('id', $setup['cycle_id'])->update(['area_unit' => 'bigha']);
    $fertilizer = $this->getJson($setup['report_url'])->assertOk()->json('data.sections.fertilizer');
    expect($fertilizer['general_rows'][0])->toMatchArray(['recommended_quantity' => '80', 'crop_total' => null, 'crop_total_label' => null])
        ->and($fertilizer['crop_total_note']['en'])->toBe('A total for your crop is not shown: its area unit (1.36 bigha) has no approved conversion.');
});

test('a soil test saved on another crop with an unknown area is never used for this crop', function () {
    $setup = healthReportCrop($this);
    $second = soilTestSecondCrop($this, $setup);
    healthReportSoilTest($this, [...$setup, 'test_url' => $second['url']], '8');

    expect($this->getJson($setup['report_url'])->assertOk()->json('data.sections.header.soil_test'))->toBeNull();
    // On its own crop it counts, and the header says which area it describes.
    expect($this->getJson("/api/account/farm-crops/{$second['cycle_id']}/soil-health-report")->assertOk()->json('data.sections.header.soil_test'))
        ->toMatchArray(['area_scope' => 'crop_area', 'area_label' => healthReportLang('soil_assessment.areas.crop_area')]);
});

test('an old soil test is still used, with a warning line from the configured age', function () {
    $setup = healthReportCrop($this);
    healthReportSoilTest($this, $setup, '8', '2024-10-01');

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data');
    expect($data['sections']['header']['soil_test'])->toMatchArray(['is_old' => true, 'age_label' => ['en' => '2 years', 'hi' => trans_choice('soil_report.age.years', 2, ['count' => 2], 'hi')]])
        ->and($data['sections']['soil_condition']['lab'][0]['status'])->toBe('low')
        ->and(array_column(healthReportAnswer($data, 'take_care')['lines'], 'en'))->toContain('Your soil test of 1 Oct 2024 is 2 years old. A new test gives better advice.');

    config()->set('soil_report.old_test_warning_months', 36);
    expect($this->getJson($setup['report_url'])->assertOk()->json('data.sections.header.soil_test.is_old'))->toBeFalse();
});

test('a farm without any evidence gets a limited report that is never stored', function () {
    $setup = healthReportCrop($this);

    $data = null;
    expect(healthReportWrites(function () use ($setup, &$data): void {
        $data = $this->getJson($setup['farm_report_url'])->assertOk()->json('data');
    }))->toBe(0);
    expect($data)->toMatchArray(['id' => null, 'version_label' => 'live', 'basis' => 'none', 'area_scope' => 'farm', 'findings' => [], 'no_findings' => null,
        'summary_label' => healthReportLang('soil_report.summary.no_evidence')]);
    $sections = $data['sections'];
    expect($sections['header'])->toMatchArray(['crop' => null, 'soil_test' => null])
        ->and($sections['basis']['basis'])->toBe('limited')
        ->and($sections['problems']['empty_state'])->toBe(healthReportLang('soil_report.sections.problems.empty_state.no_evidence'))
        ->and($sections['treatments']['empty_state'])->toBe(healthReportLang('soil_report.sections.treatments.empty_state.no_evidence'))
        ->and($sections['fertilizer'])->toMatchArray(['state' => 'no_crop', 'empty_state' => healthReportLang('soil_report.fertilizer.select_crop')]);
    expect(healthReportAnswer($data, 'soil_status'))->toMatchArray(['light' => 'grey', 'status_label' => healthReportLang('soil_report.summary.status.grey')])
        ->and(healthReportAnswer($data, 'problems')['empty_text'])->toBe(healthReportLang('soil_report.summary.no_evidence'))
        ->and(healthReportAnswer($data, 'what_when')['empty_text'])->toBe(healthReportLang('soil_report.summary.assess_first'))
        ->and(healthReportAnswer($data, 'take_care')['lines'])->toBe([healthReportLang('soil_report.summary.care.keep_testing')]);

    // The crop's own report without evidence is limited too: General rows with the full warning, and the invites.
    $crop = $this->getJson($setup['report_url'])->assertOk()->json('data');
    expect($crop['sections']['fertilizer'])->toMatchArray(['state' => 'no_recommendation', 'general_rows' => []]);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', null]]);
    $crop = $this->getJson($setup['report_url'])->assertOk()->json('data');
    expect($crop['sections']['basis']['basis'])->toBe('limited')
        ->and($crop['sections']['fertilizer']['warning']['text'])->toBe(healthReportLang('soil_report.fertilizer.warning'))
        ->and($crop['sections']['fertilizer']['general_rows'][0])->toMatchArray(['nutrient_code' => 'N', 'recommended_quantity' => '80', 'reason' => 'no_soil_test'])
        ->and(healthReportAction($crop, 'add_soil_test'))->toMatchArray(['available' => true, 'optional' => true])
        ->and(healthReportAction($crop, 'new_assessment')['label'])->toBe(healthReportLang('soil_report.next_actions.do_assessment'))
        ->and($crop['sections']['soil_condition']['answers_empty_state'])->toBe(healthReportLang('soil_report.sections.soil_condition.empty_state.no_assessment'));
    $this->postJson($setup['farm_report_url'])->assertOk()->assertJsonPath('message', __('soil_report.regenerate.live'));
    $this->assertDatabaseCount('farmer_soil_reports', 0);
});

test('another farmer\'s crop or farm and a draft crop are not found', function () {
    $setup = healthReportCrop($this);
    app('auth')->forgetGuards();
    $draft = cropManagerDraft($this, cropManagerContext());
    $this->getJson("/api/account/farm-crops/{$draft['id']}/soil-health-report")->assertNotFound();

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson($setup['report_url'])->assertNotFound();
    $this->postJson($setup['report_url'])->assertNotFound();
    $this->getJson($setup['farm_report_url'])->assertNotFound();
    $this->postJson($setup['farm_report_url'])->assertNotFound();
});

test('a version 2 report asks the farmer to update it for fertilizer guidance and soil test results', function () {
    $setup = healthReportCrop($this);
    healthReportTreatments(healthReportKnowledge());
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $report = FarmerSoilReport::query()->sole();
    $snapshot = [...Arr::except($report->snapshot, ['context', 'lab', 'fertilizer']), 'version' => 2];
    $report->forceFill(['snapshot' => $snapshot, 'content_hash' => app(SoilReportBuilder::class)->canonicalHash($snapshot), 'engine_version' => '2'])->save();

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data');
    $sections = $data['sections'];
    expect($sections['fertilizer'])->toMatchArray(['state' => 'update_needed', 'update_report' => true,
        'empty_state' => healthReportLang('soil_report.fertilizer.update_needed')])
        ->and($sections['soil_condition']['lab_empty_state'])->toBe(healthReportLang('soil_report.sections.soil_condition.empty_state.not_tested'))
        ->and($sections['basis']['basis'])->toBe('assessment_only')
        ->and(healthReportAnswer($data, 'take_care')['lines'][0])->toBe(healthReportLang('soil_report.fertilizer.update_needed'))
        ->and(healthReportAction($data, 'update_report'))->toMatchArray(['available' => true, 'highlight' => true]);

    $this->postJson($setup['report_url'])->assertCreated()->assertJsonPath('data.revision', 2)
        ->assertJsonPath('data.sections.fertilizer.state', 'no_recommendation');
});

test('the summary keeps to three problems and four tasks, and counts the rest', function () {
    $setup = healthReportCrop($this);
    $options = ['soil_compaction', 'surface_white_crust', 'waterlogging', 'soil_erosion'];
    $treatments = [];
    foreach ($options as $index => $slug) {
        $problem = healthReportProblem("Problem $index", "समस्या $index", 'medium');
        healthReportRule($problem, [healthReportOption($slug)], 'reported');
        foreach ([1, 2] as $day) {
            $treatment = healthReportTreatment("Task $index.$day", "काम $index.$day", ['application_timing' => 'before_sowing', 'application_days' => $index * 2 + $day]);
            healthReportLink($problem, $treatment);
            $treatments[] = $treatment->id;
        }
    }
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [6 => $options])));

    $data = $this->getJson($setup['report_url'])->assertOk()->json('data');
    $problems = healthReportAnswer($data, 'problems');
    $tasks = healthReportAnswer($data, 'what_when');
    expect($problems['items'])->toHaveCount(3)
        ->and($problems['more_count'])->toBe(1)
        ->and(array_column($tasks['tasks'], 'treatment_id'))->toBe(array_slice($treatments, 0, 4))
        ->and($tasks['more_count'])->toBe(4);
    expect(substr_count($data['summary']['listen_text']['en'], ': Task '))->toBe(4);
});
