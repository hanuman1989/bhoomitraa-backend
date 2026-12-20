<?php

use App\Models\ActivityCategory;
use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\SoilAssessmentType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilReportFixtures.php';

beforeEach(function () {
    useSoilStandards(['phosphorus_in' => reportPhosphorusStandard(), ...reportSaltStandards()]);
    $this->setup = soilTestSetup($this, ['soil_assessment', 'soil_test']);
    $this->cycle = FarmCropCycle::query()->with('farm')->findOrFail($this->setup['cycle_id']);
    $this->report = fn (array $headers = []): array => $this->getJson(reportUrl($this->setup['activity']->id), $headers)->assertOk()
        ->assertJsonPath('status', true)->assertJsonPath('pagination', null)->json('data');
});

test('problems come from the assessment and the soil test; a ruled-out one stays last without treatments', function () {
    ['options' => $options] = reportProblems();
    reportAssessment($this->cycle, ['water_behavior' => [$options['accumulates']], 'soil_problems' => [$options['hard'], $options['white']]]);
    reportLabValues($this, $this->setup);

    $report = ($this->report)();
    $problems = collect($report['problems'])->keyBy('name');

    expect($report['basis']['code'])->toBe('both')
        ->and(array_column($report['problems'], 'name'))->toBe(['Waterlogging', 'Hard soil', 'Low phosphorus', 'Possible salt build-up'])
        ->and($problems['Waterlogging'])->toMatchArray(['evidence' => ['from_assessment'], 'from' => 'You said: Water Accumulates', 'ruled_out' => false, 'reason' => null])
        ->and(array_map(fn (array $treatment): array => [$treatment['name'], $treatment['timing'], $treatment['role'], $treatment['amount_note']], $problems['Waterlogging']['treatments']))
        ->toBe([['Make drainage channels', 'before_sowing', 'primary', null], ['Add compost', 'before_sowing', 'primary', 'ask_expert']])
        ->and($problems['Hard soil']['evidence'])->toBe(['from_assessment', 'needs_check'])
        ->and($problems['Low phosphorus'])->toMatchArray(['evidence' => ['confirmed_by_test'], 'from' => null, 'reason' => 'Your soil test shows Phosphorus (P): Low.'])
        ->and($problems['Possible salt build-up'])->toMatchArray(['evidence' => ['from_assessment', 'ruled_out_by_test'], 'ruled_out' => true,
            'treatments' => [], 'reason' => 'Your soil test shows EC: Non-saline, so this problem was not found.'])
        // A needs_check problem and the ruled-out one stay out of the list; no recommendation exists.
        ->and(array_column($report['todo'], 'title'))->toBe(['Make drainage channels', 'Ask an expert for fertilizer amounts']);
});

test('basis and the what-to-do order for none, assessment and both', function () {
    ['options' => $options] = reportProblems();
    reportRecommendation($this->cycle, ['P2O5' => ['60', ['low' => '80']], 'K2O' => ['40', []]]);
    reportFertilizer('DAP', ['P2O5' => ['46', 'percent_ww'], 'N' => ['18', 'percent_ww']]);
    $codes = fn (array $report): array => array_column($report['todo'], 'code');

    $none = ($this->report)();
    expect($none)->toMatchArray(['assessment' => null, 'soil_test' => null, 'problems' => [], 'technical' => []])
        ->and($none['basis']['code'])->toBe('none')
        ->and($none['evidence'])->toMatchArray(['assessment' => ['done' => false, 'id' => null, 'date' => null, 'label' => null, 'date_source' => null]])
        ->and($codes($none))->toBe(['assessment', 'soil_test', 'apply', 'no_product'])
        ->and(array_column($none['todo'], 'title'))->toBe(['Tell us about the field', 'Get a soil test', 'Apply Phosphate fertilizer', 'No product listed for Potash'])
        ->and($none['fertilizer']['nutrients'][0]['basis']['reason'])->toBe('no_soil_test');

    reportAssessment($this->cycle, ['water_behavior' => [$options['accumulates']]]);
    $assessment = ($this->report)();
    expect($assessment['basis']['code'])->toBe('assessment')
        ->and($codes($assessment))->toBe(['soil_test', 'treatment', 'apply', 'no_product'])
        ->and(array_column($assessment['assessment']['answers'], 'field'))->toBe(SoilAssessmentType::CATEGORIES)
        ->and($assessment['evidence']['assessment'])->toMatchArray(['done' => true, 'date' => '2026-12-02', 'date_source' => 'assessed']);

    reportLabValues($this, $this->setup);
    $both = ($this->report)();
    expect($both['basis']['code'])->toBe('both')
        ->and($codes($both))->toBe(['treatment', 'apply', 'no_product'])
        ->and($both['fertilizer']['nutrients'][0])->toMatchArray(['code' => 'P2O5', 'per_ha' => '80.0'])
        ->and($both['fertilizer']['nutrients'][0]['basis']['code'])->toBe('soil_test')
        ->and(collect($both['technical'])->firstWhere('code', 'phosphorus'))->toMatchArray(['standard_code' => 'phosphorus_in', 'level' => 'low',
            'quantity_basis' => [['nutrient_code' => 'P2O5', 'basis' => 'soil_test', 'standard_code' => 'phosphorus_in', 'level' => 'low',
                'same_standard_as_soil_test' => true, 'per_ha' => '80.0', 'unit' => 'kg', 'unit_label' => 'kg', 'area_unit' => 'ha', 'area_unit_label' => 'ha']]]);
});

test('a soil test alone gives basis test with every parameter in the soil test section', function () {
    reportLabValues($this, $this->setup);

    $report = ($this->report)();
    $parameters = collect($report['soil_test']['parameters'])->keyBy('code');

    expect($report['basis']['code'])->toBe('test')
        ->and(array_column($report['todo'], 'code'))->toBe(['assessment', 'no_recommendation'])
        ->and($report['fertilizer'])->toMatchArray(['status' => 'no_recommendation', 'recommendation_id' => null, 'nutrients' => []])
        ->and($parameters)->toHaveCount(12)
        ->and($parameters['phosphorus'])->toMatchArray(['value' => '8', 'unit_label' => 'kg/ha', 'state' => 'rated', 'standard_code' => 'phosphorus_in',
            'level' => ['code' => 'low', 'label' => 'Low', 'light' => 'red', 'range_label' => '< 10']])
        ->and($parameters['electrical_conductivity']['level']['code'])->toBe('non_saline')
        ->and($parameters['nitrogen'])->toMatchArray(['value' => null, 'state' => 'not_tested', 'state_label' => 'Not tested'])
        ->and($report['evidence']['soil_test'])->toMatchArray(['done' => true, 'date' => '2026-12-10', 'label' => '10 Dec 2026', 'date_source' => 'test_date']);
});

test('a soil test without a test date shows the day it was added, in the report and the summary', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 08:00', 'UTC'));
    $id = soilTestCreate($this, $this->setup['url'], ['results' => ['phosphorus' => ['reported_value' => '8', 'unit_code' => 'kg_ha']]])
        ->assertCreated()->json('data.report.id');
    $expected = ['done' => true, 'id' => $id, 'date' => '2026-12-19', 'label' => '19 Dec 2026', 'date_source' => 'uploaded'];

    $timeline = collect($this->getJson("/api/account/farm-crops/{$this->setup['cycle_id']}/timeline")->assertOk()->json('data.sections'))
        ->flatMap(fn (array $section): array => $section['activities'])->firstWhere('id', $this->setup['activity']->id);

    expect(($this->report)()['evidence'])->toMatchArray(['soil_test' => $expected,
        'assessment' => ['done' => false, 'id' => null, 'date' => null, 'label' => null, 'date_source' => null]])
        ->and($timeline['soil_report_summary']['evidence']['soil_test'])->toBe($expected);
});

test('a report without confirmed results is not used', function () {
    soilTestCreate($this, $this->setup['url'], ['test_date' => '2026-12-10', 'files' => [soilTestPdf()]])->assertCreated();

    expect(($this->report)()['basis']['code'])->toBe('none');
});

test('labels follow the request locale', function () {
    reportLabValues($this, $this->setup);
    reportRecommendation($this->cycle, ['N' => ['100', []], 'P2O5' => ['60', ['low' => '80']]]);
    reportFertilizer('Liquid NZ', ['N' => ['200', 'g_per_l'], 'Zn' => ['50', 'g_per_l']]);
    $product = 'data.fertilizer.nutrients.0.products.0';

    $this->getJson(reportUrl($this->setup['activity']->id), ['X-Locale' => 'hi'])->assertOk()
        ->assertJsonPath('message', 'मिट्टी की रिपोर्ट मिल गई।')
        ->assertJsonPath('data.basis.label', 'सिर्फ़ मिट्टी जांच')
        ->assertJsonPath('data.todo.0.title', 'खेत का हाल बताएँ')
        ->assertJsonPath("$product.content_unit_label", 'ग्राम/लीटर')
        ->assertJsonPath("$product.also.0.content_unit_label", 'ग्राम/लीटर')
        ->assertJsonPath('data.fertilizer.nutrients.0.unit_label', 'किलो')
        ->assertJsonPath('data.fertilizer.nutrients.0.area_unit_label', 'हेक्टेयर')
        ->assertJsonPath("$product.unit_label", 'किलो')
        ->assertJsonPath("$product.area_unit_label", 'हेक्टेयर')
        ->assertJsonPath('data.technical.2.code', 'phosphorus')
        ->assertJsonPath('data.technical.2.quantity_basis.0.unit_label', 'किलो')
        ->assertJsonPath('data.technical.2.quantity_basis.0.area_unit_label', 'हेक्टेयर');
    $this->getJson(reportUrl($this->setup['activity']->id))->assertOk()
        ->assertJsonPath('message', 'Soil report retrieved successfully.')
        ->assertJsonPath('data.basis.label', 'Soil test only')
        ->assertJsonPath("$product.content_unit_label", 'g/L')
        ->assertJsonPath("$product.also.0.content_unit_label", 'g/L')
        ->assertJsonPath('data.fertilizer.nutrients.0.unit_label', 'kg')
        ->assertJsonPath("$product.area_unit_label", 'ha')
        ->assertJsonPath('data.technical.2.quantity_basis.0.unit_label', 'kg');
});

test('another farmer\'s activity and an activity without the soil smart actions are 404', function () {
    // A second setup signs in another farmer.
    $other = soilTestSetup($this, ['weather_forecast']);
    $this->getJson(reportUrl($other['activity']->id))->assertNotFound();
    $this->getJson(reportUrl($this->setup['activity']->id))->assertNotFound();
});

/** Another activity on the cycle from a new template with the given smart actions. */
function reportExtraActivity(array $setup, array $smartActions): FarmCropActivity
{
    $template = CropActivityTemplate::factory()->for($setup['crop'], 'crop')
        ->for(ActivityCategory::factory()->withNames('Other', 'अन्य')->create(['is_active' => true, 'icon' => 'ShovelIcon']), 'category')
        ->withTitles('Other work', 'अन्य काम')->create(['season_scope' => 'all', 'is_active' => true, 'schedule_type' => 'before_sowing',
            'start_offset_days' => 2, 'end_offset_days' => 10, 'smart_actions' => $smartActions]);
    $activity = $setup['activity']->replicate();
    $activity->forceFill(['crop_activity_template_id' => $template->id])->save();

    return $activity;
}

test('the summary is sent only once there is an assessment or a confirmed soil test; the full report always', function (string $basis) {
    ['options' => $options] = reportProblems();
    if (in_array($basis, ['assessment', 'both'], true)) {
        reportAssessment($this->cycle, ['water_behavior' => [$options['accumulates']]]);
    }
    if (in_array($basis, ['test', 'both'], true)) {
        reportLabValues($this, $this->setup);
    }
    // A report with a file only has no confirmed results: it gives no basis.
    soilTestCreate($this, $this->setup['url'], ['files' => [soilTestPdf()]])->assertCreated();

    $activity = collect($this->getJson("/api/account/farm-crops/{$this->setup['cycle_id']}/timeline")->assertOk()->json('data.sections'))
        ->flatMap(fn (array $section): array => $section['activities'])->firstWhere('id', $this->setup['activity']->id);

    expect(($this->report)()['basis']['code'])->toBe($basis);
    if ($basis === 'none') {
        expect($activity)->not->toHaveKey('soil_report_summary');
    } else {
        expect($activity['soil_report_summary']['basis'])->toBe($basis);
    }
})->with(['none', 'assessment', 'test', 'both']);

test('an activity mutation carries the summary once the report has a basis', function () {
    $saved = soilTestCreate($this, $this->setup['url'], ['files' => [soilTestPdf()]])->assertCreated()->json('data');
    expect($saved['activity'])->not->toHaveKey('soil_report_summary');

    $results = $this->patchJson("{$this->setup['url']}/reports/{$saved['report']['id']}/results", [
        'expected_updated_at' => $saved['report']['updated_at'], 'results' => ['soil_ph' => ['reported_value' => '7.2']],
    ])->assertOk()->json('data');
    expect($results['activity']['soil_report_summary']['basis'])->toBe('test');
});

test('the timeline shows the summary only on soil activities, built once per crop cycle', function () {
    ['options' => $options] = reportProblems();
    reportAssessment($this->cycle, ['water_behavior' => [$options['accumulates']]]);
    reportLabValues($this, $this->setup);
    $plain = reportExtraActivity($this->setup, ['weather_forecast']);
    $url = "/api/account/farm-crops/{$this->setup['cycle_id']}/timeline";
    $activities = fn (): array => collect($this->getJson($url)->assertOk()->json('data.sections'))->flatMap(fn (array $section): array => $section['activities'])
        ->keyBy('id')->all();
    $queries = function () use ($url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $timeline = $activities();
    expect($timeline[$plain->id])->not->toHaveKey('soil_report_summary')
        ->and($timeline[$this->setup['activity']->id]['soil_report_summary'])->toMatchArray([
            'basis' => 'both', 'basis_label' => 'Soil test and field assessment',
            'counts' => ['problems' => 2, 'treatments' => 2, 'nutrients' => null, 'test_values' => 3],
            'first_action' => ['code' => 'treatment', 'title' => 'Make drainage channels', 'subtitle' => 'Waterlogging'],
            'report_route' => 'account.crop-activities.soil-report',
        ])
        ->and($timeline[$this->setup['activity']->id]['soil_report_summary']['evidence']['assessment'])->toMatchArray(['done' => true, 'label' => '2 Dec 2026']);

    $one = $queries();
    reportExtraActivity($this->setup, ['soil_test']);
    reportExtraActivity($this->setup, ['soil_assessment', 'weather_forecast']);
    $three = $queries();

    expect(collect($activities())->filter(fn (array $activity): bool => isset($activity['soil_report_summary'])))->toHaveCount(3)
        ->and($three)->toBe($one);
});
