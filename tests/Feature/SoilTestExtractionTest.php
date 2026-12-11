<?php

use App\Jobs\ExtractSoilTestReportJob;
use App\Models\SoilTest;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use App\Services\SoilTest\Extraction\SoilTestOcrReader;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../SoilTestFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    config(['queue.default' => 'database']);
});

test('the deterministic parser preserves evidence and does not invent units', function () {
    $reader = app(SoilTestOcrReader::class);
    $parsed = $reader->parsePages([[
        'file_id' => 'report-file',
        'page' => 2,
        'text' => "SOIL TEST ANALYSIS\npH: 7.4\nAvailable Nitrogen: 210\nZinc: 0.8 ppm\nZinc: 1.0 ppm",
    ]]);
    $candidates = collect($parsed['candidates'])->keyBy('parameter_code');

    expect($parsed['error'])->toBeNull()
        ->and($candidates['soil_ph'])->toMatchArray([
            'reported_value' => '7.4',
            'unit_code' => 'unitless',
            'reading_status' => 'clear',
            'source' => ['file_id' => 'report-file', 'page' => 2, 'text' => 'pH: 7.4'],
        ])
        ->and($candidates['nitrogen'])->toMatchArray([
            'reported_value' => '210',
            'unit_code' => null,
            'reporting_basis' => 'available_n',
            'issues' => ['unit_missing'],
        ])
        ->and($candidates['zinc'])->toMatchArray([
            'reported_value' => '0.8',
            'unit_code' => 'ppm',
            'reading_status' => 'ambiguous',
            'issues' => ['conflicting_values'],
        ]);
});

test('eligible report upload queues OCR once and confirmation saves reviewed values', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('soil-report.png')]])
        ->assertCreated()->assertJsonPath('data.report.extraction.status', 'pending')->json('data.report');
    $started = $report['extraction'];
    expect($started['attempt_id'])->not->toBeNull();
    Queue::assertPushed(ExtractSoilTestReportJob::class, 1);

    $extractionUrl = "{$setup['url']}/reports/{$report['id']}/extraction";
    $this->postJson($extractionUrl)->assertAccepted()->assertJsonPath('data.attempt_id', $started['attempt_id']);
    Queue::assertPushed(ExtractSoilTestReportJob::class, 1);

    $reader = Mockery::mock(SoilTestOcrReader::class);
    $reader->shouldReceive('extract')->once()->andReturn([
        'status' => 'review_required',
        'error' => null,
        'text' => "SOIL TEST REPORT\npH: 7.4",
        'metadata' => [],
        'candidates' => [[
            'parameter_code' => 'soil_ph',
            'reported_value' => '7.4',
            'unit_code' => 'unitless',
            'reporting_basis' => null,
            'source' => ['file_id' => $report['files'][0]['id'], 'page' => 1, 'text' => 'pH: 7.4'],
        ]],
        'not_reported' => [],
        'warnings' => [],
    ]);
    (new ExtractSoilTestReportJob((int) $report['id'], $started['attempt_id']))
        ->handle(app(SoilTestExtractionService::class), $reader);

    $review = $this->getJson($extractionUrl)->assertOk()
        ->assertJsonPath('data.status', 'review_required')
        ->json('data');
    expect($review['text'])->toContain('pH: 7.4');
    $this->postJson("$extractionUrl/confirm", [
        'attempt_id' => $started['attempt_id'],
        'report_revision' => $review['report_revision'],
        'confirmed' => true,
        'results' => ['soil_ph' => ['reported_value' => '7.4', 'unit_code' => 'unitless']],
    ])->assertOk()->assertJsonPath('data.extraction.status', 'completed');

    $this->assertDatabaseHas('soil_tests', [
        'id' => $report['id'],
        'verification_status' => 'verified',
    ]);

    $saved = DB::table('soil_test_results')->where('soil_test_id', $report['id'])->where('parameter_code', 'soil_ph')->first();
    expect($saved->reported_value)->toBe('7.4')
        ->and($saved->entry_source)->toBe('tesseract_extracted')
        ->and($saved->confirmed_at)->not->toBeNull()
        ->and($saved->source_reference)->toContain('pH: 7.4');
});

test('upload remains successful when the queue cannot accept extraction work', function () {
    config(['queue.default' => 'sync']);
    $setup = soilTestSetup($this);

    $response = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('soil-report.png')]]);
    $response->assertCreated()->assertJsonPath('data.report.extraction.status', 'failed');
    expect(SoilTest::query()->firstOrFail()->extraction_status)->toBe('failed');
    $this->getJson("{$setup['url']}/reports/".SoilTest::query()->firstOrFail()->id.'/extraction')
        ->assertOk()->assertJsonPath('data.error', 'queue_unavailable');
});

test('stale queued attempts are dispatched once by the recovery command', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('soil-report.png')]])
        ->assertCreated()->json('data.report');
    $test = SoilTest::query()->findOrFail($report['id']);
    $result = $test->extraction_result;
    $result['queued_at'] = now()->subMinutes(6)->toISOString();
    $test->forceFill(['extraction_result' => $result])->save();
    Queue::assertPushed(ExtractSoilTestReportJob::class, 1);

    expect(app(SoilTestExtractionService::class)->recover())->toBe(1)
        ->and(app(SoilTestExtractionService::class)->recover())->toBe(0);
    Queue::assertPushed(ExtractSoilTestReportJob::class, 2);
    expect($test->fresh()->extraction_result['automatic_recoveries'])->toBe(1);
});

test('adding a file starts a fenced attempt without removing confirmed results', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('soil-report.png')]])
        ->assertCreated()->json('data.report');
    $oldAttemptId = $report['extraction']['attempt_id'];
    $test = SoilTest::query()->findOrFail($report['id']);
    SoilTestService::writeResult($test, 'zinc', [
        'reported_value' => '0.6',
        'unit_code' => 'ppm',
    ], ['entry_source' => 'manual', 'source_reference' => null, 'confirmed_at' => now()]);

    $updated = $this->post("{$setup['url']}/reports/{$report['id']}/files", [
        'files' => [UploadedFile::fake()->image('soil-report-page-2.png')],
    ], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->json('data.report');

    expect($updated['extraction']['status'])->toBe('pending')
        ->and($updated['extraction']['attempt_id'])->not->toBe($oldAttemptId)
        ->and(SoilTest::query()->findOrFail($report['id'])->results()->where('parameter_code', 'zinc')->value('reported_value'))->toBe('0.6')
        ->and(app(SoilTestExtractionService::class)->claim((int) $report['id'], $oldAttemptId))->toBeNull();
    Queue::assertPushed(ExtractSoilTestReportJob::class, 2);
});

test('a report changed during OCR is rejected without overwriting its manually entered results', function () {
    Queue::fake();
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('soil-report.png')]])
        ->assertCreated()->json('data.report');
    $extractionUrl = "{$setup['url']}/reports/{$report['id']}/extraction";
    $started = $this->postJson($extractionUrl)->assertAccepted()->json('data');
    $test = SoilTest::query()->findOrFail($report['id']);
    SoilTestService::writeResult($test, 'zinc', [
        'reported_value' => '0.6',
        'unit_code' => 'ppm',
    ], ['entry_source' => 'manual', 'source_reference' => null, 'confirmed_at' => now()]);

    $reader = Mockery::mock(SoilTestOcrReader::class);
    $reader->shouldReceive('extract')->once()->andReturn([
        'status' => 'review_required',
        'error' => null,
        'text' => 'SOIL TEST REPORT',
        'metadata' => [],
        'candidates' => [],
        'not_reported' => [],
        'warnings' => [],
    ]);
    (new ExtractSoilTestReportJob((int) $report['id'], $started['attempt_id']))
        ->handle(app(SoilTestExtractionService::class), $reader);

    $this->getJson($extractionUrl)->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error', 'stale_report');
    $result = DB::table('soil_test_results')->where('soil_test_id', $report['id'])->where('parameter_code', 'zinc')->first();
    expect($result->reported_value)->toBe('0.6')
        ->and($result->entry_source)->toBe('manual');
});
