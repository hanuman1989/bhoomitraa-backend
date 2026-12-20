<?php

use App\Models\SoilTest;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mayaram\LaravelOcr\Facades\LaravelOcr;
use Tests\TestCase;

require_once __DIR__.'/../SoilTestFixtures.php';
require_once __DIR__.'/../SoilTestExtractionFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-19 06:00:00');
    Storage::fake('private');
    config()->set('soil_test.extraction.enabled', true);
    // Fake photos are tiny; the size limit has its own test.
    config()->set('soil_test.extraction.min_pixels', 0);
});

/** Saves a report with the given files and returns its detail from the save response. */
function soilTestExtractionReport(TestCase $test, array $setup, array $files): array
{
    return soilTestCreate($test, $setup['url'], ['files' => $files])->assertCreated()->json('data.report');
}

function soilTestRead(TestCase $test, array $setup, int $reportId): TestResponse
{
    return $test->postJson("{$setup['url']}/reports/$reportId/extraction");
}

test('the save response says whether the report can be read', function () {
    $setup = soilTestSetup($this);

    expect(soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')])['extraction'])
        ->toMatchArray(['available' => true, 'status' => 'not_requested', 'reason' => null, 'candidates' => [], 'attempt_id' => null]);
    expect(soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.webp')])['extraction'])
        ->toMatchArray(['available' => true, 'reason' => null]);
    expect(soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')])['extraction']['reason'])
        ->toBe('too_many_files');
    // A file saved with results is kept even when it cannot be read.
    $withResults = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf(3)], 'results' => ['soil_ph' => ['reported_value' => '7']]]);
    expect($withResults->assertCreated()->json('data.report.extraction.reason'))->toBe('too_many_pages');
    expect(soilTestExtractionReport($this, $setup, [soilTestRealPdf(2)])['extraction']['available'])->toBeTrue();

    config()->set('soil_test.extraction.enabled', false);
    expect(soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')])['extraction'])
        ->toMatchArray(['available' => false, 'reason' => 'disabled']);
});

test('reading returns and stores the candidates once, records no usage and keeps the report version', function () {
    $setup = soilTestSetup($this);
    $report = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => soilTestEnglishReportText()]);

    $data = soilTestRead($this, $setup, $report['id'])->assertOk()
        ->assertJsonPath('message', 'Values read from the report. Check them before saving.')->json('data');

    $extraction = $data['extraction'];
    expect($extraction)->toMatchArray(['available' => false, 'status' => 'review_required', 'reason' => 'already_read', 'error' => null]);
    expect(Str::isUuid($extraction['attempt_id']))->toBeTrue();
    expect(collect($extraction['candidates'])->pluck('reported_value', 'parameter_code')->all())->toMatchArray(['soil_ph' => '7.6', 'nitrogen' => '245']);
    expect($extraction['not_reported'])->toBe(['iron']);
    expect($extraction['metadata']['report_number'])->toBe('GL-2026-1189');
    expect($extraction['warnings'][0])->toBe(['code' => 'unit_unrecognized', 'parameter_code' => 'potassium',
        'message' => 'The unit could not be read. Choose the unit shown in the report.']);
    // Candidates are not results, and the farmer's version of the report is unchanged.
    expect($data['results'])->toBe([]);
    expect($data['updated_at'])->toBe($report['updated_at']);

    $test = SoilTest::query()->findOrFail($report['id']);
    expect($test->only(['extraction_status', 'extraction_error', 'extraction_attempts']))
        ->toBe(['extraction_status' => 'review_required', 'extraction_error' => null, 'extraction_attempts' => 1]);
    expect($test->extraction_result['file_id'])->toBe($report['files'][0]['id']);
    expect($test->extraction_model)->toStartWith('tesseract:');
    $this->assertDatabaseCount('soil_test_results', 0);
    // Nothing is stored for the action's "used" state.
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);

    // A second read returns the stored reading without OCR.
    $again = soilTestRead($this, $setup, $report['id'])->assertOk()
        ->assertJsonPath('message', 'This report was already read. Check the values before saving.')->json('data.extraction');
    expect($again['attempt_id'])->toBe($extraction['attempt_id']);

    // The report reopened later is prefilled from the same reading.
    expect($this->getJson("{$setup['url']}/reports/{$report['id']}")->assertOk()->json('data.extraction.attempt_id'))->toBe($extraction['attempt_id']);
});

test('a failed reading keeps the report, can be retried up to the limit and then is a 422', function () {
    config()->set('soil_test.extraction.max_retries', 1);
    $setup = soilTestSetup($this);
    $report = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->twice()->andReturn(['text' => '']);
    // Past the discard window, so the failed first reading keeps the report.
    $this->travel(31)->minutes();

    $failed = soilTestRead($this, $setup, $report['id'])->assertOk()
        ->assertJsonPath('message', 'We could not read the values from this report.')->json('data.extraction');
    expect($failed)->toMatchArray(['status' => 'failed', 'error' => 'unreadable', 'available' => true, 'candidates' => [],
        'error_message' => 'We could not read the values. Enter them from the report yourself.']);
    expect(SoilTest::query()->find($report['id']))->not->toBeNull();

    expect(soilTestRead($this, $setup, $report['id'])->assertOk()->json('data.extraction'))->toMatchArray(['status' => 'failed', 'available' => false,
        'reason' => 'retries_exhausted']);
    soilTestRead($this, $setup, $report['id'])->assertUnprocessable()
        ->assertJsonValidationErrors(['extraction' => 'This report could not be read. Enter the values yourself.']);
    expect(SoilTest::query()->findOrFail($report['id'])->extraction_attempts)->toBe(2);
});

test('a disabled, ineligible or busy report is not read', function () {
    $setup = soilTestSetup($this);
    $two = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]);
    $manual = soilTestCreate($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]])->json('data.report');
    $photo = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->never();

    soilTestRead($this, $setup, $two['id'])->assertUnprocessable()->assertJsonValidationErrors(['extraction' => 'Only a report with one photo or one PDF can be read.']);
    soilTestRead($this, $setup, $manual['id'])->assertUnprocessable()->assertJsonValidationErrors(['extraction' => 'This report has no file to read.']);

    $lock = Cache::lock("soil-test-extraction:{$photo['id']}", 120);
    $lock->get();
    soilTestRead($this, $setup, $photo['id'])->assertConflict()->assertJsonPath('errors.reload', ['extraction_busy']);
    $lock->release();

    config()->set('soil_test.extraction.enabled', false);
    soilTestRead($this, $setup, $photo['id'])->assertUnprocessable()->assertJsonValidationErrors('extraction');
    expect(SoilTest::query()->findOrFail($photo['id'])->extraction_status)->toBe('not_requested');
});

test('a photo below the minimum size is not read', function () {
    config()->set('soil_test.extraction.min_pixels', 3000000);
    $setup = soilTestSetup($this);
    LaravelOcr::shouldReceive('extract')->never();

    // Saved with a result, the small photo is kept but cannot be read.
    $small = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('card.jpg', 1600, 1128)],
        'results' => ['soil_ph' => ['reported_value' => '7']]])->assertCreated()->json('data.report');
    expect($small['extraction'])->toMatchArray(['available' => false, 'reason' => 'image_too_small',
        'reason_label' => 'The photo is too small to read. Take a closer, sharper photo of the report.']);
    soilTestRead($this, $setup, $small['id'])->assertUnprocessable()
        ->assertJsonValidationErrors(['extraction' => 'The photo is too small to read. Take a closer, sharper photo of the report.']);
    expect(SoilTest::query()->findOrFail($small['id'])->extraction_status)->toBe('not_requested');

    expect(soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.png', 2000, 1500)])['extraction'])
        ->toMatchArray(['available' => true, 'reason' => null]);
    // A PDF has no pixel size to check.
    expect(soilTestExtractionReport($this, $setup, [soilTestRealPdf()])['extraction']['available'])->toBeTrue();

    $this->withHeader('Accept-Language', 'hi');
    expect(soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('card.jpg', 100, 100)],
        'results' => ['soil_ph' => ['reported_value' => '7']]])->json('data.report.extraction.reason_label'))
        ->toBe('फ़ोटो पढ़ने के लिए बहुत छोटी है। रिपोर्ट की पास से और साफ़ फ़ोटो लें।');
});

test('an unclear photo fails as low_quality and keeps no candidates', function () {
    $setup = soilTestSetup($this);
    $report = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => soilTestUnitlessCardText()]);
    // Past the discard window, so the report stays (a fresh upload is deleted: SoilTestDiscardTest).
    $this->travel(31)->minutes();

    $extraction = soilTestRead($this, $setup, $report['id'])->assertOk()->json('data.extraction');

    expect($extraction)->toMatchArray(['status' => 'failed', 'error' => 'low_quality', 'candidates' => [], 'attempt_id' => null,
        'error_message' => 'The photo is not clear enough. Please fill in the values yourself.']);
    $test = SoilTest::query()->findOrFail($report['id']);
    expect($test->extraction_error)->toBe('low_quality');
    expect($test->extraction_result['candidates'])->toBe([]);
});

test('another farmer gets 404 and a read-only crop gets 409', function () {
    $setup = soilTestSetup($this);
    $report = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->never();

    DB::table('farm_crop_cycles')->where('id', $setup['cycle_id'])->update(['status' => 'completed']);
    soilTestRead($this, $setup, $report['id'])->assertConflict()->assertJsonPath('errors.reload', ['read_only']);

    $other = soilTestSetup($this);
    soilTestRead($this, $setup, $report['id'])->assertNotFound();
    soilTestRead($this, $other, $report['id'])->assertNotFound();
});

test('saving with the attempt confirms the reading: same validation, source per row, no candidates afterwards', function () {
    $setup = soilTestSetup($this);
    $report = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => soilTestHindiCardText()]);
    $read = soilTestRead($this, $setup, $report['id'])->assertOk()->json('data');
    $attemptId = $read['extraction']['attempt_id'];
    $patch = fn (array $body) => $this->patchJson("{$setup['url']}/reports/{$report['id']}/results",
        ['expected_updated_at' => $read['updated_at'], ...$body]);

    // The same validation as manual entry.
    $patch(['extraction_attempt_id' => $attemptId, 'results' => ['soil_ph' => ['reported_value' => '15']]])
        ->assertUnprocessable()->assertJsonValidationErrors('results.soil_ph.reported_value');
    $patch(['extraction_attempt_id' => 'not-a-uuid', 'results' => ['soil_ph' => ['reported_value' => '8.2']]])
        ->assertUnprocessable()->assertJsonValidationErrors('extraction_attempt_id');
    // Another attempt is stale.
    $patch(['extraction_attempt_id' => (string) Str::uuid(), 'results' => ['soil_ph' => ['reported_value' => '8.2']]])
        ->assertConflict()->assertJsonPath('errors.reload', ['stale_extraction']);

    $saved = $patch(['extraction_attempt_id' => $attemptId, 'results' => [
        'soil_ph' => ['reported_value' => '8.2'],
        'phosphorus' => ['reported_value' => '35.00', 'unit_code' => 'kg_ha', 'reporting_basis' => 'p2o5'],
        'zinc' => ['reported_value' => '0.55', 'unit_code' => 'ppm'],
        'boron' => ['reported_value' => '0.4', 'unit_code' => 'ppm'],
    ]])->assertOk()->json('data.report');

    expect($saved['extraction'])->toMatchArray(['status' => 'completed', 'attempt_id' => null, 'candidates' => [], 'metadata' => null]);
    $rows = DB::table('soil_test_results')->where('soil_test_id', $report['id'])->get()->keyBy('parameter_code');
    expect($rows->map->entry_source->sortKeys()->all())->toBe(['boron' => 'manual', 'phosphorus' => 'ocr_extracted', 'soil_ph' => 'ocr_extracted', 'zinc' => 'ocr_corrected']);
    expect($rows->every(fn (object $row): bool => $row->confirmed_at !== null))->toBeTrue();
    expect(json_decode($rows['zinc']->source_reference, true))->toMatchArray(['extraction_attempt_id' => $attemptId,
        'read' => ['reported_value' => '0.52', 'unit_code' => 'ppm', 'reporting_basis' => null, 'test_method' => null], 'page' => 1]);
    expect(json_decode($rows['boron']->source_reference, true))->toBe(['extraction_attempt_id' => $attemptId]);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);

    // The attempt cannot be used twice; a later save without it is manual and the reading stays confirmed.
    $patch(['expected_updated_at' => $saved['updated_at'], 'extraction_attempt_id' => $attemptId, 'results' => ['zinc' => ['reported_value' => '0.6']]])
        ->assertConflict()->assertJsonPath('errors.reload', ['stale_extraction']);
    $later = $patch(['expected_updated_at' => $saved['updated_at'], 'results' => ['zinc' => ['reported_value' => '0.6', 'unit_code' => 'ppm']]])
        ->assertOk()->json('data.report');
    expect($later['extraction']['status'])->toBe('completed');
    expect(DB::table('soil_test_results')->where('soil_test_id', $report['id'])->where('parameter_code', 'zinc')->value('entry_source'))->toBe('manual');
    expect($this->getJson("{$setup['url']}/reports/{$report['id']}")->json('data.extraction.candidates'))->toBe([]);
});

test('saving without the attempt behaves as manual entry and leaves the candidates waiting', function () {
    $setup = soilTestSetup($this);
    $report = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => soilTestHindiCardText()]);
    $read = soilTestRead($this, $setup, $report['id'])->json('data');

    $saved = $this->patchJson("{$setup['url']}/reports/{$report['id']}/results", ['expected_updated_at' => $read['updated_at'],
        'results' => ['soil_ph' => ['reported_value' => '8.2']]])->assertOk()->json('data.report');

    expect($saved['extraction']['status'])->toBe('review_required');
    expect(DB::table('soil_test_results')->where('soil_test_id', $report['id'])->sole())
        ->toMatchArray(['entry_source' => 'manual', 'source_reference' => null]);
});

test('adding a file clears unconfirmed candidates', function () {
    $setup = soilTestSetup($this);
    $report = soilTestExtractionReport($this, $setup, [UploadedFile::fake()->image('card.jpg')]);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => soilTestHindiCardText()]);
    soilTestRead($this, $setup, $report['id'])->assertOk();

    $saved = $this->post("{$setup['url']}/reports/{$report['id']}/files", ['files' => [UploadedFile::fake()->image('page-2.jpg')]],
        ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])->assertOk()->json('data.report');

    expect($saved['extraction'])->toMatchArray(['status' => 'not_requested', 'candidates' => [], 'attempt_id' => null,
        'available' => false, 'reason' => 'too_many_files']);
    expect($saved['extraction']['warnings'])->toBe([['code' => 'files_changed',
        'message' => 'The report files changed, so the values read earlier were removed.']]);
    expect(SoilTest::query()->findOrFail($report['id'])->extraction_attempts)->toBe(0);
});
