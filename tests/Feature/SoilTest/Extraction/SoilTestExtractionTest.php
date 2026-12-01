<?php

use App\Jobs\SoilTest\ExtractSoilTestReportJob;
use App\Models\FarmCropCycle;
use App\Models\SoilTest;
use App\Models\SoilTestResult;
use App\Services\SoilAssessment\SoilContextService;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/../../../SoilTestFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    // Reading on, with the mock provider. Without Queue::fake() the job runs right after the upload commits.
    config(['soil_test_extraction.enabled' => true, 'soil_test_extraction.provider' => 'mock', 'soil_test_extraction.providers.mock.fixture' => 'success']);
});

/** Runs the reading job of a report's current attempt, as a queue worker would, with the given mock answer. */
function soilTestRunReading(int $id, string $fixture = 'success'): SoilTest
{
    config(['soil_test_extraction.providers.mock.fixture' => $fixture]);
    $attemptId = SoilTest::query()->findOrFail($id)->extraction_result['attempt_id'];
    app()->call([new ExtractSoilTestReportJob($id, $attemptId), 'handle']);

    return SoilTest::query()->findOrFail($id);
}

/** The reading state the dialog polls. */
function soilTestReading(TestCase $test, array $setup, int $id): array
{
    return $test->getJson("{$setup['url']}/reports/$id/extraction")->assertOk()->json('data');
}

/** Verify & Save with the attempt and revision of the reading, and the given changes. */
function soilTestConfirm(TestCase $test, array $setup, int $id, array $changes = []): TestResponse
{
    $reading = soilTestReading($test, $setup, $id);

    return $test->postJson("{$setup['url']}/reports/$id/extraction/confirm", [
        'attempt_id' => $reading['attempt_id'],
        'report_revision' => $reading['report_revision'],
        'confirmed' => true,
        'results' => ['soil_ph' => ['reported_value' => '8.40']],
        ...$changes,
    ]);
}

function soilTestAddPage(TestCase $test, array $setup, int $id, UploadedFile $file): TestResponse
{
    return $test->post("{$setup['url']}/reports/$id/files", ['files' => [$file]],
        ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()]);
}

test('an eligible upload is read automatically after it is saved, with no new request field', function () {
    Queue::fake();
    $setup = soilTestSetup($this);

    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf(2)]])->assertCreated()->json('data.report');

    expect($report['extraction'])->toMatchArray(['status' => 'pending', 'status_label' => 'Waiting to read', 'reason' => null,
        'reason_label' => null, 'can_start' => false]);
    Queue::assertPushed(ExtractSoilTestReportJob::class, 1);
    Queue::assertPushed(fn (ExtractSoilTestReportJob $job): bool => $job->soilTestId === $report['id']
        && $job->attemptId === $report['extraction']['attempt_id'] && $job->queue === 'soil-extraction');
    $stored = SoilTest::query()->findOrFail($report['id']);
    expect($stored->extraction_result)->toMatchArray(['schema_version' => 1, 'provider' => 'mock', 'model' => 'mock-fixture', 'manual_retries' => 0]);
    expect($stored->extraction_result['requested'])->toMatchArray(['trigger' => 'upload', 'notice_policy' => 'v1']);

    $data = $this->getJson($setup['url'])->assertOk()->json('data');
    expect($data['ocr'])->toBe(['enabled' => true, 'max_pages' => 2, 'max_images' => 2, 'max_file_size_mb' => 10,
        'supported_mime_types' => ['application/pdf', 'image/jpeg', 'image/png'],
        'notice' => 'We will read the values from your report automatically. You can check them before saving.']);
    expect($data['resumable_report_id'])->toBe($report['id']);
    expect($data['displayed_report']['extraction']['status'])->toBe('pending');
    expect($this->getJson($setup['url'], ['X-Locale' => 'hi'])->json('data.ocr.notice'))
        ->toBe('आपकी रिपोर्ट से मान अपने आप पढ़े जाएंगे। सहेजने से पहले आप उन्हें जांच सकेंगे।');
});

test('with reading off, or files it cannot read, the report is saved as today with the reason', function (Closure $request, string $reason, bool $enabled) {
    Queue::fake();
    config(['soil_test_extraction.enabled' => $enabled, 'soil_test_extraction.limits.max_file_size_mb' => 1]);
    $setup = soilTestSetup($this);

    $report = soilTestCreate($this, $setup['url'], $request())->assertCreated()->json('data.report');

    expect($report['extraction'])->toMatchArray(['status' => 'not_requested', 'reason' => $reason]);
    expect($report['extraction']['reason_label'])->toBeString()->not->toBeEmpty();
    Queue::assertNothingPushed();
    expect($this->getJson($setup['url'])->json('data.resumable_report_id'))->toBeNull();
})->with([
    'reading off' => [fn () => ['files' => [soilTestRealPdf()]], 'disabled', false],
    'a PDF of three pages' => [fn () => ['files' => [soilTestRealPdf(3)]], 'too_many_pages', true],
    'three photos' => [fn () => ['files' => [UploadedFile::fake()->image('1.jpg'), UploadedFile::fake()->image('2.jpg'), UploadedFile::fake()->image('3.jpg')]], 'too_many_images', true],
    'a photo over the reading size' => [fn () => ['files' => [UploadedFile::fake()->image('big.jpg')->size(2048)]], 'file_too_large', true],
    'a WebP photo' => [fn () => ['files' => [UploadedFile::fake()->image('page.webp')]], 'unsupported_file', true],
    'a PDF whose pages cannot be counted' => [fn () => ['files' => [soilTestPdf()]], 'unsupported_file', true],
    'values typed by hand' => [fn () => ['results' => ['soil_ph' => ['reported_value' => '7.2']]], 'manual_entry', true],
]);

test('the reading stores values for the farmer to check and never writes results', function () {
    $setup = soilTestSetup($this);

    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->assertCreated()->json('data.report');

    expect($report['extraction']['status'])->toBe('review_required');
    $reading = $this->getJson("{$setup['url']}/reports/{$report['id']}/extraction")->assertOk()
        ->assertJsonPath('message', 'Report reading status retrieved successfully.')->json('data');
    expect($reading)->toMatchArray(['soil_test_id' => $report['id'], 'status' => 'review_required', 'status_label' => 'Review the values',
        'attempts' => 1, 'candidate_count' => 6, 'not_reported' => ['nitrogen', 'boron'], 'warnings' => [], 'error' => null,
        'can_retry' => false, 'can_review' => true, 'can_enter_manually' => true]);
    // The reading never changes the report's revision.
    expect($reading['report_revision'])->toBe($report['updated_at']);
    expect($reading['metadata'])->toMatchArray(['test_date' => '2024-04-24', 'sample_collected_at' => '2024-02-01',
        'laboratory_name' => 'State Level Soil Testing Laboratory', 'report_number' => 'SHC/2024/0815']);

    $candidates = collect($reading['candidates'])->keyBy('parameter_code');
    expect($candidates->keys()->all())->toBe(['soil_ph', 'electrical_conductivity', 'organic_carbon', 'phosphorus', 'potassium', 'zinc']);
    expect($candidates['soil_ph'])->toEqual(['parameter_code' => 'soil_ph', 'reported_value' => '8.40', 'qualifier' => 'eq', 'unit_code' => 'unitless',
        'reporting_basis' => null, 'test_method' => null, 'reading_status' => 'clear', 'issues' => [],
        'source' => ['file_id' => $report['files'][0]['id'], 'page' => 1, 'text' => 'पीएच (pH) 8.40']]);
    expect($candidates['potassium']['unit_code'])->toBe('kg_ha');
    expect($candidates['organic_carbon']['unit_code'])->toBe('percent');
    expect($candidates['phosphorus']['reporting_basis'])->toBe('p');

    $this->assertDatabaseCount('soil_test_results', 0);
    // Only the upload recorded usage; reading and polling record nothing.
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);
});

test('doubtful values are marked to check, unclear ones stay blank and unsupported tests are left out', function () {
    config(['soil_test_extraction.providers.mock.fixture' => 'partial']);
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('card.jpg')]])->assertCreated()->json('data.report');

    $reading = soilTestReading($this, $setup, $report['id']);
    $candidates = collect($reading['candidates'])->keyBy('parameter_code');

    // Devanagari digits are read as digits.
    expect($candidates['soil_ph'])->toMatchArray(['reported_value' => '7.8', 'reading_status' => 'clear', 'issues' => []]);
    expect($candidates['nitrogen'])->toMatchArray(['reported_value' => '210', 'unit_code' => null, 'reading_status' => 'ambiguous',
        'issues' => [['code' => 'unit_unrecognized', 'message' => 'The unit was not recognised. Please choose it.']]]);
    expect($candidates['potassium'])->toMatchArray(['reported_value' => '180 - 220', 'reading_status' => 'ambiguous']);
    expect(array_column($candidates['potassium']['issues'], 'code'))->toBe(['range_like']);
    expect($candidates['sulphur'])->toMatchArray(['reported_value' => null, 'reading_status' => 'unreadable']);
    expect($candidates['sulphur']['source']['text'])->toBe('S 1?.5 ppm');
    expect($candidates->has('calcium'))->toBeFalse();
    expect($reading['warnings'])->toBe([
        ['code' => 'unknown_parameter', 'message' => 'A value for a test we do not support was left out.'],
        ['code' => 'multiple_samples_detected', 'message' => 'This report seems to have more than one sample. Check that the values belong to one sample.'],
    ]);
    expect($reading['metadata']['test_date'])->toBe('2024-04-24');
    expect($reading['not_reported'])->toBe(['boron', 'copper']);
});

test('different values for one test are never averaged; values out of range and future dates are flagged', function () {
    config(['soil_test_extraction.providers.mock.fixture' => 'conflict']);
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf(2)]])->assertCreated()->json('data.report');

    $reading = soilTestReading($this, $setup, $report['id']);
    $candidates = collect($reading['candidates'])->keyBy('parameter_code');

    expect($candidates['phosphorus'])->toMatchArray(['reported_value' => '35', 'reading_status' => 'ambiguous']);
    expect(array_column($candidates['phosphorus']['issues'], 'code'))->toBe(['conflicting_values']);
    expect(array_column($candidates['soil_ph']['issues'], 'code'))->toBe(['out_of_limits']);
    expect($reading['metadata'])->toMatchArray(['test_date' => null, 'laboratory_name' => 'Krishi Vigyan Kendra Soil Lab']);
    expect(array_column($reading['warnings'], 'code'))->toBe(['date_invalid']);
});

test('an unreadable report, a temporary error and a permanent error each keep the report saved', function () {
    config(['soil_test_extraction.providers.mock.fixture' => 'unreadable']);
    $setup = soilTestSetup($this);
    $unreadable = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->assertCreated()->json('data.report');

    expect(soilTestReading($this, $setup, $unreadable['id']))->toMatchArray(['status' => 'failed', 'candidates' => [], 'can_retry' => true,
        'error' => ['code' => 'unreadable', 'message' => 'The report is not clear enough to read.']]);

    Queue::fake();
    $busy = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    foreach ([1, 2] as $try) {
        $test = soilTestRunReading($busy['id'], 'transient');
        expect([$test->extraction_status, $test->extraction_attempts])->toBe(['pending', $try]);
    }
    $test = soilTestRunReading($busy['id'], 'transient');
    expect([$test->extraction_status, $test->extraction_error, $test->extraction_attempts])->toBe(['failed', 'provider_unavailable', 3]);

    $refused = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    expect(soilTestRunReading($refused['id'], 'permanent')->extraction_error)->toBe('bad_request');
    expect(soilTestReading($this, $setup, $refused['id'])['error'])->toBe(['code' => 'bad_request', 'message' => 'We could not read this report.']);
    $this->assertDatabaseCount('soil_tests', 3);
    $this->assertDatabaseCount('soil_test_results', 0);
});

test('polling is for the owner only, shows values only while they wait for review, and never starts work', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');

    $reading = soilTestReading($this, $setup, $report['id']);
    expect($reading)->toMatchArray(['status' => 'pending', 'candidates' => [], 'candidate_count' => 0, 'metadata' => null, 'can_review' => false]);
    soilTestReading($this, $setup, $report['id']);
    Queue::assertPushed(ExtractSoilTestReportJob::class, 1);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);

    // Another farmer, with their own activity or with this one.
    $other = soilTestSetup($this);
    $this->getJson("{$setup['url']}/reports/{$report['id']}/extraction")->assertNotFound();
    $this->getJson("{$other['url']}/reports/{$report['id']}/extraction")->assertNotFound();
});

test('opening the dialog resumes the newest report of the crop while its reading is open, and never starts one', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $resumable = fn (): ?int => $this->getJson($setup['url'])->assertOk()->json('data.resumable_report_id');
    expect($resumable())->toBeNull();

    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    expect($resumable())->toBe($report['id']);
    soilTestRunReading($report['id']);
    expect($resumable())->toBe($report['id']);
    Queue::assertPushed(ExtractSoilTestReportJob::class, 1);

    $failed = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    soilTestRunReading($failed['id'], 'unreadable');
    expect($resumable())->toBe($failed['id']);

    // A newer report without an open reading ends the resume.
    soilTestCreate($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7.1']]])->assertCreated();
    expect($resumable())->toBeNull();
});

test('verify and save writes the checked values with their source and marks them checked by the farmer', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    $attemptId = $report['extraction']['attempt_id'];
    $this->travel(1)->days();
    $changes = [
        'metadata' => ['test_date' => '2024-04-24', 'laboratory_name' => 'District Soil Lab', 'report_number' => null],
        'results' => [
            'soil_ph' => ['reported_value' => '8.40'],
            'phosphorus' => ['reported_value' => '35.00', 'unit_code' => 'kg_ha', 'reporting_basis' => 'p'],
            'potassium' => ['reported_value' => '285', 'unit_code' => 'kg_ha'],
            'nitrogen' => ['reported_value' => '150', 'unit_code' => 'kg_ha'],
        ],
    ];

    $data = soilTestConfirm($this, $setup, $report['id'], $changes)->assertOk()->assertJsonPath('message', 'Soil test results saved.')->json('data');

    expect($data['activity'])->toMatchArray(['status' => 'in_progress', 'tools_remaining' => 0]);
    expect(collect($data['activity']['smart_actions'])->keyBy('key')['soil_test']['used_at_label'])->toBe('25 Nov');
    // Details are saved only as sent: the blank report number stays blank.
    expect($data['report'])->toMatchArray(['test_date' => '2024-04-24', 'laboratory_name' => 'District Soil Lab', 'report_number' => null,
        'results_count' => 4, 'confirmation_status' => 'farmer_confirmed', 'confirmation_label' => 'Checked by you']);
    expect($data['report']['extraction']['status'])->toBe('completed');
    expect($data['soil_test']['resumable_report_id'])->toBeNull();

    $rows = SoilTestResult::query()->where('soil_test_id', $report['id'])->get()->keyBy('parameter_code');
    expect($rows['soil_ph']->only(['reported_value', 'unit_code', 'entry_source']))->toBe(['reported_value' => '8.40', 'unit_code' => 'unitless', 'entry_source' => 'ai_extracted']);
    expect($rows['soil_ph']->source_reference)->toBe(['attempt_id' => $attemptId, 'file_id' => $report['files'][0]['id'], 'page' => 1, 'evidence' => 'पीएच (pH) 8.40']);
    expect($rows['phosphorus']->entry_source)->toBe('ai_extracted');
    expect($rows['potassium']->entry_source)->toBe('ai_corrected');
    expect($rows['nitrogen']->only(['entry_source', 'source_reference']))->toBe(['entry_source' => 'manual', 'source_reference' => null]);
    expect($rows->every(fn (SoilTestResult $row): bool => $row->confirmed_at !== null))->toBeTrue();
    // Read values that were not confirmed are not saved.
    expect($rows->has('zinc'))->toBeFalse();

    // Farmer-confirmed is not an admin or lab review.
    $stored = SoilTest::query()->findOrFail($report['id']);
    expect($stored->only(['verification_status', 'reviewed_by']))->toBe(['verification_status' => 'pending', 'reviewed_by' => null]);
    expect($stored->extraction_result['confirmation'])->toMatchArray(['kind' => 'farmer', 'attempt_id' => $attemptId,
        'accepted_codes' => ['soil_ph', 'phosphorus', 'potassium', 'nitrogen']]);

    // The same confirmation again changes nothing and records nothing.
    $usedAt = DB::table('farm_crop_activity_smart_actions')->value('used_at');
    $this->travel(1)->days();
    $this->postJson("{$setup['url']}/reports/{$report['id']}/extraction/confirm", ['attempt_id' => $attemptId,
        'report_revision' => $report['updated_at'], 'confirmed' => true, ...$changes])->assertOk();
    $this->assertDatabaseCount('soil_test_results', 4);
    expect(DB::table('farm_crop_activity_smart_actions')->value('used_at'))->toBe($usedAt);
});

test('verify and save checks values like manual entry and refuses stale or wrong requests', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');

    soilTestConfirm($this, $setup, $report['id'], ['results' => ['soil_ph' => ['reported_value' => 'abc']]])
        ->assertUnprocessable()->assertJsonValidationErrors('results.soil_ph.reported_value');
    soilTestConfirm($this, $setup, $report['id'], ['results' => ['zinc' => ['reported_value' => '0.6', 'unit_code' => 'kg_ha']]])
        ->assertUnprocessable()->assertJsonValidationErrors('results.zinc.unit_code');
    soilTestConfirm($this, $setup, $report['id'], ['results' => []])->assertUnprocessable()->assertJsonValidationErrors('results');
    soilTestConfirm($this, $setup, $report['id'], ['confirmed' => false])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    soilTestConfirm($this, $setup, $report['id'], ['metadata' => ['test_date' => '2024-04-24', 'sample_collected_at' => '2024-05-01']])
        ->assertUnprocessable()->assertJsonValidationErrors('metadata.sample_collected_at');
    soilTestConfirm($this, $setup, $report['id'], ['attempt_id' => (string) Str::uuid()])
        ->assertConflict()->assertJsonPath('errors.reload', ['stale_attempt'])->assertJsonPath('message', 'These values are no longer current. Reload to see the latest.');
    soilTestConfirm($this, $setup, $report['id'], ['report_revision' => '2026-01-01T00:00:00.000000Z'])
        ->assertConflict()->assertJsonPath('errors.reload', ['stale_revision']);
    $this->assertDatabaseCount('soil_test_results', 0);

    // Values typed by hand close the reading: its values can no longer be saved.
    $this->patchJson("{$setup['url']}/reports/{$report['id']}/results", ['expected_updated_at' => $report['updated_at'],
        'results' => ['soil_ph' => ['reported_value' => '8.1']]])->assertOk();
    $this->postJson("{$setup['url']}/reports/{$report['id']}/extraction/confirm", ['attempt_id' => $report['extraction']['attempt_id'],
        'report_revision' => SoilTestService::version(SoilTest::query()->findOrFail($report['id'])), 'confirmed' => true, 'results' => ['soil_ph' => ['reported_value' => '8.40']]])
        ->assertConflict()->assertJsonPath('errors.reload', ['wrong_state']);
});

test('typing results ends an open reading, and changing confirmed values removes "checked by you"', function () {
    $setup = soilTestSetup($this);
    $open = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');

    $data = $this->patchJson("{$setup['url']}/reports/{$open['id']}/results", ['expected_updated_at' => $open['updated_at'],
        'results' => ['soil_ph' => ['reported_value' => '8.1']]])->assertOk()->json('data');

    expect($data['report']['extraction'])->toMatchArray(['status' => 'not_requested', 'reason' => 'manual_entry']);
    expect($data['soil_test']['resumable_report_id'])->toBeNull();
    expect(SoilTestResult::query()->where('soil_test_id', $open['id'])->first()->only(['entry_source', 'confirmed_at']))
        ->toBe(['entry_source' => 'manual', 'confirmed_at' => null]);

    $confirmed = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    $saved = soilTestConfirm($this, $setup, $confirmed['id'])->assertOk()->json('data.report');
    $data = $this->patchJson("{$setup['url']}/reports/{$confirmed['id']}/results", ['expected_updated_at' => $saved['updated_at'],
        'results' => ['soil_ph' => ['reported_value' => '8.2']]])->assertOk()->json('data');

    expect($data['report'])->toMatchArray(['confirmation_status' => null, 'confirmation_label' => null]);
    expect($data['report']['extraction']['status'])->toBe('completed');
    $result = SoilTest::query()->findOrFail($confirmed['id'])->extraction_result;
    expect($result['confirmation'])->toBeNull()->and($result['previous_confirmations'])->toHaveCount(1);
});

test('pages added while a reading is open read the whole report again; a finished reading is left alone', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $first = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('page-1.jpg')]])->json('data.report');

    $second = soilTestAddPage($this, $setup, $first['id'], UploadedFile::fake()->image('page-2.jpg'))->assertOk()->json('data.report');

    expect($second['extraction']['status'])->toBe('pending');
    expect($second['extraction']['attempt_id'])->not->toBe($first['extraction']['attempt_id']);
    expect(SoilTest::query()->findOrFail($first['id'])->extraction_result['requested']['trigger'])->toBe('files_added');
    Queue::assertPushed(ExtractSoilTestReportJob::class, 2);
    // The first job finds its attempt replaced and does nothing.
    app()->call([new ExtractSoilTestReportJob($first['id'], $first['extraction']['attempt_id']), 'handle']);
    expect(SoilTest::query()->findOrFail($first['id'])->only(['extraction_status', 'extraction_attempts']))
        ->toBe(['extraction_status' => 'pending', 'extraction_attempts' => 0]);

    $third = soilTestAddPage($this, $setup, $first['id'], UploadedFile::fake()->image('page-3.jpg'))->assertOk()->json('data.report');
    expect($third['extraction'])->toMatchArray(['status' => 'not_requested', 'reason' => 'too_many_images']);
    Queue::assertPushed(ExtractSoilTestReportJob::class, 2);

    $finished = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    soilTestRunReading($finished['id']);
    soilTestConfirm($this, $setup, $finished['id'])->assertOk();
    $added = soilTestAddPage($this, $setup, $finished['id'], UploadedFile::fake()->image('extra.jpg'))->assertOk()->json('data.report');
    expect($added['extraction']['status'])->toBe('completed');
    expect($added['confirmation_label'])->toBe('Checked by you');
    Queue::assertPushed(ExtractSoilTestReportJob::class, 3);
});

test('the farmer can read a report saved while reading was off, and try again a limited number of times', function () {
    Queue::fake();
    config(['soil_test_extraction.enabled' => false]);
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    $start = "{$setup['url']}/reports/{$report['id']}/extraction";
    expect($report['extraction'])->toMatchArray(['reason' => 'disabled', 'can_start' => false]);
    $this->postJson($start)->assertUnprocessable()->assertJsonPath('errors.extraction.0', 'Reading reports is turned off. Please enter the values yourself.');

    config(['soil_test_extraction.enabled' => true]);
    expect($this->getJson($setup['url'])->json('data.displayed_report.extraction.can_start'))->toBeTrue();
    $started = $this->postJson($start)->assertStatus(202)->assertJsonPath('message', 'Reading your report.')->json('data');
    expect($started)->toMatchArray(['soil_test_id' => $report['id'], 'status' => 'pending']);
    expect(SoilTest::query()->findOrFail($report['id'])->extraction_result['requested']['trigger'])->toBe('start');
    // Asking again while it reads starts nothing new.
    $this->postJson($start)->assertStatus(202)->assertJsonPath('data.attempt_id', $started['attempt_id']);
    Queue::assertPushed(ExtractSoilTestReportJob::class, 1);
    // Starting records no usage: only the upload did.
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);

    foreach ([1, 2] as $retry) {
        soilTestRunReading($report['id'], 'permanent');
        expect(soilTestReading($this, $setup, $report['id'])['can_retry'])->toBeTrue();
        $this->postJson($start)->assertStatus(202);
        expect(SoilTest::query()->findOrFail($report['id'])->extraction_result)->toMatchArray(['manual_retries' => $retry]);
    }
    soilTestRunReading($report['id'], 'permanent');
    expect(soilTestReading($this, $setup, $report['id'])['can_retry'])->toBeFalse();
    $this->postJson($start)->assertUnprocessable()
        ->assertJsonPath('errors.extraction.0', 'This report cannot be read again. Please enter the values yourself.');

    // A report without files, or with values already confirmed, cannot be read. (A minute later: starting is rate limited.)
    $this->travel(1)->minutes();
    $typed = soilTestCreate($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]])->json('data.report');
    $this->postJson("{$setup['url']}/reports/{$typed['id']}/extraction")->assertUnprocessable()
        ->assertJsonPath('errors.extraction.0', 'This report has no file to read.');
    $done = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    soilTestRunReading($done['id']);
    soilTestConfirm($this, $setup, $done['id'])->assertOk();
    $this->postJson("{$setup['url']}/reports/{$done['id']}/extraction")->assertUnprocessable()
        ->assertJsonPath('errors.extraction.0', 'The values of this report are already saved.');
});

test('a crop that is no longer active shows its reading but cannot start or confirm one', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    $reading = soilTestReading($this, $setup, $report['id']);
    DB::table('farm_crop_cycles')->where('id', $setup['cycle_id'])->update(['status' => 'completed']);

    expect(soilTestReading($this, $setup, $report['id']))->toMatchArray(['status' => 'review_required', 'can_review' => false,
        'can_retry' => false, 'can_enter_manually' => false]);
    $this->postJson("{$setup['url']}/reports/{$report['id']}/extraction")->assertConflict()->assertJsonPath('errors.reload', ['read_only']);
    $this->postJson("{$setup['url']}/reports/{$report['id']}/extraction/confirm", ['attempt_id' => $reading['attempt_id'],
        'report_revision' => $reading['report_revision'], 'confirmed' => true, 'results' => ['soil_ph' => ['reported_value' => '8.40']]])
        ->assertConflict()->assertJsonPath('errors.reload', ['read_only']);
    $this->assertDatabaseCount('soil_test_results', 0);
});

test('no provider name, model or key reaches the farmer, whichever provider is set', function () {
    config(['soil_test_extraction.providers.mock.model' => 'secret-model-x']);
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]]);
    $responses = [$report->getContent(), $this->getJson($setup['url'])->getContent(),
        $this->getJson("{$setup['url']}/reports/{$report->json('data.report.id')}/extraction")->getContent(),
        soilTestConfirm($this, $setup, $report->json('data.report.id'))->getContent()];

    Queue::fake();
    config(['soil_test_extraction.provider' => 'gemini', 'soil_test_extraction.providers.gemini.api_key' => 'secret-key-123']);
    $pending = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]]);
    $responses[] = $pending->getContent();
    $responses[] = $this->getJson("{$setup['url']}/reports/{$pending->json('data.report.id')}/extraction")->getContent();

    foreach ($responses as $body) {
        expect($body)->not->toContain('mock')->not->toContain('secret-model-x')->not->toContain('gemini')->not->toContain('secret-key-123');
    }
    expect(SoilTest::query()->findOrFail($pending->json('data.report.id'))->extraction_result['provider'])->toBe('gemini');
});

test('soil context uses saved results only, never values waiting for review', function () {
    $setup = soilTestSetup($this);
    soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->assertCreated();

    $soil = app(SoilContextService::class)->soilTestForCycle(FarmCropCycle::query()->findOrFail($setup['cycle_id']));

    expect($soil)->toMatchArray(['completeness' => 'file_only', 'results' => []]);
});

test('recovery dispatches readings left waiting and returns readings whose worker stopped', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf()]])->json('data.report');
    $attemptId = $report['extraction']['attempt_id'];

    $this->travel(11)->minutes();
    $this->artisan('soil-test:recover-extractions')->assertSuccessful();
    Queue::assertPushed(ExtractSoilTestReportJob::class, 2);

    $extractions = app(SoilTestExtractionService::class);
    foreach ([1, 2] as $try) {
        $extractions->claim($report['id'], $attemptId);
        $this->travel(6)->minutes();
        $this->artisan('soil-test:recover-extractions')->assertSuccessful();
        expect(SoilTest::query()->findOrFail($report['id'])->only(['extraction_status', 'extraction_attempts']))
            ->toBe(['extraction_status' => 'pending', 'extraction_attempts' => $try]);
    }
    $extractions->claim($report['id'], $attemptId);
    $this->travel(6)->minutes();
    $this->artisan('soil-test:recover-extractions')->assertSuccessful();
    expect(SoilTest::query()->findOrFail($report['id'])->only(['extraction_status', 'extraction_error']))
        ->toBe(['extraction_status' => 'failed', 'extraction_error' => 'timeout']);
});
