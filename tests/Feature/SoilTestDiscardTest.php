<?php

use App\Models\FarmCropActivity;
use App\Models\SoilTest;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mayaram\LaravelOcr\Exceptions\OCRException;
use Mayaram\LaravelOcr\Facades\LaravelOcr;
use Tests\TestCase;

require_once __DIR__.'/../SoilTestFixtures.php';
require_once __DIR__.'/../SoilTestExtractionFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; the soil test activity is due.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    config()->set('soil_test.extraction.enabled', true);
    // Fake photos are tiny; the size limit has its own test.
    config()->set('soil_test.extraction.min_pixels', 0);
});

/** Saves a file-only report and returns it from the save response. */
function discardableUpload(TestCase $test, array $setup, ?UploadedFile $file = null): array
{
    return soilTestCreate($test, $setup['url'], ['files' => [$file ?? UploadedFile::fake()->image('photo.jpg')]])->assertCreated()->json('data.report');
}

function discardRead(TestCase $test, array $setup, int $reportId): TestResponse
{
    return $test->postJson("{$setup['url']}/reports/$reportId/extraction");
}

test('a random photo is deleted on its first reading: 422, file gone, activity back to pending', function () {
    $setup = soilTestSetup($this);
    $report = discardableUpload($this, $setup);
    expect($setup['activity']->refresh()->status)->toBe('in_progress');
    $storageKey = SoilTest::query()->findOrFail($report['id'])->fileRefs()[0]['storage_key'];
    Storage::disk('private')->assertExists($storageKey);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => '']);

    $response = discardRead($this, $setup, $report['id'])->assertUnprocessable()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'This file does not look like a clear soil test report, so it was not saved.')
        ->assertJsonPath('errors', ['extraction' => ['unreadable']])
        ->assertJsonPath('pagination', null);

    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message', 'errors']);
    $data = $response->json('data');
    expect($data['deleted'])->toBeTrue();
    expect($data['activity'])->toMatchArray(['id' => $setup['activity']->id, 'status' => 'pending']);
    expect($data['soil_test'])->toMatchArray(['has_reports' => false, 'displayed_report' => null]);
    expect($data['history'])->toBe(['items' => [], 'pagination' => ['total' => 0]]);

    expect(SoilTest::query()->find($report['id']))->toBeNull();
    Storage::disk('private')->assertMissing($storageKey);
    expect($setup['activity']->refresh()->only(['status', 'started_at']))->toBe(['status' => 'pending', 'started_at' => null]);
});

test('a reading that is not a clear report deletes the upload', function (string $text, string $error) {
    $setup = soilTestSetup($this);
    $report = discardableUpload($this, $setup);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => $text]);

    discardRead($this, $setup, $report['id'])->assertUnprocessable()->assertJsonPath('errors.extraction', [$error])
        ->assertJsonPath('data.deleted', true);

    expect(SoilTest::query()->count())->toBe(0);
})->with([
    'low quality' => [fn (): string => soilTestUnitlessCardText(), 'low_quality'],
    'no values' => ['Thank you for visiting our shop. Open 9 to 5.', 'no_values_found'],
]);

test('a technical failure keeps the report and the activity status', function (Throwable $exception, string $error) {
    $setup = soilTestSetup($this);
    $report = discardableUpload($this, $setup);
    LaravelOcr::shouldReceive('extract')->once()->andThrow($exception);

    discardRead($this, $setup, $report['id'])->assertOk()->assertJsonPath('data.extraction.error', $error);

    expect(SoilTest::query()->findOrFail($report['id'])->extraction_status)->toBe('failed');
    expect($setup['activity']->refresh()->status)->toBe('in_progress');
})->with([
    'ocr unavailable' => [fn (): OCRException => new OCRException('Tesseract extraction failed: Error! The command "tesseract" was not found.'), 'ocr_unavailable'],
    'timeout' => [fn (): OCRException => new OCRException('Tesseract extraction failed: The process timed out.'), 'timeout'],
]);

test('a report with results is never deleted', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('photo.jpg')],
        'results' => ['soil_ph' => ['reported_value' => '7.2']]])->assertCreated()->json('data.report');
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => '']);

    discardRead($this, $setup, $report['id'])->assertOk()->assertJsonPath('data.extraction.error', 'unreadable');

    expect(SoilTest::query()->findOrFail($report['id'])->results()->count())->toBe(1);
});

test('a report saved before the discard window, or already read once, is kept', function () {
    $setup = soilTestSetup($this);
    $old = discardableUpload($this, $setup);
    $this->travel(31)->minutes();
    $fresh = discardableUpload($this, $setup);
    SoilTest::query()->whereKey($fresh['id'])->update(['extraction_attempts' => 1]);
    LaravelOcr::shouldReceive('extract')->twice()->andReturn(['text' => '']);

    discardRead($this, $setup, $old['id'])->assertOk()->assertJsonPath('data.extraction.error', 'unreadable');
    discardRead($this, $setup, $fresh['id'])->assertOk()->assertJsonPath('data.extraction.error', 'unreadable');

    expect(SoilTest::query()->count())->toBe(2);
});

test('a status the farmer set another way stays when the upload is deleted', function () {
    $setup = soilTestSetup($this);
    $activity = $setup['activity'];

    // Already started before this save: the save starts nothing, so nothing is undone.
    $this->postJson("/api/account/crop-activities/{$activity->id}/notes", ['note' => 'Sample taken.', 'note_date' => '2026-11-24'])->assertCreated();
    $startedAt = $activity->refresh()->started_at;
    $this->travel(5)->minutes();
    $report = discardableUpload($this, $setup);
    LaravelOcr::shouldReceive('extract')->twice()->andReturn(['text' => '']);
    discardRead($this, $setup, $report['id'])->assertUnprocessable();
    expect($activity->refresh()->only(['status', 'started_at']))->toEqual(['status' => 'in_progress', 'started_at' => $startedAt]);

    // Completed by the farmer after the save: it stays completed.
    $other = soilTestSetup($this);
    $report = discardableUpload($this, $other);
    FarmCropActivity::query()->whereKey($other['activity']->id)->update(['status' => 'completed', 'completed_at' => now()]);
    discardRead($this, $other, $report['id'])->assertUnprocessable()->assertJsonPath('data.activity.status', 'completed');
    expect($other['activity']->refresh()->status)->toBe('completed');
});

test('the deleted-upload message is translated', function () {
    $setup = soilTestSetup($this);
    $report = discardableUpload($this, $setup);
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => '']);

    $this->withHeader('Accept-Language', 'hi');
    discardRead($this, $setup, $report['id'])->assertUnprocessable()
        ->assertJsonPath('message', 'यह फ़ाइल साफ़ मिट्टी जांच रिपोर्ट नहीं लगती, इसलिए इसे सहेजा नहीं गया।');
});

test('a single file-only upload that cannot be read is refused at save and nothing is stored', function () {
    config()->set('soil_test.extraction.min_pixels', 3000000);
    $setup = soilTestSetup($this);

    soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('photo.jpg', 1600, 1128)]])->assertUnprocessable()
        ->assertJsonValidationErrors(['files' => 'The photo is too small to read. Take a closer, sharper photo of the report.']);
    soilTestCreate($this, $setup['url'], ['files' => [soilTestRealPdf(3)]])->assertUnprocessable()
        ->assertJsonValidationErrors(['files' => 'Only a PDF of up to 2 pages can be read.']);
    $this->withHeader('Accept-Language', 'hi');
    soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('photo.jpg', 100, 100)]])->assertUnprocessable()
        ->assertJsonValidationErrors(['files' => 'फ़ोटो पढ़ने के लिए बहुत छोटी है। रिपोर्ट की पास से और साफ़ फ़ोटो लें।']);

    expect(SoilTest::query()->count())->toBe(0);
    expect(Storage::disk('private')->allFiles())->toBe([]);
    expect($setup['activity']->refresh()->status)->toBe('pending');

    // Several files, or a file with results, save as before.
    soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('a.jpg', 100, 100), UploadedFile::fake()->image('b.jpg', 100, 100)]])->assertCreated();
    soilTestCreate($this, $setup['url'], ['files' => [UploadedFile::fake()->image('a.jpg', 100, 100)],
        'results' => ['soil_ph' => ['reported_value' => '7']]])->assertCreated();
});

test('with reading off, uploads save and stay as before', function () {
    config()->set(['soil_test.extraction.enabled' => false, 'soil_test.extraction.min_pixels' => 3000000]);
    $setup = soilTestSetup($this);
    LaravelOcr::shouldReceive('extract')->never();

    $report = discardableUpload($this, $setup, UploadedFile::fake()->image('photo.jpg', 100, 100));

    expect($report['extraction'])->toMatchArray(['available' => false, 'reason' => 'disabled']);
    discardRead($this, $setup, $report['id'])->assertUnprocessable()->assertJsonValidationErrors('extraction');
    expect(SoilTest::query()->find($report['id']))->not->toBeNull();
    expect($setup['activity']->refresh()->status)->toBe('in_progress');
});

test('a WebP photo is read through the endpoint', function () {
    $setup = soilTestSetup($this);
    $report = discardableUpload($this, $setup, UploadedFile::fake()->image('photo.webp'));
    LaravelOcr::shouldReceive('extract')->once()->andReturn(['text' => soilTestEnglishReportText()]);

    discardRead($this, $setup, $report['id'])->assertOk()->assertJsonPath('data.extraction.status', 'review_required');
});
