<?php

use App\Models\ActivityCategory;
use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\KnowledgeSource;
use App\Models\SoilTest;
use App\Services\SoilAssessment\SoilContextService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/../FarmCropFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
});

/** An active 1 ha crop whose "Arrange soil testing" activity offers the given smart actions. Signs in a new farmer. */
function soilTestSetup(TestCase $test, array $smartActions = ['soil_test', 'weather_forecast']): array
{
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $category = ActivityCategory::factory()->withNames('Soil', 'मिट्टी')->create(['is_active' => true, 'icon' => 'ShovelIcon']);
    $template = CropActivityTemplate::factory()->for($context['crop'], 'crop')->for($category, 'category')
        ->withTitles('Arrange soil testing', 'मिट्टी जांच की व्यवस्था')
        ->create(['season_scope' => 'all', 'is_active' => true, 'schedule_type' => 'before_sowing',
            'start_offset_days' => 2, 'end_offset_days' => 10, 'smart_actions' => $smartActions]);
    $template->knowledgeSources()->sync([KnowledgeSource::factory()->active()->create()->id]);
    $ready = cropManagerReady($test, $context);
    $test->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();
    $test->postJson("/api/account/farm-crops/{$ready['id']}/timeline/generate")->assertOk();

    return [...$context, 'template' => $template, ...soilTestActivity($ready['id'], $template)];
}

function soilTestActivity(int $cycleId, CropActivityTemplate $template): array
{
    $activity = FarmCropActivity::query()->where('farm_crop_cycle_id', $cycleId)->where('crop_activity_template_id', $template->id)->firstOrFail();

    return ['cycle_id' => $cycleId, 'activity' => $activity, 'url' => "/api/account/crop-activities/{$activity->id}/smart-actions/soil-test"];
}

/** A second active crop on the same farm, copied from the first (set up directly, as the wizard needs a mapped farm). */
function soilTestSecondCrop(TestCase $test, array $setup): array
{
    $copy = FarmCropCycle::query()->findOrFail($setup['cycle_id'])->replicate();
    $copy->forceFill(['creation_key' => (string) Str::uuid(), 'timeline_generated_at' => null, 'timeline_alert_seen_at' => null])->save();
    $test->postJson("/api/account/farm-crops/{$copy->id}/timeline/generate")->assertOk();

    return soilTestActivity($copy->id, $setup['template']);
}

/** Saves a report through the API (multipart when files are given) with a new or the given Idempotency-Key. */
function soilTestCreate(TestCase $test, string $url, array $data, ?string $key = null): TestResponse
{
    return $test->post("$url/reports", $data, ['Accept' => 'application/json', 'Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/** Draws the same square boundary on a crop directly; SQLite stores the GeoJSON as text. */
function soilTestBoundary(int $cycleId): void
{
    DB::table('farm_crop_cycles')->where('id', $cycleId)->update(['boundary' => json_encode(cropManagerPolygon(), JSON_THROW_ON_ERROR), 'boundary_source' => 'manual']);
}

function soilTestPdf(string $name = 'report.pdf', int $kb = 200): UploadedFile
{
    return UploadedFile::fake()->create($name, $kb, 'application/pdf');
}

test('the read payload has the header, permissions, the 12 parameters and upload limits, and no report yet', function () {
    $setup = soilTestSetup($this);

    $data = $this->getJson($setup['url'])->assertOk()->assertJsonPath('message', 'Soil test retrieved successfully.')->json('data');
    $crop = $setup['crop']->load('translations')->translatedName();
    expect($data['subtitle'])->toBe("For Arrange soil testing · $crop · {$setup['farm']->name} 1 Hectare");
    expect($data['context'])->toBe(['activity_title' => 'Arrange soil testing', 'crop_label' => $crop, 'farm_label' => $setup['farm']->name, 'area_label' => '1 Hectare']);
    expect($data['permissions'])->toBe(['can_add_report' => true, 'can_edit_results' => true, 'read_only_reason' => null]);
    expect($data)->toMatchArray(['has_reports' => false, 'history_available' => false, 'displayed_report' => null, 'banner' => null]);
    expect($data['upload_limits'])->toBe(['mime_types' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
        'extensions' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'], 'max_files' => 10, 'max_file_kb' => 10240]);

    $parameters = collect($data['parameters'])->keyBy('code');
    expect($parameters->keys()->all())->toBe(['soil_ph', 'electrical_conductivity', 'organic_carbon', 'nitrogen', 'phosphorus', 'potassium',
        'sulphur', 'zinc', 'iron', 'copper', 'manganese', 'boron']);
    expect($parameters->where('group', 'primary')->count())->toBe(6);
    // pH is unitless: no unit choice.
    expect($parameters['soil_ph'])->toMatchArray(['label' => 'Soil pH', 'other_label' => 'मिट्टी का पीएच', 'short_label' => 'pH',
        'icon' => 'FlaskConicalIcon', 'symbol' => null, 'unitless' => true, 'units' => [], 'default_unit' => null, 'max' => 14]);
    expect($parameters['electrical_conductivity']['units'])->toBe([['code' => 'ds_m', 'label' => 'dS/m'], ['code' => 'ms_cm', 'label' => 'mS/cm'], ['code' => 'us_cm', 'label' => 'µS/cm']]);
    expect(array_column($parameters['organic_carbon']['units'], 'code'))->toBe(['percent', 'g_kg']);
    expect($parameters['potassium'])->toMatchArray(['label' => 'Potassium (K)', 'other_label' => 'पोटैशियम', 'symbol' => 'K', 'default_unit' => 'kg_ha',
        'basis_options' => [['code' => 'k', 'label' => 'K (elemental)'], ['code' => 'k2o', 'label' => 'K₂O']]]);
    expect($parameters['phosphorus']['other_label'])->toBe('फास्फोरस');
    expect($parameters['zinc'])->toMatchArray(['group' => 'more', 'default_unit' => 'ppm', 'basis_options' => []]);
    // Reading records nothing.
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);

    $hindi = $this->getJson($setup['url'], ['X-Locale' => 'hi'])->assertOk()->json('data');
    expect($hindi['parameters'][0])->toMatchArray(['label' => 'मिट्टी का पीएच', 'other_label' => 'Soil pH']);
    expect($hindi['context']['area_label'])->toBe('1 हेक्टेयर');
    expect($hindi['subtitle'])->toStartWith('मिट्टी जांच की व्यवस्था के लिए · ');
});

test('another farmer gets 404 and a template without the action gets 422', function () {
    $setup = soilTestSetup($this);
    $without = soilTestSetup($this, ['crop_details']);

    $this->getJson($without['url'])->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->getJson($setup['url'])->assertNotFound();
    soilTestCreate($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]])->assertNotFound();
    $this->assertDatabaseCount('soil_tests', 0);
});

test('uploading photos and a PDF saves one report with every page, records usage once and starts the activity', function () {
    $setup = soilTestSetup($this);
    $files = [UploadedFile::fake()->image('page-1.jpg'), UploadedFile::fake()->image('page-2.png'), soilTestPdf()];

    $data = soilTestCreate($this, $setup['url'], ['files' => $files, 'test_date' => '2026-11-15', 'laboratory_name' => 'Example Soil Testing Lab'])
        ->assertCreated()->assertJsonPath('message', 'Soil test report saved.')->json('data');

    expect($data['activity'])->toMatchArray(['id' => $setup['activity']->id, 'status' => 'in_progress', 'tools_remaining' => 0]);
    expect(collect($data['activity']['smart_actions'])->keyBy('key')['soil_test']['used_at_label'])->toBe('24 Nov');
    $report = $data['report'];
    expect($report)->toMatchArray(['source_key' => 'current_crop', 'source_label' => 'Current Crop Soil Test Report',
        'test_date' => '2026-11-15', 'test_date_label' => '15 Nov 2026', 'date_known' => true, 'laboratory_name' => 'Example Soil Testing Lab',
        'area_scope' => 'unknown', 'area_label' => 'Sample area not known', 'applicability' => 'uncertain',
        'applicability_note' => 'The sample area of this report is not known.', 'is_shared' => false, 'is_displayed' => true,
        'files_count' => 3, 'results_count' => 0, 'primary_results' => [], 'has_more_results' => false, 'results' => [],
        'can_edit_results' => true, 'needs_shared_confirmation' => false]);
    expect(array_column($report['files'], 'kind'))->toBe(['image', 'image', 'pdf']);
    expect(array_column($report['files'], 'name'))->toBe(['page-1.jpg', 'page-2.png', 'report.pdf']);
    expect($report['files'][0])->not->toHaveKey('storage_key');
    expect($data['soil_test'])->toMatchArray(['has_reports' => true, 'history_available' => true,
        'banner' => ['tone' => 'success', 'text' => 'A soil test report is saved for this crop.', 'other_text' => 'इस फसल की मिट्टी जांच रिपोर्ट सहेजी गई है।']]);
    expect($data['soil_test']['displayed_report']['id'])->toBe($report['id']);

    $test = SoilTest::query()->sole();
    expect($test->only(['farm_id', 'farm_crop_cycle_id', 'area_scope', 'verification_status']))->toBe([
        'farm_id' => $setup['farm']->id, 'farm_crop_cycle_id' => $setup['cycle_id'], 'area_scope' => 'unknown', 'verification_status' => 'pending']);
    expect($test->area_snapshot)->toMatchArray(['source_crop_cycle_id' => $setup['cycle_id'], 'cultivated_area' => '1.00000000', 'area_unit' => 'hectare']);
    expect($test->fileRefs())->toHaveCount(3);
    foreach ($test->fileRefs() as $ref) {
        expect($ref['storage_key'])->toStartWith("soil-tests/{$setup['farm']->id}/");
        Storage::disk('private')->assertExists($ref['storage_key']);
    }
    // A file-only report has no result rows.
    $this->assertDatabaseCount('soil_test_results', 0);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);
});

test('manual entry saves only the values given, as written, and never stores a missing value or zero', function () {
    $setup = soilTestSetup($this);

    // One additional parameter is enough.
    $data = soilTestCreate($this, $setup['url'], ['results' => ['zinc' => ['reported_value' => '0.8', 'unit_code' => 'ppm']]])->assertCreated()->json('data.report');
    expect($data)->toMatchArray(['results_count' => 1, 'primary_results' => [], 'has_more_results' => true, 'files' => [], 'test_date' => null]);

    $data = soilTestCreate($this, $setup['url'], ['results' => [
        'soil_ph' => ['reported_value' => ' 7.4 '],
        'nitrogen' => ['reported_value' => '< 5', 'unit_code' => 'kg_ha'],
        'phosphorus' => ['reported_value' => '>=12.5', 'unit_code' => 'kg_ha', 'reporting_basis' => 'p2o5', 'test_method' => 'Olsen'],
        'potassium' => ['reported_value' => 'Trace', 'unit_code' => null],
    ]])->assertCreated()->json('data.report');
    expect(array_column($data['results'], 'code'))->toBe(['soil_ph', 'nitrogen', 'phosphorus', 'potassium']);
    expect($data['primary_results'][0])->toMatchArray(['code' => 'soil_ph', 'short_label' => 'pH', 'other_short_label' => 'पीएच',
        'display_value' => '7.4', 'unit_code' => 'unitless', 'unit_label' => null]);
    expect($data['results'][2])->toMatchArray(['reported_value' => '>=12.5', 'numeric_value' => '12.500000', 'qualifier' => 'gte',
        'unit_label' => 'kg/ha', 'reporting_basis' => 'p2o5', 'basis_label' => 'P₂O₅', 'test_method' => 'Olsen']);

    $rows = DB::table('soil_test_results')->where('soil_test_id', $data['id'])->get()->keyBy('parameter_code');
    expect($rows)->toHaveCount(4);
    expect([$rows['soil_ph']->reported_value, (float) $rows['soil_ph']->numeric_value, $rows['soil_ph']->qualifier, $rows['soil_ph']->unit_code])->toBe(['7.4', 7.4, 'eq', 'unitless']);
    expect([(float) $rows['nitrogen']->numeric_value, $rows['nitrogen']->qualifier])->toBe([5.0, 'lt']);
    // A qualitative result is text: no number, no unit, never 0.
    expect([$rows['potassium']->reported_value, $rows['potassium']->numeric_value, $rows['potassium']->qualifier, $rows['potassium']->unit_code])
        ->toBe(['Trace', null, null, null]);
});

test('results are checked per parameter: value, range, decimals, unit and basis', function () {
    $setup = soilTestSetup($this);
    $invalid = fn (array $results) => soilTestCreate($this, $setup['url'], ['results' => $results])->assertUnprocessable();

    $invalid(['nitrogen' => ['reported_value' => 'high']])
        ->assertJsonValidationErrors(['results.nitrogen.reported_value' => 'Enter a number such as 7.4 or < 0.1, or Trace or Not detected.']);
    $invalid(['soil_ph' => ['reported_value' => '15']])->assertJsonValidationErrors(['results.soil_ph.reported_value' => 'Enter a value from 0 to 14.']);
    $invalid(['organic_carbon' => ['reported_value' => '120', 'unit_code' => 'percent']])->assertJsonValidationErrors(['results.organic_carbon.reported_value' => 'Enter a value from 0 to 100.']);
    $invalid(['nitrogen' => ['reported_value' => '1.1234567']])->assertJsonValidationErrors('results.nitrogen.reported_value');
    $invalid(['nitrogen' => ['reported_value' => '']])->assertJsonValidationErrors(['results.nitrogen.reported_value' => 'Enter the value written in the report.']);
    $invalid(['nitrogen' => ['reported_value' => '210', 'unit_code' => 'percent']])->assertJsonValidationErrors(['results.nitrogen.unit_code' => 'Choose one of the listed units.']);
    $invalid(['soil_ph' => ['reported_value' => '7', 'unit_code' => 'kg_ha']])->assertJsonValidationErrors('results.soil_ph.unit_code');
    $invalid(['phosphorus' => ['reported_value' => '18', 'reporting_basis' => 'k2o']])->assertJsonValidationErrors('results.phosphorus.reporting_basis');
    $invalid(['nitrogen' => ['reported_value' => '210', 'reporting_basis' => 'p']])->assertJsonValidationErrors('results.nitrogen.reporting_basis');
    $invalid(['calcium' => ['reported_value' => '5']])->assertJsonValidationErrors(['results' => 'Choose one of the listed soil test parameters.']);

    soilTestCreate($this, $setup['url'], [])->assertUnprocessable()->assertJsonValidationErrors(['files' => 'Add a report file or at least one test result.']);
    soilTestCreate($this, $setup['url'], ['test_date' => '2026-11-25', 'results' => ['zinc' => ['reported_value' => '1']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['test_date' => 'Enter a test date that is not in the future.']);
    soilTestCreate($this, $setup['url'], ['test_date' => '2026-11-10', 'sample_collected_at' => '2026-11-12', 'results' => ['zinc' => ['reported_value' => '1']]])
        ->assertUnprocessable()->assertJsonValidationErrors('sample_collected_at');
    $this->post("{$setup['url']}/reports", ['results' => ['zinc' => ['reported_value' => '1']]], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    $this->assertDatabaseCount('soil_tests', 0);
});

test('wrong file types, oversized files and too many files are rejected and nothing is stored', function () {
    $setup = soilTestSetup($this);

    soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->create('notes.txt', 5, 'text/plain')]])
        ->assertUnprocessable()->assertJsonValidationErrors(['files.0' => 'Upload a JPG, PNG or WebP photo, or a PDF.']);
    soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf('big.pdf', 10241)]])
        ->assertUnprocessable()->assertJsonValidationErrors(['files.0' => 'Each file may not be larger than 10 MB.']);
    soilTestCreate($this, $setup['url'], ['files' => array_map(fn (int $page): UploadedFile => soilTestPdf("page-$page.pdf", 10), range(1, 11))])
        ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'A report can have up to 10 files.']);

    $this->assertDatabaseCount('soil_tests', 0);
    expect(Storage::disk('private')->allFiles())->toBe([]);
});

test('results are added to and corrected on the same report; unlisted results stay and remove deletes one', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf()]])->assertCreated()->json('data.report');
    $patch = fn (array $body) => $this->patchJson("{$setup['url']}/reports/{$report['id']}/results", $body);

    $this->travel(1)->seconds();
    $saved = $patch(['expected_updated_at' => $report['updated_at'], 'results' => [
        'nitrogen' => ['reported_value' => '210', 'unit_code' => 'kg_ha'], 'sulphur' => ['reported_value' => '12', 'unit_code' => 'ppm'],
    ]])->assertOk()->assertJsonPath('message', 'Test results saved.')->json('data.report');
    expect($saved)->toMatchArray(['id' => $report['id'], 'files_count' => 1, 'results_count' => 2]);

    $this->travel(1)->seconds();
    $saved = $patch(['expected_updated_at' => $saved['updated_at'], 'results' => [
        'nitrogen' => ['reported_value' => '215', 'unit_code' => 'kg_ha'], 'sulphur' => ['remove' => true],
    ]])->assertOk()->json('data.report');
    expect(collect($saved['results'])->pluck('display_value', 'code')->all())->toBe(['nitrogen' => '215']);

    // Unlisted results stay as they are.
    $this->travel(1)->seconds();
    $saved = $patch(['expected_updated_at' => $saved['updated_at'], 'results' => ['zinc' => ['reported_value' => '0.6', 'unit_code' => 'ppm']]])->assertOk()->json('data.report');
    expect(collect($saved['results'])->pluck('display_value', 'code')->all())->toBe(['nitrogen' => '215', 'zinc' => '0.6']);
    $this->assertDatabaseCount('soil_tests', 1);

    // A write over a newer change is a 409 that asks to reload.
    $patch(['expected_updated_at' => $report['updated_at'], 'results' => ['zinc' => ['reported_value' => '0.7']]])->assertConflict()
        ->assertJsonPath('errors.reload', ['stale_revision'])->assertJsonPath('message', 'This report was changed. Reload to see the latest.');
    $patch(['results' => ['zinc' => ['reported_value' => '0.7']]])->assertUnprocessable()->assertJsonValidationErrors('expected_updated_at');
    $patch(['expected_updated_at' => $saved['updated_at'], 'results' => []])->assertUnprocessable()->assertJsonValidationErrors('results');

    // A report without files keeps at least one result.
    $manual = soilTestCreate($this, $setup['url'], ['results' => ['boron' => ['reported_value' => '0.4']]])->assertCreated()->json('data.report');
    $this->patchJson("{$setup['url']}/reports/{$manual['id']}/results", ['expected_updated_at' => $manual['updated_at'], 'results' => ['boron' => ['remove' => true]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['results' => 'Add a report file or at least one test result.']);
    expect(SoilTest::query()->findOrFail($manual['id'])->results()->count())->toBe(1);
});

test('the shown report is this crop\'s, then an applicable farm report, then a matching previous crop; others stay in history', function () {
    $setup = soilTestSetup($this);
    $second = soilTestSecondCrop($this, $setup);
    soilTestBoundary($setup['cycle_id']);
    $first = soilTestCreate($this, $setup['url'], ['results' => ['nitrogen' => ['reported_value' => '200', 'unit_code' => 'kg_ha']]])->assertCreated()->json('data.report.id');

    // A report from another crop with an unknown sample area is history only.
    $data = $this->getJson($second['url'])->assertOk()->json('data');
    expect($data)->toMatchArray(['has_reports' => true, 'history_available' => true, 'displayed_report' => null, 'banner' => null]);

    // The same boundary, saved as that crop's area, is a matching previous crop report.
    DB::table('soil_tests')->where('id', $first)->update(['area_scope' => 'crop_area']);
    expect($this->getJson($second['url'])->json('data.displayed_report'))->toBeNull();
    soilTestBoundary($second['cycle_id']);
    $shown = $this->getJson($second['url'])->json('data');
    expect($shown['displayed_report'])->toMatchArray(['id' => $first, 'source_key' => 'previous_crop', 'source_label' => 'Previous Crop Soil Test Report',
        'applicability' => 'applicable', 'applicability_note' => 'This report covers this crop’s field.', 'is_shared' => true]);
    expect($shown['banner']['text'])->toBe('A soil test report is available for your farm.');

    // A whole-farm report of the (unmapped) farm comes before it.
    $farmReport = soilTestCreate($this, $setup['url'], ['results' => ['zinc' => ['reported_value' => '1', 'unit_code' => 'ppm']]])->assertCreated()->json('data.report.id');
    DB::table('soil_tests')->where('id', $farmReport)->update(['area_scope' => 'farm', 'area_snapshot' => null]);
    expect($this->getJson($second['url'])->json('data.displayed_report'))->toMatchArray(['id' => $farmReport, 'source_key' => 'farm',
        'source_label' => 'Farm Soil Test Report', 'area_label' => 'Entire farm', 'other_area_label' => 'पूरा खेत']);

    // This crop's own report always comes first, even with an unknown date and area.
    $own = soilTestCreate($this, $second['url'], ['files' => [soilTestPdf()]])->assertCreated()->json('data.report.id');
    expect($this->getJson($second['url'])->json('data.displayed_report.id'))->toBe($own);
    expect(SoilTest::query()->findOrFail($farmReport)->only(['farm_crop_cycle_id', 'area_scope']))->toBe(['farm_crop_cycle_id' => $setup['cycle_id'], 'area_scope' => 'farm']);
});

test('undated reports come after dated ones and never take the upload date', function () {
    $setup = soilTestSetup($this);
    $older = soilTestCreate($this, $setup['url'], ['test_date' => '2026-11-10', 'files' => [soilTestPdf()]])->json('data.report.id');
    $this->travel(1)->hours();
    $undated = soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf()]])->json('data.report');
    $this->travel(1)->hours();
    $newer = soilTestCreate($this, $setup['url'], ['test_date' => '2026-11-20', 'files' => [soilTestPdf()]])->json('data.report.id');

    expect($undated)->toMatchArray(['test_date' => null, 'test_date_label' => null, 'date_known' => false, 'saved_date_label' => 'Saved on 24 Nov 2026']);
    expect($this->getJson($setup['url'])->json('data.displayed_report.id'))->toBe($newer);
    expect(array_column($this->getJson("{$setup['url']}/history")->json('data'), 'id'))->toBe([$newer, $older, $undated['id']]);
});

test('a shared report needs confirmation to correct, keeps its crop, and a new crop report leaves it unchanged', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['results' => ['nitrogen' => ['reported_value' => '200', 'unit_code' => 'kg_ha']]])->json('data.report');
    DB::table('soil_tests')->where('id', $report['id'])->update(['area_scope' => 'farm', 'area_snapshot' => null]);
    $second = soilTestSecondCrop($this, $setup);

    $shown = $this->getJson("{$second['url']}/reports/{$report['id']}")->assertOk()->json('data');
    expect($shown)->toMatchArray(['is_shared' => true, 'needs_shared_confirmation' => true]);
    $body = ['expected_updated_at' => $shown['updated_at'], 'results' => ['nitrogen' => ['reported_value' => '205', 'unit_code' => 'kg_ha']]];
    $this->patchJson("{$second['url']}/reports/{$report['id']}/results", $body)->assertUnprocessable()
        ->assertJsonValidationErrors(['confirm_shared_correction' => 'This report is also shown for other crops on your farm. Confirm the change to save it.']);
    $this->post("{$second['url']}/reports/{$report['id']}/files", ['files' => [soilTestPdf()]], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors('confirm_shared_correction');

    $this->travel(1)->seconds();
    $this->patchJson("{$second['url']}/reports/{$report['id']}/results", [...$body, 'confirm_shared_correction' => true])->assertOk();
    expect(SoilTest::query()->findOrFail($report['id'])->only(['farm_crop_cycle_id', 'area_scope']))->toBe(['farm_crop_cycle_id' => $setup['cycle_id'], 'area_scope' => 'farm']);
    // Correcting the shared report marks the action used on the crop that corrected it.
    expect(DB::table('farm_crop_activity_smart_actions')->where('farm_crop_activity_id', $second['activity']->id)->count())->toBe(1);
});

test('files can be added to a manual report and are shown only to the owner; a failed save deletes the stored files', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7.1']]])->json('data.report');
    $key = (string) Str::uuid();
    $attach = fn () => $this->post("{$setup['url']}/reports/{$report['id']}/files", ['files' => [soilTestPdf('scan.pdf')]], ['Accept' => 'application/json', 'Idempotency-Key' => $key]);

    $saved = $attach()->assertOk()->assertJsonPath('message', 'Report files added.')->json('data.report');
    expect($saved)->toMatchArray(['id' => $report['id'], 'files_count' => 1, 'results_count' => 1]);
    // The same Idempotency-Key adds nothing more.
    expect($attach()->assertOk()->json('data.report.files_count'))->toBe(1);
    $this->post("{$setup['url']}/reports/{$report['id']}/files", [], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'Choose at least one report file.']);

    $file = $saved['files'][0]['id'];
    $this->get("{$setup['url']}/reports/{$report['id']}/files/$file")->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
    $this->get("{$setup['url']}/reports/{$report['id']}/files/".Str::uuid())->assertNotFound();

    // Another farmer reaches neither the activity nor the file.
    $other = soilTestSetup($this);
    $this->get("{$setup['url']}/reports/{$report['id']}/files/$file")->assertNotFound();
    $this->getJson("{$other['url']}/reports/{$report['id']}")->assertNotFound();

    // A database failure after the files were stored removes them; nothing is saved or recorded.
    SoilTest::saving(fn () => throw new RuntimeException('Database is down.'));
    $failedKey = (string) Str::uuid();
    soilTestCreate($this, $other['url'], ['files' => [soilTestPdf()]], $failedKey)->assertServerError();
    expect(Storage::disk('private')->allFiles("soil-tests/{$other['farm']->id}"))->toBe([]);
    expect(SoilTest::query()->where('farm_id', $other['farm']->id)->count())->toBe(0);
    expect(DB::table('farm_crop_activity_smart_actions')->where('farm_crop_activity_id', $other['activity']->id)->count())->toBe(0);
    // The farmer retries with the same key once the database is back.
    SoilTest::flushEventListeners();
    soilTestCreate($this, $other['url'], ['files' => [soilTestPdf()]], $failedKey)->assertCreated();
});

test('a repeated Idempotency-Key returns the first report; the key with different details is a 409', function () {
    $setup = soilTestSetup($this);
    $key = (string) Str::uuid();
    $body = ['results' => ['nitrogen' => ['reported_value' => '210', 'unit_code' => 'kg_ha']]];

    $first = soilTestCreate($this, $setup['url'], $body, $key)->assertCreated()->json('data.report.id');
    expect(soilTestCreate($this, $setup['url'], $body, $key)->assertCreated()->json('data.report.id'))->toBe($first);
    soilTestCreate($this, $setup['url'], ['results' => ['nitrogen' => ['reported_value' => '211', 'unit_code' => 'kg_ha']]], $key)
        ->assertConflict()->assertJsonPath('errors.reload', ['idempotency']);

    $this->assertDatabaseCount('soil_tests', 1);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);
});

test('reads never record usage; writes record it once and never complete the activity', function () {
    $setup = soilTestSetup($this);
    $this->getJson($setup['url'])->assertOk();
    $this->getJson("{$setup['url']}/history")->assertOk();
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
    expect($setup['activity']->refresh()->status)->toBe('pending');

    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf()]])->json('data.report');
    $this->getJson("{$setup['url']}/reports/{$report['id']}")->assertOk();
    $this->travel(1)->days();
    $data = $this->patchJson("{$setup['url']}/reports/{$report['id']}/results", ['expected_updated_at' => $report['updated_at'],
        'results' => ['soil_ph' => ['reported_value' => '6.8']]])->assertOk()->json('data');

    expect($data['activity']['status'])->toBe('in_progress');
    expect(collect($data['activity']['smart_actions'])->keyBy('key')['soil_test']['used_at_label'])->toBe('25 Nov');
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);
});

test('a completed crop keeps its reports readable and every write is a 409', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf()]])->json('data.report');
    DB::table('farm_crop_cycles')->where('id', $setup['cycle_id'])->update(['status' => 'completed']);

    $data = $this->getJson($setup['url'])->assertOk()->json('data');
    expect($data['permissions'])->toBe(['can_add_report' => false, 'can_edit_results' => false,
        'read_only_reason' => 'This crop is no longer active. You can view its soil test reports but cannot change them.']);
    expect($data['displayed_report']['id'])->toBe($report['id']);
    expect($this->getJson("{$setup['url']}/reports/{$report['id']}")->assertOk()->json('data.can_edit_results'))->toBeFalse();
    $this->getJson("{$setup['url']}/history")->assertOk();

    soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf()]])->assertConflict()->assertJsonPath('errors.reload', ['read_only']);
    $this->patchJson("{$setup['url']}/reports/{$report['id']}/results", ['expected_updated_at' => $report['updated_at'],
        'results' => ['soil_ph' => ['reported_value' => '7']]])->assertConflict()->assertJsonPath('errors.reload', ['read_only']);
    $this->post("{$setup['url']}/reports/{$report['id']}/files", ['files' => [soilTestPdf()]], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])
        ->assertConflict();
    $this->assertDatabaseCount('soil_tests', 1);
});

test('history lists the farm\'s reports with filters and pages', function () {
    config()->set('soil_test.history_per_page', 2);
    $setup = soilTestSetup($this);
    $ids = [];
    foreach (['2026-11-01', '2026-11-05', '2026-11-09'] as $date) {
        $ids[] = soilTestCreate($this, $setup['url'], ['test_date' => $date, 'files' => [soilTestPdf()]])->json('data.report.id');
    }
    // A report saved without a crop (an old Add Crop report) counts as a farm report.
    DB::table('soil_tests')->where('id', $ids[0])->update(['farm_crop_cycle_id' => null, 'area_snapshot' => null]);

    $page = $this->getJson("{$setup['url']}/history")->assertOk()->assertJsonPath('message', 'Soil test history retrieved successfully.')
        ->assertJsonPath('pagination.total', 3)->assertJsonPath('pagination.last_page', 2)->json('data');
    expect(array_column($page, 'id'))->toBe([$ids[2], $ids[1]]);
    expect($page[0])->toMatchArray(['is_displayed' => true, 'files_count' => 1, 'results_count' => 0, 'crop_label' => $setup['crop']->load('translations')->translatedName()]);
    expect(array_column($this->getJson("{$setup['url']}/history?page=2")->json('data'), 'id'))->toBe([$ids[0]]);
    expect(array_column($this->getJson("{$setup['url']}/history?filter=farm")->json('data'), 'id'))->toBe([$ids[0]]);
    expect(array_column($this->getJson("{$setup['url']}/history?filter=crop")->json('data'), 'id'))->toBe([$ids[2], $ids[1]]);
    $this->getJson("{$setup['url']}/history?filter=nearby")->assertUnprocessable()->assertJsonValidationErrors('filter');
});

test('soil context returns the report this crop shows with its results as written; a file-only report has no values', function () {
    $setup = soilTestSetup($this);
    $cycle = FarmCropCycle::query()->findOrFail($setup['cycle_id']);
    $service = app(SoilContextService::class);
    expect($service->soilTestForCycle($cycle))->toBeNull();

    $fileOnly = soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf()]])->json('data.report.id');
    expect($service->soilTestForCycle($cycle))->toMatchArray(['soil_test_id' => $fileOnly, 'source' => 'current_crop', 'area_scope' => 'unknown',
        'applicability' => 'uncertain', 'test_date' => null, 'date_known' => false, 'completeness' => 'file_only', 'farmer_reported' => true, 'results' => []]);

    $this->travel(1)->minutes();
    $manual = soilTestCreate($this, $setup['url'], ['test_date' => '2026-11-20', 'results' => [
        'phosphorus' => ['reported_value' => '18', 'unit_code' => 'kg_ha', 'reporting_basis' => 'p2o5'],
    ]])->json('data.report.id');
    expect($service->soilTestForCycle($cycle))->toMatchArray(['soil_test_id' => $manual, 'date_known' => true, 'completeness' => 'has_results',
        'results' => ['phosphorus' => ['reported_value' => '18', 'numeric_value' => '18.000000', 'qualifier' => 'eq', 'unit_code' => 'kg_ha', 'reporting_basis' => 'p2o5']]]);
    // Reading the context writes nothing.
    $this->assertDatabaseCount('soil_tests', 2);
});

test('deleting a draft crop keeps its farm\'s soil test reports', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestPdf()]])->json('data.report.id');
    // Cancel, then delete the cancelled crop.
    $this->deleteJson("/api/account/farm-crops/{$setup['cycle_id']}")->assertOk();
    $this->deleteJson("/api/account/farm-crops/{$setup['cycle_id']}")->assertOk();

    $this->assertDatabaseMissing('farm_crop_cycles', ['id' => $setup['cycle_id']]);
    $test = SoilTest::query()->findOrFail($report);
    expect($test->farm_crop_cycle_id)->toBeNull();
    expect($test->area_snapshot['source_crop_cycle_id'])->toBe($setup['cycle_id']);
    Storage::disk('private')->assertExists($test->fileRefs()[0]['storage_key']);
});

test('legacy soil_tests rows move to the new schema with their values, units, files and review data', function () {
    $context = cropManagerContext();
    $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
    Storage::disk('private')->put('soil-reports/legacy.pdf', '%PDF-1.4 legacy');
    $id = DB::table('soil_tests')->insertGetId(['farm_id' => $context['farm']->id, 'test_date' => '2026-10-01', 'laboratory_name' => 'Old Lab',
        'sample_depth_cm' => '15.00', 'soil_ph' => '7.4000', 'nitrogen' => '210.0000', 'phosphorus' => '18.5000', 'zinc' => '0.6000',
        'measurement_units' => json_encode(['soil_ph' => 'pH', 'nitrogen' => 'kg/ha', 'phosphorus' => 'percent', 'zinc' => 'mg per kg']),
        'report_file' => 'soil-reports/legacy.pdf', 'verification_status' => 'pending',
        'created_at' => '2026-10-02 10:00:00.000000', 'updated_at' => '2026-10-02 10:00:00.000000']);

    $this->artisan('migrate')->assertSuccessful();

    $test = SoilTest::query()->findOrFail($id);
    expect($test->only(['area_scope', 'laboratory_name', 'sample_depth_to_cm']))->toBe(['area_scope' => 'unknown', 'laboratory_name' => 'Old Lab', 'sample_depth_to_cm' => '15.00']);
    expect($test->test_date->toDateString())->toBe('2026-10-01');
    expect($test->fileRefs()[0])->toMatchArray(['storage_key' => 'soil-reports/legacy.pdf', 'name' => 'legacy.pdf']);
    $rows = $test->results()->orderBy('id')->get(['parameter_code', 'reported_value', 'qualifier', 'unit_code'])->toArray();
    // The unit text the code cannot read stays unknown (NULL); it is never guessed.
    expect($rows)->toBe([
        ['parameter_code' => 'soil_ph', 'reported_value' => '7.4', 'qualifier' => 'eq', 'unit_code' => 'unitless'],
        ['parameter_code' => 'nitrogen', 'reported_value' => '210', 'qualifier' => 'eq', 'unit_code' => 'kg_ha'],
        ['parameter_code' => 'phosphorus', 'reported_value' => '18.5', 'qualifier' => 'eq', 'unit_code' => 'percent'],
        ['parameter_code' => 'zinc', 'reported_value' => '0.6', 'qualifier' => 'eq', 'unit_code' => null],
    ]);
});
