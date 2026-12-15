<?php

use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmerSoilReport;
use App\Models\Fertilizer;
use App\Models\FertilizerRecommendation;
use App\Models\SoilTreatment;
use App\Models\User;
use App\Services\SoilReport\SoilReportBuilder;
use App\Services\SoilTest\SoilTestClassifier;
use Database\Seeders\FertilizerSeeder;
use Database\Seeders\SoilTreatmentSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/../SoilHealthReportFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    Storage::fake('public');
    useSoilStandards(['nitrogen' => soilStandard()]);
});

/** @return array<string, mixed> */
function healthReport(TestCase $test, array $setup): array
{
    return $test->getJson($setup['report_url'])->assertOk()->json('data');
}

/** The three counts as the listen text says them, in English. */
function healthReportSpokenCounts(array $report): string
{
    return implode('. ', array_slice(explode('. ', $report['listen_text']['en']), 1, 3));
}

test('a crop with an assessment only shows its stored report: problems with nested treatments, General fertilizer advice and alerts', function () {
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
        'newer_evidence_available' => false, 'newer_evidence_notice' => null, 'area_scope' => 'crop_area', 'snapshot_version' => 4, 'engine_version' => '4',
        'basis_line' => healthReportLang('soil_report.basis_line.assessment'), 'counts' => ['problems' => 2, 'treatments' => 2, 'fertilizers' => 1],
        'actions' => ['soil_test' => 'add', 'assessment' => 'new', 'update' => 'update']]);
    expect($data['assessed_at_label']['en'])->toBe('24 Nov 2026')
        ->and($data['context'])->toMatchArray(['crop' => ['id' => $setup['crop']->id, 'name' => $data['context']['crop']['name']],
            'crop_area_label' => ['en' => '1 Hectare', 'hi' => '1 हेक्टेयर']])
        ->and($data['soil'])->toMatchArray(['lab' => [], 'tip' => healthReportLang('soil_report.soil.tip'), 'old_test_note' => null])
        ->and(healthReportKeys($data))->not->toContain('locked', 'information_only', 'advisory', 'details_unavailable', 'sections', 'summary', 'plan');

    // Problems by priority, red for high; Waterlogging has no treatment, Compaction nests its own.
    expect(array_column(array_column($data['problems'], 'name'), 'en'))->toBe(['Waterlogging', 'Soil Compaction'])
        ->and(array_column($data['problems'], 'colour'))->toBe(['red', 'amber'])
        ->and(array_column($data['problems'], 'message'))->toBe([null, null])
        ->and($data['problems'][0])->toMatchArray(['treatments' => [], 'no_treatment_text' => healthReportLang('soil_report.no_treatments')])
        ->and($data['problems'][1]['treatments'])->toBe([['treatment_id' => $treatments['gypsum']->id, 'reference' => false],
            ['treatment_id' => $treatments['ploughing']->id, 'reference' => false]]);
    expect($data['treatments'][$treatments['gypsum']->id])->toMatchArray(['alert' => 'needs_soil_test', 'alert_text' => healthReportLang('soil_report.alerts.needs_soil_test')])
        ->and($data['treatments'][$treatments['ploughing']->id])->toMatchArray(['alert' => 'needs_expert', 'alert_text' => healthReportLang('soil_report.alerts.needs_expert')]);

    // Without a soil test every nutrient uses its General row; never the low row.
    $fertilizer = $data['fertilizer'];
    expect($fertilizer)->toMatchArray(['available' => true, 'reason' => null, 'basis_note' => healthReportLang('soil_report.fertilizer.basis_notes.general'),
        'crop_products' => [], 'timing' => [], 'timing_note' => healthReportLang('soil_report.fertilizer.timing.requires_confirmation'),
        'expert_alert' => ['title' => healthReportLang('soil_report.fertilizer.expert_alert.title'), 'text' => healthReportLang('soil_report.fertilizer.expert_alert.text')]]);
    expect(Arr::map($fertilizer['nutrients'], fn (array $row): array => Arr::only($row, ['nutrient', 'basis', 'level', 'light', 'crop_total', 'not_needed'])))->toBe([
        ['nutrient' => 'N', 'basis' => 'general', 'level' => null, 'light' => null, 'crop_total' => '80', 'not_needed' => false],
        ['nutrient' => 'P2O5', 'basis' => 'general', 'level' => null, 'light' => null, 'crop_total' => '40', 'not_needed' => false],
    ]);
    expect($fertilizer['nutrients'][0]['crop_total_label']['en'])->toBe('80 kg for your 1 Hectare')
        ->and($fertilizer['nutrients'][0]['basis_label'])->toBe(healthReportLang('soil_report.fertilizer.general_advice'))
        ->and(healthReportNutrientReason($data, 'N')['reason'])->toBe('no_soil_test')
        // Compost is shown, urea is not: only the seed-contact line.
        ->and($fertilizer['precautions'])->toBe([healthReportLang('soil_report.fertilizer.precautions.seed_contact')]);
    // Compost comes with the gypsum check, with its alert.
    expect($fertilizer['treatment_products'])->toHaveCount(1)
        ->and($fertilizer['treatment_products'][0])->toMatchArray(['treatment_id' => $treatments['gypsum']->id, 'alert' => 'needs_soil_test', 'choice' => 'any_one'])
        ->and(array_column($fertilizer['treatment_products'][0]['items'], 'fertilizer_id'))->toBe([$treatments['compost']->id]);

    expect($data['next_steps'])->toBe([
        ['treatment_id' => $treatments['gypsum']->id, 'timing_label' => ['en' => 'Now', 'hi' => 'अभी'], 'name' => ['en' => 'Gypsum check', 'hi' => 'जिप्सम जांच'], 'ask_expert' => true],
        ['treatment_id' => $treatments['ploughing']->id, 'timing_label' => ['en' => '5 days before sowing', 'hi' => 'बुवाई से 5 दिन पहले'],
            'name' => ['en' => 'Deep ploughing', 'hi' => 'गहरी जुताई'], 'ask_expert' => true],
    ]);
    expect($data['listen_text']['en'])->toBe('Made from your soil assessment. 2 problems found: Waterlogging, Soil Compaction. 2 treatments. 1 fertilizer. '
        .__('soil_report.fertilizer.expert_alert.text'))
        ->and($data['listen_text']['hi'])->toStartWith('आपके मिट्टी आकलन से बनी। 2 समस्याएँ मिलीं: जलभराव, मिट्टी का संघनन। 2 उपचार। 1 खाद।');
    $this->assertDatabaseCount('farmer_soil_reports', 1);
});

test('a crop with only a soil test gets a report built on read that is never stored', function () {
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $treatments = healthReportTreatments($problems);
    $recommendation = healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', null], ['N', 'medium', '80', null], ['P2O5', 'general', '40', null]]);
    healthReportSoilTest($this, $setup, '8');

    $data = null;
    expect(healthReportWrites(function () use ($setup, &$data): void {
        $data = healthReport($this, $setup);
    }))->toBe(0);

    expect($data)->toMatchArray(['id' => null, 'assessment_id' => null, 'revision' => null, 'version_label' => 'live', 'basis' => 'soil_test',
        'can_regenerate' => false, 'newer_evidence_available' => false, 'assessed_at' => null, 'assessed_at_label' => null,
        'counts' => ['problems' => 1, 'treatments' => 1, 'fertilizers' => 1],
        'actions' => ['soil_test' => 'view', 'assessment' => 'do', 'update' => 'refresh']]);
    expect($data['basis_line']['en'])->toBe(__('soil_report.basis_line.soil_test').' · test: 20 Nov 2026')
        ->and($data['basis_line']['hi'])->toStartWith(__('soil_report.basis_line.soil_test', [], 'hi').' · ');
    expect(healthReportTile($data, 'nitrogen'))->toBe(['parameter_code' => 'nitrogen', 'label' => healthReportLang('soil_test.parameters.nitrogen.label'),
        'value_label' => ['en' => '8 kg/ha', 'hi' => '8 '.__('soil_test.units.kg_ha', [], 'hi')], 'state' => 'classified', 'light' => 'red',
        'level' => healthReportLang('soil_report.lab_statuses.low'), 'reason' => null])
        ->and($data['soil'])->toMatchArray(['answers' => [], 'tip' => null]);

    expect($data['problems'])->toHaveCount(1)
        ->and($data['problems'][0])->toMatchArray(['soil_problem_id' => $problems['deficiency']->id, 'evidence' => 'lab_supported', 'colour' => 'red',
            'evidence_label' => healthReportLang('soil_report.evidence.lab_supported'), 'message' => null])
        ->and($data['problems'][0]['why'][0]['source'])->toBe('lab')
        ->and($data['problems'][0]['why'][0]['label']['en'])->toBe(__('soil_report.why_lab', ['parameter' => __('soil_test.parameters.nitrogen.label'),
            'level' => __('soil_report.lab_statuses.low')]))
        ->and($data['problems'][0]['treatments'])->toBe([['treatment_id' => $treatments['top_up']->id, 'reference' => false]])
        ->and($data['treatments'][$treatments['top_up']->id]['alert'])->toBeNull();

    // Nitrogen uses the row of its own tested level; phosphorus has only a General row and the note says so.
    $fertilizer = $data['fertilizer'];
    expect($data['technical']['recommendation']['id'])->toBe($recommendation->id)
        ->and(healthReportNutrientReason($data, 'N'))->toMatchArray(['basis' => 'soil_test', 'soil_status' => 'low', 'standard_code' => 'nitrogen', 'recommended_quantity' => '100', 'reason' => null])
        ->and(healthReportNutrient($data, 'N'))->toMatchArray(['basis' => 'soil_test', 'light' => 'red', 'level' => healthReportLang('soil_report.lab_statuses.low'),
            'crop_total' => '100'])
        ->and(healthReportNutrient($data, 'N')['basis_label']['en'])->toBe(__('soil_report.fertilizer.your_soil', ['level' => __('soil_report.lab_statuses.low')]))
        ->and(healthReportNutrient($data, 'P2O5'))->toMatchArray(['basis' => 'general', 'crop_total' => '40'])
        ->and($fertilizer['basis_note']['en'])->toBe(__('soil_report.fertilizer.basis_notes.mixed', ['nutrients' => __('fertilizers.nutrient_codes.P2O5')]))
        ->and($fertilizer['treatment_products'][0])->toMatchArray(['treatment_id' => $treatments['top_up']->id, 'alert' => null]);
    // The report keeps the exact definition it compared with, so its meaning survives a later change of the standard.
    expect($data['technical']['standards'])->toBe([['code' => 'nitrogen', 'source' => null, 'source_reference' => null,
        'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'fixture_method',
        'classification_ranges' => SoilTestClassifier::definition('nitrogen')['classification_ranges'], 'fingerprint' => null, 'retired' => false]]);

    // "Refresh" has nothing to store: the report is built on read, and the message says so.
    expect(healthReportWrites(fn () => $this->postJson($setup['report_url'])->assertOk()
        ->assertJsonPath('message', __('soil_report.regenerate.live'))->assertJsonPath('data.version_label', 'live')))->toBe(0);
    $this->assertDatabaseCount('farmer_soil_reports', 0);
});

test('an assessment and a soil test make one combined report: unique counts agree in the report, the listen text and both timeline actions', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'potassium' => soilStandard(['reporting_basis' => 'available_k',
        'compatible_nutrient_codes' => ['K2O'], 'labels' => ['en' => 'Fixture potassium standard']])]);
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    // Potassium is not tested, so this rule stays unknown and does not move Soil Compaction.
    healthReportRule($problems['compaction'], ['potassium=high'], 'lab_supported');
    $treatments = healthReportTreatments($problems);
    // The top-up helps compaction too: a full card under the deficiency, a reference under compaction, counted once.
    healthReportLink($problems['compaction'], $treatments['top_up'], 'supportive');
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', null]]);
    $urea = healthReportProduct('Urea', 'यूरिया', ['N' => 46]);
    // Urea is both a crop product and a top-up product: one fertilizer. Compost comes with two treatments: one fertilizer.
    $treatments['top_up']->fertilizers()->attach($urea->id);
    healthReportSoilTest($this, $setup, '8');
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    $data = healthReport($this, $setup);
    expect($data)->toMatchArray(['version_label' => 'saved', 'basis' => 'combined', 'newer_evidence_available' => false,
        'counts' => ['problems' => 3, 'treatments' => 3, 'fertilizers' => 2]]);
    expect(FarmerSoilReport::query()->sole()->only(['basis', 'farm_crop_cycle_id', 'engine_version']))
        ->toBe(['basis' => 'combined', 'farm_crop_cycle_id' => $setup['cycle_id'], 'engine_version' => '4']);
    expect(array_column($data['problems'], 'soil_problem_id'))->toBe([$problems['deficiency']->id, $problems['waterlogging']->id, $problems['compaction']->id])
        ->and(array_column($data['problems'], 'evidence'))->toBe(['lab_supported', 'reported', 'reported'])
        // The physical problems stay; the test can neither confirm nor rule them out.
        ->and(array_column($data['problems'], 'message'))->toBe([null,
            healthReportLang('soil_report.problems.lab_notes.inconclusive'), healthReportLang('soil_report.problems.lab_notes.inconclusive')])
        ->and($data['problems'][2]['treatments'])->toBe([['treatment_id' => $treatments['gypsum']->id, 'reference' => false],
            ['treatment_id' => $treatments['ploughing']->id, 'reference' => false], ['treatment_id' => $treatments['top_up']->id, 'reference' => true]])
        ->and($data['not_confirmed'])->toBe([]);
    expect(array_map(fn (array $tile): array => Arr::only($tile, ['parameter_code', 'state', 'light']), $data['soil']['lab']))
        ->toBe([['parameter_code' => 'nitrogen', 'state' => 'classified', 'light' => 'red'], ['parameter_code' => 'potassium', 'state' => 'not_tested', 'light' => 'grey']]);

    // Each treatment once, in field order: now, then 5 days before sowing, then 2 days before sowing.
    expect(array_column($data['next_steps'], 'treatment_id'))->toBe([$treatments['gypsum']->id, $treatments['ploughing']->id, $treatments['top_up']->id]);
    expect(array_column($data['fertilizer']['crop_products'], 'nutrient'))->toBe(['N'])
        ->and(array_column($data['fertilizer']['crop_products'][0]['items'], 'fertilizer_id'))->toBe([$urea->id])
        // In the order the treatments are first shown: the top-up under the deficiency, then the gypsum check.
        ->and(array_column($data['fertilizer']['treatment_products'], 'treatment_id'))->toBe([$treatments['top_up']->id, $treatments['gypsum']->id]);
    expect(healthReportSpokenCounts($data))->toBe('3 problems found: Nitrogen deficiency, Waterlogging, Soil Compaction. 3 treatments. 2 fertilizers');

    // The timeline shows the same summary on both soil actions.
    $summaries = healthReportTimelineSummaries($this, $setup);
    expect(array_keys($summaries))->toBe(['soil_assessment', 'soil_test'])
        ->and($summaries['soil_assessment'])->toBe($summaries['soil_test'])
        ->and($summaries['soil_assessment'])->toMatchArray(['status' => 'ready', 'basis' => 'combined', 'counts' => $data['counts'],
            'basis_line' => $data['basis_line'], 'report_id' => $data['id'], 'version_label' => 'saved'])
        ->and(array_column($summaries['soil_assessment']['top_problems'], 'soil_problem_id'))->toBe(array_column($data['problems'], 'soil_problem_id'));
    // The dialog and the history row carry the same summary shape and counts.
    $history = $this->getJson("{$setup['url']}/history")->assertOk()->json('data.0.report');
    expect(array_keys($history))->toBe(array_keys($summaries['soil_test']))
        ->and($history['counts'])->toBe($data['counts'])
        ->and($this->getJson($setup['url'])->assertOk()->json('data.latest_report.counts'))->toBe($data['counts']);
});

test('the timeline summary is there for soil-test-only and evidence-free crops, and costs the same queries for one or three soil activities', function () {
    $setup = healthReportCrop($this);
    healthReportKnowledge();

    $none = healthReportTimelineSummaries($this, $setup);
    expect($none['soil_assessment'])->toBe($none['soil_test'])
        ->and($none['soil_test'])->toMatchArray(['status' => 'none', 'basis' => 'none', 'counts' => ['problems' => 0, 'treatments' => 0, 'fertilizers' => 0],
            'top_problems' => [], 'version_label' => 'live', 'report_id' => null, 'can_create' => false,
            'basis_line' => healthReportLang('soil_report.basis_line.none')]);

    healthReportSoilTest($this, $setup, '8');
    $lab = healthReportTimelineSummaries($this, $setup);
    expect($lab['soil_test'])->toMatchArray(['status' => 'ready', 'basis' => 'soil_test', 'counts' => ['problems' => 1, 'treatments' => 0, 'fertilizers' => 0],
        'version_label' => 'live'])
        ->and($lab['soil_assessment'])->toBe($lab['soil_test'])
        ->and($lab['soil_test']['counts'])->toBe(healthReport($this, $setup)['counts']);

    $count = function () use ($setup): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/account/farm-crops/{$setup['cycle_id']}/timeline")->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $one = $count();
    foreach ([['soil_assessment'], ['soil_test']] as $actions) {
        $template = CropActivityTemplate::factory()->for($setup['crop'], 'crop')->withTitles('More soil work', 'मिट्टी का और काम')
            ->create(['category_id' => $setup['template']->category_id, 'is_active' => true, 'schedule_type' => 'after_sowing',
                'start_offset_days' => 30, 'end_offset_days' => 35, 'smart_actions' => $actions]);
        FarmCropActivity::query()->create(['farm_crop_cycle_id' => $setup['cycle_id'], 'crop_activity_template_id' => $template->id,
            'planned_start_date' => '2026-12-01', 'planned_end_date' => '2026-12-06', 'start_date' => '2026-12-01', 'end_date' => '2026-12-06']);
    }
    expect($count())->toBe($one);
});

test('newer evidence is flagged, and Update report adds a version and keeps the old one', function () {
    $setup = healthReportCrop($this);
    healthReportTreatments(healthReportKnowledge());
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $first = FarmerSoilReport::query()->sole();
    $test = healthReportSoilTest($this, $setup, '8');

    $data = healthReport($this, $setup);
    expect($data)->toMatchArray(['id' => $first->id, 'basis' => 'assessment', 'newer_evidence_available' => true,
        'newer_evidence_notice' => healthReportLang('soil_report.newer_evidence')])
        ->and(healthReportTimelineSummaries($this, $setup)['soil_test']['newer_evidence_available'])->toBeTrue();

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

    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'nitrogen'))->toMatchArray(['state' => 'pending', 'light' => 'grey',
        'level' => healthReportLang('soil_report.soil.ask_expert'), 'reason' => healthReportLang('soil_report.soil_condition.states.pending')])
        ->and($data['basis'])->toBe('none')
        ->and($data['soil']['tip'])->toBe(healthReportLang('soil_report.soil.tip'))
        ->and(healthReportNutrientReason($data, 'N'))->toMatchArray(['basis' => 'general', 'reason' => 'pending']);

    // Saving the value again confirms it. A typed nitrogen value has no reporting basis, so it is not compared.
    $this->patchJson("{$setup['test_url']}/reports/{$test['id']}/results", ['expected_updated_at' => $test['updated_at'],
        'results' => ['nitrogen' => ['reported_value' => '8', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method']]])->assertOk();
    expect(DB::table('soil_test_results')->value('confirmed_at'))->not->toBeNull();
    expect(healthReportTile(healthReport($this, $setup), 'nitrogen'))->toMatchArray(['state' => 'unclassified',
        'reason' => ['en' => 'Could not compare: '.__('soil_report.soil_condition.reasons.basis_unknown'),
            'hi' => __('soil_report.soil_condition.could_not_compare', ['reason' => __('soil_report.soil_condition.reasons.basis_unknown', [], 'hi')], 'hi')]]);
});

test('fertilizer guidance uses the one most specific recommendation, and says why when two fit equally or none does', function () {
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    $variety = healthReportRecommendation($setup, [['N', 'general', '90', null]], $setup['variety']->id);

    $data = healthReport($this, $setup);
    expect($data['fertilizer'])->toMatchArray(['available' => true, 'reason' => null])
        ->and($data['technical']['recommendation']['id'])->toBe($variety->id)
        ->and(healthReportNutrient($data, 'N')['crop_total'])->toBe('90');

    $other = healthReportRecommendation($setup, [['N', 'general', '70', null]], $setup['variety']->id);
    $data = healthReport($this, $setup);
    // The expert alert and the precautions stay; no nutrient is shown.
    expect($data['fertilizer'])->toMatchArray(['available' => false, 'nutrients' => [], 'crop_products' => [], 'basis_note' => null, 'timing_note' => null,
        'reason' => healthReportLang('soil_report.fertilizer.unavailable.conflicting')])
        // No product is shown, so there is no precaution.
        ->and($data['fertilizer']['precautions'])->toBe([])
        ->and($data['fertilizer']['expert_alert']['title'])->toBe(healthReportLang('soil_report.fertilizer.expert_alert.title'))
        ->and($data['technical']['recommendation'])->toBeNull();

    $variety->delete();
    $other->delete();
    FertilizerRecommendation::query()->delete();
    expect(healthReport($this, $setup)['fertilizer']['reason'])->toBe(healthReportLang('soil_report.fertilizer.unavailable.no_recommendation'));
});

test('each nutrient shows one row: an explicit zero is not needed, a missing row is never zero, amounts are never added', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'potassium' => soilStandard(['reporting_basis' => 'available_k',
        'compatible_nutrient_codes' => ['K2O'], 'labels' => ['en' => 'Fixture potassium standard']])]);
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '0', null], ['N', 'medium', '60', null]]);
    healthReportProduct('Urea', 'यूरिया', ['N' => 46]);
    $test = soilTestCreate($this, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        'nitrogen' => ['reported_value' => '8', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method'],
        'potassium' => ['reported_value' => '30', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'nitrogen')->update(['reporting_basis' => 'available_n']);
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'potassium')->update(['reporting_basis' => 'available_k']);

    $data = healthReport($this, $setup);
    // The General nitrogen row is not shown next to the soil-test row, and nothing is added up.
    expect(array_column($data['fertilizer']['nutrients'], 'nutrient'))->toBe(['N', 'K2O'])
        ->and(healthReportNutrient($data, 'N'))->toMatchArray(['basis' => 'soil_test', 'crop_total' => '0', 'not_needed' => true,
            'crop_total_label' => healthReportLang('soil_report.fertilizer.not_needed'), 'unavailable_label' => null])
        ->and(healthReportNutrientReason($data, 'N'))->toMatchArray(['soil_status' => 'low', 'recommended_quantity' => '0'])
        // Nothing is needed, so no product is suggested for it.
        ->and($data['fertilizer']['crop_products'])->toBe([])
        ->and($data['counts']['fertilizers'])->toBe(0)
        ->and($data['fertilizer']['basis_note'])->toBe(healthReportLang('soil_report.fertilizer.basis_notes.soil_test'));
    // Potassium was tested, but the recommendation has no row for K2O: unavailable, ask an expert, not zero.
    expect(healthReportNutrient($data, 'K2O'))->toMatchArray(['basis' => 'unavailable', 'basis_label' => null, 'crop_total' => null, 'crop_total_label' => null,
        'not_needed' => false, 'unavailable_label' => healthReportLang('soil_report.fertilizer.ask_expert')])
        ->and(healthReportNutrientReason($data, 'K2O'))->toMatchArray(['reason' => 'no_rows', 'reason_label' => healthReportLang('soil_report.fertilizer.reasons.no_rows')]);

    // No row for the tested level: the General row, with the reason, and its products come back.
    DB::table('fertilizer_recommendation_nutrients')->where('soil_status', 'low')->delete();
    $data = healthReport($this, $setup);
    expect(healthReportNutrient($data, 'N'))->toMatchArray(['basis' => 'general', 'crop_total' => '80', 'not_needed' => false])
        ->and(healthReportNutrientReason($data, 'N'))->toMatchArray(['reason' => 'no_status_row'])
        ->and(healthReportNutrientReason($data, 'N')['reason_label']['en'])->toBe('Status-specific recommendation unavailable for “Low”')
        ->and($data['counts']['fertilizers'])->toBe(1);
});

test('a row saved under a retired standard is never matched to a current status: the General row is used until it is reviewed', function () {
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', 'n_v1']]);
    healthReportSoilTest($this, $setup, '8');

    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'nitrogen'))->toMatchArray(['state' => 'classified', 'light' => 'red'])
        ->and(healthReportNutrient($data, 'N'))->toMatchArray(['basis' => 'general', 'crop_total' => '80'])
        ->and(healthReportNutrientReason($data, 'N'))->toMatchArray(['recommended_quantity' => '80', 'reason' => 'retired_standard',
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

    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'nitrogen'))->toMatchArray(['state' => 'classified', 'light' => 'red'])
        ->and(healthReportTile($data, 'potassium'))->toMatchArray(['state' => 'unclassified', 'light' => 'grey', 'level' => healthReportLang('soil_report.soil.ask_expert')])
        ->and(healthReportMeasurement($data, 'potassium'))->toMatchArray(['reason' => 'not_verified', 'standard_code' => null])
        ->and(healthReportTile($data, 'zinc'))->toMatchArray(['state' => 'unclassified', 'light' => 'grey'])
        ->and(healthReportMeasurement($data, 'zinc')['reason'])->toBe('no_standard')
        ->and($data['basis'])->toBe('soil_test');
});

test('a tile shows its status light or the range override, and an ICAR high is never shown as excess', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'zinc' => soilStandard(['unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_zn',
        'compatible_nutrient_codes' => [], 'classification_ranges' => [
            ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.6, 'max_operator' => '<='],
            ['status' => 'adequate', 'min_value' => 0.6, 'min_operator' => '>', 'max_value' => 1.8, 'max_operator' => '<='],
            ['status' => 'high', 'min_value' => 1.8, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null, 'light_override' => 'grey'],
        ]])]);
    $setup = healthReportCrop($this);
    $test = soilTestCreate($this, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        'nitrogen' => ['reported_value' => '25', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method'],
        'zinc' => ['reported_value' => '2.5', 'unit_code' => 'mg_kg', 'test_method' => 'fixture_method']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'nitrogen')->update(['reporting_basis' => 'available_n']);
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'zinc')->update(['reporting_basis' => 'extractable_zn']);

    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'nitrogen'))->toMatchArray(['state' => 'classified', 'light' => 'green'])
        ->and(healthReportTile($data, 'zinc'))->toMatchArray(['state' => 'classified', 'light' => 'grey', 'level' => healthReportLang('soil_report.lab_statuses.high')])
        ->and(collect($data['technical']['standards'])->firstWhere('code', 'zinc'))->toMatchArray(['retired' => false,
            'classification_ranges' => SoilTestClassifier::definition('zinc')['classification_ranges']]);
});

test('the crop total uses the cultivated crop area only, and falls back to the approved rate for an area unit with no conversion', function () {
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    DB::table('farm_crop_cycles')->where('id', $setup['cycle_id'])->update(['cultivated_area' => '1.36', 'area_unit' => 'acre']);

    $data = healthReport($this, $setup);
    $row = healthReportNutrient($data, 'N');
    expect($row['crop_total'])->toStartWith('44.0297978')
        ->and($row['crop_total_label'])->toBe(['en' => '44.03 kg for your 1.36 Acre', 'hi' => __('soil_report.fertilizer.crop_total',
            ['area' => '1.36 एकड़', 'total' => '44.03', 'unit' => __('soil_report.fertilizer.units.kg', [], 'hi')], 'hi')])
        ->and($data['context']['crop_area_label'])->toBe(['en' => '1.36 Acre', 'hi' => '1.36 एकड़']);

    DB::table('farm_crop_cycles')->where('id', $setup['cycle_id'])->update(['area_unit' => 'bigha']);
    $row = healthReportNutrient(healthReport($this, $setup), 'N');
    expect($row)->toMatchArray(['crop_total' => null])
        ->and($row['crop_total_label']['en'])->toBe('80 kg per hectare');
});

test('a soil test saved on another crop with an unknown area is never used for this crop', function () {
    $setup = healthReportCrop($this);
    $second = soilTestSecondCrop($this, $setup);
    healthReportSoilTest($this, [...$setup, 'test_url' => $second['url']], '8');

    expect(healthReport($this, $setup))->toMatchArray(['basis' => 'none', 'actions' => ['soil_test' => 'add', 'assessment' => 'do', 'update' => 'refresh']]);
    // On its own crop it counts.
    expect($this->getJson("/api/account/farm-crops/{$second['cycle_id']}/soil-health-report")->assertOk()->json('data'))
        ->toMatchArray(['basis' => 'soil_test', 'actions' => ['soil_test' => 'view', 'assessment' => 'do', 'update' => 'refresh']]);
});

test('an old soil test is still used, with a warning line from the configured age', function () {
    $setup = healthReportCrop($this);
    healthReportSoilTest($this, $setup, '8', '2024-10-01');

    $data = healthReport($this, $setup);
    expect($data['soil']['old_test_note']['en'])->toBe('Your soil test of 1 Oct 2024 is 2 years old. A new test gives better advice.')
        ->and(healthReportTile($data, 'nitrogen')['light'])->toBe('red')
        ->and($data['basis'])->toBe('soil_test');

    config()->set('soil_report.old_test_warning_months', 36);
    expect(healthReport($this, $setup)['soil']['old_test_note'])->toBeNull();
});

test('a farm without any evidence gets a limited report that is never stored', function () {
    $setup = healthReportCrop($this);

    $data = null;
    expect(healthReportWrites(function () use ($setup, &$data): void {
        $data = $this->getJson($setup['farm_report_url'])->assertOk()->json('data');
    }))->toBe(0);
    expect($data)->toMatchArray(['id' => null, 'version_label' => 'live', 'basis' => 'none', 'area_scope' => 'farm', 'problems' => [], 'next_steps' => [],
        'counts' => ['problems' => 0, 'treatments' => 0, 'fertilizers' => 0], 'basis_line' => healthReportLang('soil_report.basis_line.none'),
        'actions' => ['soil_test' => 'add', 'assessment' => 'do', 'update' => 'refresh']]);
    // A whole-farm report names the farm's own area.
    expect($data['context'])->toMatchArray(['crop' => null, 'crop_area_label' => ['en' => '5 Hectare', 'hi' => '5 हेक्टेयर']])
        ->and($data['soil'])->toMatchArray(['lab' => [], 'answers' => [], 'tip' => healthReportLang('soil_report.soil.tip')])
        ->and($data['fertilizer'])->toMatchArray(['available' => false, 'reason' => healthReportLang('soil_report.fertilizer.select_crop')])
        ->and($data['listen_text']['en'])->toStartWith(__('soil_report.basis_line.none').'. No problems found. No treatments. No fertilizers.');

    // The crop's own report without evidence: General advice once a recommendation exists, and the invites.
    expect(healthReport($this, $setup)['fertilizer'])->toMatchArray(['available' => false,
        'reason' => healthReportLang('soil_report.fertilizer.unavailable.no_recommendation')]);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', null]]);
    $crop = healthReport($this, $setup);
    expect($crop['basis'])->toBe('none')
        ->and($crop['fertilizer']['basis_note'])->toBe(healthReportLang('soil_report.fertilizer.basis_notes.general'))
        ->and(healthReportNutrient($crop, 'N'))->toMatchArray(['basis' => 'general', 'crop_total' => '80'])
        ->and(healthReportNutrientReason($crop, 'N')['reason'])->toBe('no_soil_test');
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

test('a version 2 report asks the farmer to update it, and the update adds an engine 4 version', function () {
    $setup = healthReportCrop($this);
    healthReportTreatments(healthReportKnowledge());
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $report = FarmerSoilReport::query()->sole();
    $treatments = array_map(fn (array $treatment): array => [...Arr::except($treatment, ['alert']), 'type' => 'physical',
        'advisory' => $treatment['alert'] === 'needs_soil_test' ? 'information_only' : 'recommended'], $report->snapshot['treatments']);
    $snapshot = [...Arr::except($report->snapshot, ['context', 'lab', 'fertilizer']), 'treatments' => $treatments, 'version' => 2];
    $report->forceFill(['snapshot' => $snapshot, 'content_hash' => app(SoilReportBuilder::class)->canonicalHash($snapshot), 'engine_version' => '2'])->save();

    $data = healthReport($this, $setup);
    expect($data)->toMatchArray(['engine_version' => '2', 'snapshot_version' => 2, 'basis' => 'assessment', 'update_notice' => healthReportLang('soil_report.update_notice')])
        ->and($data['fertilizer'])->toMatchArray(['available' => false, 'reason' => healthReportLang('soil_report.fertilizer.update_needed')])
        ->and($data['soil']['lab'])->toBe([])
        ->and($data['counts'])->toBe(['problems' => 2, 'treatments' => 2, 'fertilizers' => 1])
        ->and(healthReportTimelineSummaries($this, $setup)['soil_assessment']['counts'])->toBe($data['counts']);

    $updated = $this->postJson($setup['report_url'])->assertCreated()->assertJsonPath('data.revision', 2)->json('data');
    expect($updated)->toMatchArray(['engine_version' => '4', 'snapshot_version' => 4, 'update_notice' => null])
        ->and($updated['fertilizer']['reason'])->toBe(healthReportLang('soil_report.fertilizer.unavailable.no_recommendation'));
    expect(FarmerSoilReport::query()->orderBy('revision')->pluck('engine_version')->all())->toBe(['2', '4']);
});

test('the summary keeps to three problems, while the report and its counts keep every problem and treatment', function () {
    $setup = healthReportCrop($this);
    $options = ['soil_compaction', 'surface_white_crust', 'waterlogging', 'soil_erosion'];
    foreach ($options as $index => $slug) {
        $problem = healthReportProblem("Problem $index", "समस्या $index", 'medium');
        healthReportRule($problem, [healthReportOption($slug)], 'reported');
        foreach ([1, 2] as $day) {
            $treatment = healthReportTreatment("Task $index.$day", "काम $index.$day", ['application_timing' => 'before_sowing', 'application_days' => $index * 2 + $day]);
            healthReportLink($problem, $treatment);
        }
    }
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [6 => $options])));

    $data = healthReport($this, $setup);
    $summary = healthReportTimelineSummaries($this, $setup)['soil_assessment'];
    expect($summary['top_problems'])->toHaveCount(3)
        ->and($summary['counts'])->toBe(['problems' => 4, 'treatments' => 8, 'fertilizers' => 0])
        ->and($data['problems'])->toHaveCount(4)
        ->and($data['next_steps'])->toHaveCount(8)
        ->and(healthReportSpokenCounts($data))->toStartWith('4 problems found: ');
});

test('a treatment keeps its guidance line breaks in how to', function () {
    $setup = healthReportCrop($this);
    $treatments = healthReportTreatments(healthReportKnowledge());
    $treatments['ploughing']->translations()->where('locale', 'en')->update(['application_guidance' => "Step one.\nStep two.", 'precautions' => "Wear boots.\nGo slow."]);
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    $howTo = healthReport($this, $setup)['treatments'][$treatments['ploughing']->id]['how_to'];
    expect($howTo['guidance']['en'])->toBe("Step one.\nStep two.")
        ->and($howTo['precautions']['en'])->toBe("Wear boots.\nGo slow.");
});

/**
 * Five published products that give N (two with the same content), two that give P₂O₅, and a soil
 * test that finds the nitrogen deficiency, so the top-up treatment is in the report.
 *
 * @return array<string, mixed>
 */
function healthReportManyProducts(TestCase $test, array $setup): array
{
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', null], ['P2O5', 'general', '40', null]]);
    $products = [
        'can' => healthReportProduct('Calcium ammonium nitrate', 'कैन', ['N' => 25]),
        'urea' => healthReportProduct('Urea', 'यूरिया', ['N' => 46], 'urea'),
        'dap' => healthReportProduct('DAP', 'डीएपी', ['N' => 18, 'P2O5' => 46]),
        'neem' => healthReportProduct('Neem coated urea', 'नीम लेपित यूरिया', ['N' => 46], 'neem-coated-urea'),
        'sulphate' => healthReportProduct('Ammonium sulphate', 'अमोनियम सल्फेट', ['N' => 20.6]),
        'ssp' => healthReportProduct('Single super phosphate', 'सिंगल सुपर फॉस्फेट', ['P2O5' => 16]),
    ];
    healthReportSoilTest($test, $setup, '8');

    return $products;
}

test('every product of a nutrient is returned, highest content first, with three shown first and a more-options label', function () {
    $setup = healthReportCrop($this);
    healthReportKnowledge();
    $products = healthReportManyProducts($this, $setup);

    $groups = collect(healthReport($this, $setup)['fertilizer']['crop_products'])->keyBy('nutrient');
    // Urea and neem coated urea have the same content: the lower id first.
    expect(array_column($groups['N']['items'], 'fertilizer_id'))->toBe([$products['urea']->id, $products['neem']->id, $products['can']->id,
        $products['sulphate']->id, $products['dap']->id])
        ->and($groups['N'])->toMatchArray(['visible_count' => 3, 'more_label' => ['en' => 'See 2 more options', 'hi' => 'और 2 विकल्प देखें']])
        ->and(array_column($groups['P2O5']['items'], 'fertilizer_id'))->toBe([$products['dap']->id, $products['ssp']->id])
        ->and($groups['P2O5'])->toMatchArray(['visible_count' => 2, 'more_label' => null]);
});

test('the fertilizer count is every unique product shown, the same in the report, the summary and the listen text, which reads only the first three', function () {
    $setup = healthReportCrop($this);
    $treatments = healthReportTreatments(healthReportKnowledge());
    $products = healthReportManyProducts($this, $setup);
    // Urea is also a top-up product: counted once. Compost comes only with treatments.
    $treatments['top_up']->fertilizers()->attach([$products['urea']->id, $products['sulphate']->id]);

    $data = healthReport($this, $setup);
    $ids = [...array_column(array_merge([], ...array_column($data['fertilizer']['crop_products'], 'items')), 'fertilizer_id'),
        ...array_column(array_merge([], ...array_column($data['fertilizer']['treatment_products'], 'items')), 'fertilizer_id')];
    expect($data['counts']['fertilizers'])->toBe(count(array_unique($ids)))
        ->and($data['counts']['fertilizers'])->toBe(7)
        ->and(healthReportTimelineSummaries($this, $setup)['soil_test']['counts'])->toBe($data['counts'])
        ->and($data['listen_text']['en'])->toContain('7 fertilizers.')
        ->and($data['listen_text']['en'])->toContain('For Nitrogen (N): Urea, Neem coated urea, Calcium ammonium nitrate. See 2 more options.')
        ->and($data['listen_text']['en'])->toContain('For Phosphate (P2O5): DAP, Single super phosphate. '.__('soil_report.fertilizer.expert_alert.text'))
        ->and($data['listen_text']['en'])->not->toContain('Ammonium sulphate, DAP')
        ->and($data['listen_text']['hi'])->toContain('नाइट्रोजन (N) के लिए: यूरिया, नीम लेपित यूरिया, कैन। और 2 विकल्प देखें।');

    // Treatment products keep the treatment's own order and all its products, with no display limit.
    $topUp = collect($data['fertilizer']['treatment_products'])->firstWhere('treatment_id', $treatments['top_up']->id);
    expect(array_column($topUp['items'], 'fertilizer_id'))->toBe(array_column($data['treatments'][$treatments['top_up']->id]['fertilizers']['items'], 'fertilizer_id'))
        ->and($topUp['items'])->toHaveCount(3)
        ->and($topUp)->not->toHaveKey('visible_count')->not->toHaveKey('more_label');
});

test('the urea precautions show only with a urea product, the lime line only with a lime treatment too, and none without any product', function () {
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $treatments = healthReportTreatments($problems);
    $line = fn (string $key): array => healthReportLang("soil_report.fertilizer.precautions.$key");
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $precautions = fn (): array => healthReport($this, $setup)['fertilizer']['precautions'];

    // Only compost (through the gypsum check): no urea line.
    expect($this->postJson($setup['report_url'])->assertSuccessful()->json('data.fertilizer.precautions'))->toBe([$line('seed_contact')]);

    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    healthReportProduct('Urea', 'यूरिया', ['N' => 46], 'urea');
    $this->postJson($setup['report_url'])->assertCreated();
    expect($precautions())->toBe([$line('seed_contact'), $line('urea_moisture')]);

    $liming = healthReportTreatment('Agricultural liming', 'कृषि चूना', ['application_timing' => 'before_sowing', 'application_days' => 20, 'slug' => 'agricultural-liming']);
    healthReportLink($problems['compaction'], $liming);
    $this->postJson($setup['report_url'])->assertCreated();
    expect($precautions())->toBe([$line('urea_lime'), $line('seed_contact'), $line('urea_moisture')]);

    // A whole-farm report without treatments shows no product, so no precaution.
    expect($this->getJson($setup['farm_report_url'])->assertOk()->json('data.fertilizer.precautions'))->toBe([]);
});

test('next steps follow the field: most days before sowing first, at sowing, fewest days after sowing first, no timing last, ties in problem order', function () {
    $setup = healthReportCrop($this);
    $problems = healthReportKnowledge();
    $make = fn (string $name, string $timing, ?int $days): SoilTreatment => healthReportTreatment($name, $name, ['application_timing' => $timing, 'application_days' => $days]);
    // Created out of order; all but the last are for Soil Compaction (the second problem).
    $steps = [
        'no_timing' => $make('When needed', 'condition_based', null),
        'after_30' => $make('30 days after', 'after_sowing', 30),
        'tie_compaction' => $make('2 days before (compaction)', 'before_sowing', 2),
        'at_sowing' => $make('At sowing', 'at_sowing', null),
        'after_10' => $make('10 days after', 'after_sowing', 10),
        'before_5' => $make('5 days before', 'before_sowing', 5),
    ];
    foreach ($steps as $treatment) {
        healthReportLink($problems['compaction'], $treatment);
    }
    // Same timing for Waterlogging, the first problem: it comes before the compaction one.
    $steps['tie_waterlogging'] = $make('2 days before (waterlogging)', 'before_sowing', 2);
    healthReportLink($problems['waterlogging'], $steps['tie_waterlogging']);
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    $next = healthReport($this, $setup)['next_steps'];
    expect(array_column($next, 'treatment_id'))->toBe([$steps['before_5']->id, $steps['tie_waterlogging']->id, $steps['tie_compaction']->id,
        $steps['at_sowing']->id, $steps['after_10']->id, $steps['after_30']->id, $steps['no_timing']->id])
        ->and(array_column(array_column($next, 'timing_label'), 'en'))->toBe(['5 days before sowing', '2 days before sowing', '2 days before sowing',
            'At sowing', '10 days after sowing', '30 days after sowing', __('soil_report.plan.when_needed')]);
});

test('a saved report without product slugs keeps all three precautions until it is updated, then follows the products shown', function () {
    $setup = healthReportCrop($this);
    healthReportTreatments(healthReportKnowledge());
    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    healthReportProduct('Urea', 'यूरिया', ['N' => 46], 'urea');
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    // As a version 4 report saved before product slugs were kept.
    $first = FarmerSoilReport::query()->sole();
    $snapshot = $first->snapshot;
    $snapshot['fertilizer']['products'] = array_map(fn (array $product): array => Arr::except($product, ['slug']), $snapshot['fertilizer']['products']);
    $snapshot['treatments'] = array_map(fn (array $treatment): array => [...$treatment,
        'fertilizer_options' => array_map(fn (array $option): array => Arr::except($option, ['slug']), $treatment['fertilizer_options'])], $snapshot['treatments']);
    $first->forceFill(['snapshot' => $snapshot, 'content_hash' => app(SoilReportBuilder::class)->canonicalHash($snapshot)])->save();
    $line = fn (string $key): array => healthReportLang("soil_report.fertilizer.precautions.$key");

    // Urea cannot be told apart without slugs: the old three lines stay.
    expect(healthReportWrites(fn () => expect(healthReport($this, $setup)['fertilizer']['precautions'])
        ->toBe([$line('urea_lime'), $line('seed_contact'), $line('urea_moisture')])))->toBe(0);

    $updated = $this->postJson($setup['report_url'])->assertCreated()->json('data');
    expect($updated)->toMatchArray(['revision' => 2, 'engine_version' => '4', 'snapshot_version' => 4])
        ->and($updated['fertilizer']['precautions'])->toBe([$line('seed_contact'), $line('urea_moisture')])
        ->and($first->fresh()->snapshot)->toBe($snapshot);
});

test('every configured urea and lime slug is in the seeded master data', function () {
    $this->seed([FertilizerSeeder::class, SoilTreatmentSeeder::class]);

    expect(Fertilizer::query()->whereIn('slug', config('soil_report.urea_fertilizer_slugs'))->pluck('slug')->sort()->values()->all())
        ->toBe(collect(config('soil_report.urea_fertilizer_slugs'))->sort()->values()->all())
        ->and(SoilTreatment::query()->whereIn('slug', config('soil_report.lime_treatment_slugs'))->pluck('slug')->all())
        ->toBe(config('soil_report.lime_treatment_slugs'));
});

test('building a report writes one warning when a configured precaution slug is missing, and the report is unchanged', function () {
    $setup = healthReportCrop($this);
    healthReportTreatments(healthReportKnowledge());
    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    healthReportProduct('Urea', 'यूरिया', ['N' => 46], 'urea');
    $line = fn (string $key): array => healthReportLang("soil_report.fertilizer.precautions.$key");
    // Setting up the crop already built a report; start with no cached check.
    Cache::forget(SoilReportBuilder::PRECAUTION_SLUGS_CACHE_KEY);
    Log::spy();

    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    // Neem coated urea and the liming treatment are not in this database.
    Log::shouldHaveReceived('warning')->once()->with('Soil report precaution slugs are missing from the database.',
        ['urea_fertilizer_slugs' => ['neem-coated-urea'], 'lime_treatment_slugs' => ['agricultural-liming']]);
    expect(healthReport($this, $setup)['fertilizer']['precautions'])->toBe([$line('seed_contact'), $line('urea_moisture')]);
});

test('no warning is written when every configured precaution slug exists', function () {
    $setup = healthReportCrop($this);
    healthReportKnowledge();
    healthReportProduct('Urea', 'यूरिया', ['N' => 46], 'urea');
    healthReportProduct('Neem coated urea', 'नीम लेपित यूरिया', ['N' => 46], 'neem-coated-urea');
    healthReportTreatment('Agricultural liming', 'कृषि चूना', ['application_timing' => 'before_sowing', 'application_days' => 20, 'slug' => 'agricultural-liming']);
    // Setting up the crop already built a report; start with no cached check.
    Cache::forget(SoilReportBuilder::PRECAUTION_SLUGS_CACHE_KEY);
    Log::spy();

    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    Log::shouldNotHaveReceived('warning');
    expect(FarmerSoilReport::query()->count())->toBe(1);
});

test('the precaution slug check runs once for two report builds in a row and writes at most one warning', function () {
    $setup = healthReportCrop($this);
    healthReportKnowledge();
    // Setting up the crop already built a report; start with no cached check.
    Cache::forget(SoilReportBuilder::PRECAUTION_SLUGS_CACHE_KEY);
    Log::spy();
    $lookups = 0;
    DB::listen(function ($query) use (&$lookups): void {
        if (preg_match('/from\W+(fertilizers|soil_treatments)\W+where\W+(?:\w+\W+\.\W*)?slug\W+in/i', $query->sql) === 1) {
            $lookups++;
        }
    });

    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->getJson($setup['farm_report_url'])->assertOk();

    expect($lookups)->toBe(2)
        ->and(Cache::get(SoilReportBuilder::PRECAUTION_SLUGS_CACHE_KEY))->toBe([
            'urea_fertilizer_slugs' => config('soil_report.urea_fertilizer_slugs'), 'lime_treatment_slugs' => config('soil_report.lime_treatment_slugs')]);
    Log::shouldHaveReceived('warning')->with('Soil report precaution slugs are missing from the database.', Mockery::any())->once();
});

/** A synthetic approved zinc standard with the six ICAR level codes (mg_kg, extractable_zn). Test data only. @return array<string, mixed> */
function healthReportZincStandard(array $overrides = [], string $deficientUpTo = '0.6'): array
{
    return soilStandard(['unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_zn', 'compatible_nutrient_codes' => ['Zn'], 'classification_ranges' => [
        ['status' => 'acute_deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.3, 'max_operator' => '<='],
        ['status' => 'deficient', 'min_value' => 0.3, 'min_operator' => '>', 'max_value' => $deficientUpTo, 'max_operator' => '<='],
        ['status' => 'latent_deficient', 'min_value' => $deficientUpTo, 'min_operator' => '>', 'max_value' => 1.1, 'max_operator' => '<='],
        ['status' => 'marginally_sufficient', 'min_value' => 1.1, 'min_operator' => '>', 'max_value' => 1.2, 'max_operator' => '<='],
        ['status' => 'adequate', 'min_value' => 1.2, 'min_operator' => '>', 'max_value' => 1.8, 'max_operator' => '<='],
        ['status' => 'high', 'min_value' => 1.8, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
    ], ...$overrides]);
}

test('a zinc result uses the recommendation quantity of its level: missing level → General, 0 → not needed, also when a state standard rates it', function (array $standards, string $zinc, array $shown, array $reason) {
    $setup = healthReportCrop($this);
    useSoilStandards(['nitrogen' => soilStandard(), 'zinc' => healthReportZincStandard()]);
    addSoilStandards(array_map(fn (array $standard): array => [...$standard, 'region_ids' => [$setup['state']->id]], $standards));
    healthReportRecommendation($setup, [['Zn', 'general', '5', null], ['Zn', 'deficient', '8', 'zinc'], ['Zn', 'adequate', '0', 'zinc']]);
    $test = soilTestCreate($this, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        'zinc' => ['reported_value' => $zinc, 'unit_code' => 'mg_kg', 'test_method' => 'fixture_method']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $test['id'])->where('parameter_code', 'zinc')->update(['reporting_basis' => 'extractable_zn']);

    $data = healthReport($this, $setup);
    expect(healthReportNutrient($data, 'Zn'))->toMatchArray($shown)
        ->and(healthReportNutrientReason($data, 'Zn'))->toMatchArray($reason);
})->with([
    'deficient' => [[], '0.4', ['basis' => 'soil_test', 'not_needed' => false, 'light' => 'red'],
        ['soil_status' => 'deficient', 'standard_code' => 'zinc', 'recommended_quantity' => '8', 'reason' => null]],
    'a level without a row' => [[], '1.15', ['basis' => 'general', 'not_needed' => false],
        ['soil_status' => 'general', 'recommended_quantity' => '5', 'reason' => 'no_status_row']],
    'an explicit zero' => [[], '1.5', ['basis' => 'soil_test', 'not_needed' => true, 'crop_total' => '0'],
        ['soil_status' => 'adequate', 'recommended_quantity' => '0', 'reason' => null]],
    // Rated deficient only by the state standard (All India: latent deficient): its row of the same level is used.
    'a state standard' => [['zinc_rajasthan' => healthReportZincStandard(['region_scope' => 'specific'], deficientUpTo: '1.0')], '0.8',
        ['basis' => 'soil_test', 'not_needed' => false], ['soil_status' => 'deficient', 'standard_code' => 'zinc', 'compared_standard_code' => 'zinc_rajasthan', 'recommended_quantity' => '8', 'reason' => null]],
]);

/** Saves the farmer's confirmed value of one ICAR parameter (mg_kg, fixture method) with the given basis. */
function healthReportIcarTest(TestCase $test, array $setup, string $parameter, string $basis, string $value): void
{
    $saved = soilTestCreate($test, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        $parameter => ['reported_value' => $value, 'unit_code' => 'mg_kg', 'test_method' => 'fixture_method']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $saved['id'])->where('parameter_code', $parameter)->update(['reporting_basis' => $basis]);
}

test('a nutrient whose standard is unlinked in the admin falls back to General, although its value is still rated', function () {
    $setup = healthReportCrop($this);
    useSoilStandards(['nitrogen' => soilStandard(), 'zinc' => healthReportZincStandard()]);
    healthReportRecommendation($setup, [['Zn', 'general', '5', null], ['Zn', 'deficient', '8', 'zinc']]);
    healthReportIcarTest($this, $setup, 'zinc', 'extractable_zn', '0.4');
    expect(healthReportNutrientReason(healthReport($this, $setup), 'Zn'))->toMatchArray(['soil_status' => 'deficient', 'reason' => null]);

    updateSoilStandard('zinc', ['nutrient_codes' => []]);
    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'zinc'))->toMatchArray(['state' => 'classified', 'light' => 'red'])
        ->and(healthReportNutrient($data, 'Zn'))->toMatchArray(['basis' => 'general', 'crop_total' => '5'])
        ->and(healthReportNutrientReason($data, 'Zn'))->toMatchArray(['soil_status' => 'general', 'recommended_quantity' => '5', 'reason' => 'no_linked_standard',
            'reason_label' => healthReportLang('soil_report.fertilizer.reasons.no_linked_standard')]);
});

test('the database link decides the parameter: a sulphur standard linked to Zn rates the Zn rows by the sulphur value', function () {
    $setup = healthReportCrop($this);
    useSoilStandards(['nitrogen' => soilStandard(), 'sulphur' => healthReportZincStandard(['reporting_basis' => 'extractable_s'])]);
    healthReportRecommendation($setup, [['Zn', 'general', '5', null], ['Zn', 'deficient', '8', 'sulphur']]);
    healthReportIcarTest($this, $setup, 'sulphur', 'extractable_s', '0.4');

    $data = healthReport($this, $setup);
    expect(healthReportNutrient($data, 'Zn'))->toMatchArray(['basis' => 'soil_test', 'crop_total' => '8'])
        ->and(healthReportNutrientReason($data, 'Zn'))->toMatchArray(['soil_status' => 'deficient', 'standard_code' => 'sulphur', 'recommended_quantity' => '8', 'reason' => null])
        // S has no link of its own, so the tested sulphur value lists Zn only.
        ->and(array_column($data['fertilizer']['nutrients'], 'nutrient'))->toBe(['Zn']);
});

test('without an active All India Zn standard an active state standard still rates zinc, but Zn falls back to General', function () {
    $setup = healthReportCrop($this);
    useSoilStandards(['nitrogen' => soilStandard(), 'zinc' => healthReportZincStandard(['is_active' => false]),
        'zinc_rajasthan' => healthReportZincStandard(['region_scope' => 'specific', 'region_ids' => [$setup['state']->id]])]);
    healthReportRecommendation($setup, [['Zn', 'general', '5', null], ['Zn', 'deficient', '8', 'zinc']]);
    healthReportIcarTest($this, $setup, 'zinc', 'extractable_zn', '0.4');

    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'zinc'))->toMatchArray(['state' => 'classified', 'light' => 'red'])
        ->and(healthReportMeasurement($data, 'zinc'))->toMatchArray(['standard_code' => 'zinc_rajasthan'])
        ->and(healthReportNutrient($data, 'Zn'))->toMatchArray(['basis' => 'general', 'crop_total' => '5'])
        ->and(healthReportNutrientReason($data, 'Zn'))->toMatchArray(['soil_status' => 'general', 'reason' => 'no_linked_standard']);
});

test('two active All India standards linked to N leave N on its General row, although the value is rated', function () {
    $setup = healthReportCrop($this);
    // The second standard names another method, so the lab value still matches only the first one.
    useSoilStandards(['nitrogen' => soilStandard(), 'nitrogen_v2' => soilStandard(['test_method' => 'other_fixture_method'])]);
    healthReportRecommendation($setup, [['N', 'general', '80', null], ['N', 'low', '100', 'nitrogen']]);
    healthReportSoilTest($this, $setup, '8');

    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'nitrogen'))->toMatchArray(['state' => 'classified', 'light' => 'red'])
        ->and(healthReportNutrient($data, 'N'))->toMatchArray(['basis' => 'general', 'crop_total' => '80'])
        ->and(healthReportNutrientReason($data, 'N'))->toMatchArray(['soil_status' => 'general', 'reason' => 'no_linked_standard']);
});

test('a tested nutrient without a row is listed only while its standard is linked to it', function () {
    useSoilStandards(['nitrogen' => soilStandard(), 'potassium' => soilStandard(['reporting_basis' => 'available_k', 'compatible_nutrient_codes' => ['K2O']])]);
    $setup = healthReportCrop($this);
    healthReportRecommendation($setup, [['N', 'general', '80', null]]);
    $saved = soilTestCreate($this, $setup['test_url'], ['test_date' => '2026-11-20', 'results' => [
        'potassium' => ['reported_value' => '30', 'unit_code' => 'kg_ha', 'test_method' => 'fixture_method']]])->assertCreated()->json('data.report');
    DB::table('soil_test_results')->where('soil_test_id', $saved['id'])->where('parameter_code', 'potassium')->update(['reporting_basis' => 'available_k']);
    $data = healthReport($this, $setup);
    expect(array_column($data['fertilizer']['nutrients'], 'nutrient'))->toBe(['N', 'K2O'])
        ->and(healthReportNutrientReason($data, 'K2O'))->toMatchArray(['reason' => 'no_rows']);

    updateSoilStandard('potassium', ['nutrient_codes' => []]);
    $data = healthReport($this, $setup);
    expect(healthReportTile($data, 'potassium'))->toMatchArray(['state' => 'classified'])
        ->and(array_column($data['fertilizer']['nutrients'], 'nutrient'))->toBe(['N']);
});
