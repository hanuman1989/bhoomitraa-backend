<?php

use App\Models\FarmCropCycle;
use App\Models\SoilTest;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/../SoilTestFixtures.php';
require_once __DIR__.'/../SoilReportFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
});

/** Saves a report through the API and returns it in full (`report` of the save response). */
function deletableReport(TestCase $test, string $url, array $data): array
{
    return soilTestCreate($test, $url, $data)->assertCreated()->json('data.report');
}

/** Deletes a report with its current version, unless `expected_updated_at` is given. */
function soilTestDelete(TestCase $test, string $url, array $report, array $body = []): TestResponse
{
    return $test->deleteJson("$url/reports/{$report['id']}", [...['expected_updated_at' => $report['updated_at']], ...$body]);
}

/** A whole-farm report: one sample for the unmapped farm, shown by every crop without its own report. */
function farmLevelReport(int $id): void
{
    $test = SoilTest::query()->findOrFail($id);
    $test->forceFill(['area_scope' => 'farm', 'area_snapshot' => [...$test->area_snapshot, 'boundary_hash' => null, 'boundary' => null]])->save();
}

function soilTestCropStatus(int $cycleId, string $status): void
{
    FarmCropCycle::query()->whereKey($cycleId)->update(['status' => $status]);
}

/** @return array<int, array<string, mixed>> the history items of a crop, keyed by report id */
function soilTestHistoryItems(TestCase $test, string $url): array
{
    return collect($test->getJson("$url/history")->assertOk()->json('data'))->keyBy('id')->all();
}

test('deleting removes the report, its results, reading and files, and returns the dialog, history and activity', function () {
    $setup = soilTestSetup($this);
    $older = deletableReport($this, $setup['url'], ['test_date' => '2026-10-01', 'results' => ['soil_ph' => ['reported_value' => '7.1']]]);
    $newer = deletableReport($this, $setup['url'], ['test_date' => '2026-11-10', 'files' => [soilTestPdf()],
        'results' => ['soil_ph' => ['reported_value' => '7.8'], 'nitrogen' => ['reported_value' => '210', 'unit_code' => 'kg_ha']]]);
    $stored = SoilTest::query()->findOrFail($newer['id']);
    $stored->forceFill(['extraction_status' => 'review_required', 'extraction_result' => ['attempt_id' => 'a', 'candidates' => []]])->save();
    $key = $stored->fileRefs()[0]['storage_key'];
    expect($this->getJson($setup['url'])->json('data.displayed_report.id'))->toBe($newer['id']);

    $data = soilTestDelete($this, $setup['url'], ['id' => $newer['id'], 'updated_at' => SoilTestService::version($stored)])->assertOk()
        ->assertJsonPath('message', 'Soil test report deleted.')->assertJsonPath('pagination', null)->json('data');

    $this->assertDatabaseMissing('soil_tests', ['id' => $newer['id']]);
    $this->assertDatabaseMissing('soil_test_results', ['soil_test_id' => $newer['id']]);
    $this->assertDatabaseCount('soil_test_results', 1);
    Storage::disk('private')->assertMissing($key);
    // The next report is shown now.
    expect($data['soil_test'])->toMatchArray(['has_reports' => true, 'history_available' => true]);
    expect($data['soil_test']['displayed_report'])->toMatchArray(['id' => $older['id'], 'is_displayed' => true]);
    expect(array_column($data['history']['items'], 'id'))->toBe([$older['id']]);
    expect($data['history']['items'][0])->toMatchArray(['is_displayed' => true, 'can_delete' => true, 'delete_blocker' => null,
        'updated_at' => SoilTestService::version(SoilTest::query()->findOrFail($older['id']))]);
    expect($data['history']['pagination'])->toBe(['total' => 1]);
    // The activity status records what the farmer did and stays; the action is still used, now
    // dated by the report shown.
    expect($data['activity'])->toMatchArray(['id' => $setup['activity']->id, 'status' => 'in_progress']);
    expect(collect($data['activity']['smart_actions'])->keyBy('key')['soil_test'])->toMatchArray(['used' => true, 'used_at_label' => '1 Oct']);
    expect($data['activity']['soil_report_summary']['evidence']['soil_test'])->toMatchArray(['done' => true, 'id' => $older['id']]);
});

test('the history in the response follows the requested filter', function () {
    $setup = soilTestSetup($this);
    $farm = deletableReport($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7.1']]]);
    $crop = deletableReport($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7.2']]]);
    $gone = deletableReport($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7.3']]]);
    farmLevelReport($farm['id']);

    $history = soilTestDelete($this, $setup['url'], $gone, ['filter' => 'crop'])->assertOk()->json('data.history');

    expect(array_column($history['items'], 'id'))->toBe([$crop['id']])
        ->and($history['pagination'])->toBe(['total' => 1]);
    $this->deleteJson("{$setup['url']}/reports/{$crop['id']}", ['expected_updated_at' => $crop['updated_at'], 'filter' => 'old'])
        ->assertUnprocessable()->assertJsonValidationErrors(['filter' => 'Choose All, Farm or Crop reports.']);
});

test('a file another report or a crop edit draft lists stays in storage', function () {
    $setup = soilTestSetup($this);
    $report = deletableReport($this, $setup['url'], ['files' => [soilTestPdf('a.pdf'), soilTestPdf('b.pdf'), soilTestPdf('c.pdf')]]);
    [$shared, $drafted, $own] = SoilTest::query()->findOrFail($report['id'])->fileRefs();
    $other = deletableReport($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]]);
    SoilTest::query()->whereKey($other['id'])->update(['report_files' => json_encode([$shared])]);
    $cycle = soilTestSecondCrop($this, $setup)['cycle_id'];
    DB::table('farm_crop_edit_drafts')->insert(['farm_crop_cycle_id' => $cycle, 'draft_data' => json_encode(['soil_test' => ['report_file' => $drafted['storage_key']]]),
        'wizard_progress' => '{}', 'base_revision' => 1, 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);

    soilTestDelete($this, $setup['url'], $report)->assertOk();

    Storage::disk('private')->assertExists([$shared['storage_key'], $drafted['storage_key']]);
    Storage::disk('private')->assertMissing($own['storage_key']);
});

test('a file that cannot be deleted is logged with ids only and the delete still succeeds', function () {
    $setup = soilTestSetup($this);
    $report = deletableReport($this, $setup['url'], ['files' => [soilTestPdf()]]);
    $file = SoilTest::query()->findOrFail($report['id'])->fileRefs()[0];
    $disk = Mockery::mock(Storage::disk('private'))->makePartial();
    $disk->shouldReceive('delete')->once()->andReturn(false);
    Storage::set('private', $disk);
    Log::spy();

    soilTestDelete($this, $setup['url'], $report)->assertOk();

    $this->assertDatabaseMissing('soil_tests', ['id' => $report['id']]);
    Log::shouldHaveReceived('warning')->once()->with('Soil test report file cleanup failed.', ['soil_test_id' => $report['id'], 'file_id' => $file['id']]);
});

test('another farmer and a deleted report get 404; a stale version and a report being read get 409', function () {
    $setup = soilTestSetup($this);
    $report = deletableReport($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]]);
    $stale = ['id' => $report['id'], 'updated_at' => '2026-01-01T00:00:00.000000Z'];

    soilTestDelete($this, $setup['url'], $stale)->assertConflict()->assertJsonPath('errors.reload', ['stale_revision']);
    $lock = Cache::lock("soil-test-extraction:{$report['id']}", 120);
    $lock->get();
    soilTestDelete($this, $setup['url'], $report)->assertConflict()->assertJsonPath('errors.reload', ['extraction_busy']);
    $lock->release();
    $this->deleteJson("{$setup['url']}/reports/{$report['id']}")->assertUnprocessable()->assertJsonValidationErrors('expected_updated_at');
    $this->assertDatabaseHas('soil_tests', ['id' => $report['id']]);

    soilTestDelete($this, $setup['url'], $report)->assertOk();
    soilTestDelete($this, $setup['url'], $report)->assertNotFound();

    $kept = deletableReport($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]]);
    $other = soilTestSetup($this);
    soilTestDelete($this, $setup['url'], $kept)->assertNotFound();
    // Another farm's report through the farmer's own activity.
    soilTestDelete($this, $other['url'], $kept)->assertNotFound();
    $this->assertDatabaseHas('soil_tests', ['id' => $kept['id']]);
});

test('another active crop\'s report, a historical crop\'s report and a read-only crop are refused with 409', function () {
    $setup = soilTestSetup($this);
    $second = soilTestSecondCrop($this, $setup);
    $other = deletableReport($this, $second['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]]);
    $own = deletableReport($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7.5']]]);

    soilTestDelete($this, $setup['url'], $other)->assertConflict()->assertJsonPath('errors.reload', ['other_crop'])
        ->assertJsonPath('message', "Delete it from that crop's timeline.");

    soilTestCropStatus($second['cycle_id'], 'completed');
    soilTestDelete($this, $setup['url'], $other)->assertConflict()->assertJsonPath('errors.reload', ['historical_crop'])
        ->assertJsonPath('message', 'This report belongs to a completed or cancelled crop, so it cannot be deleted.');
    soilTestCropStatus($second['cycle_id'], 'cancelled');
    soilTestDelete($this, $setup['url'], $other)->assertConflict()->assertJsonPath('errors.reload', ['historical_crop']);
    $this->withHeader('X-Locale', 'hi');
    soilTestDelete($this, $setup['url'], $other)->assertConflict()->assertJsonPath('message', 'यह रिपोर्ट पूरी हो चुकी या रद्द की गई फसल की है, इसलिए इसे हटाया नहीं जा सकता।');

    soilTestCropStatus($setup['cycle_id'], 'completed');
    soilTestDelete($this, $setup['url'], $own)->assertConflict()->assertJsonPath('errors.reload', ['read_only']);
    $this->assertDatabaseCount('soil_tests', 2);
});

test('history items say whether this crop can delete them, why not, and which other crops use them', function () {
    $setup = soilTestSetup($this);
    $active = soilTestSecondCrop($this, $setup);
    $historical = soilTestSecondCrop($this, $setup);
    $completedA = soilTestSecondCrop($this, $setup);
    $completedB = soilTestSecondCrop($this, $setup);
    $farm = deletableReport($this, $setup['url'], ['test_date' => '2026-09-01', 'results' => ['soil_ph' => ['reported_value' => '7']]]);
    farmLevelReport($farm['id']);
    $own = deletableReport($this, $setup['url'], ['test_date' => '2026-11-01', 'results' => ['soil_ph' => ['reported_value' => '7.2']]]);
    $otherCrop = deletableReport($this, $active['url'], ['results' => ['soil_ph' => ['reported_value' => '7.4']]]);
    $old = deletableReport($this, $historical['url'], ['results' => ['soil_ph' => ['reported_value' => '7.6']]]);
    $orphan = deletableReport($this, $historical['url'], ['results' => ['soil_ph' => ['reported_value' => '7.7']]]);
    // The orphan's crop was deleted: only its area snapshot remains.
    SoilTest::query()->whereKey($orphan['id'])->update(['farm_crop_cycle_id' => null]);
    foreach ([$historical, $completedA, $completedB] as $crop) {
        soilTestCropStatus($crop['cycle_id'], 'completed');
    }

    $items = soilTestHistoryItems($this, $setup['url']);

    expect($items[$own['id']])->toMatchArray(['can_delete' => true, 'delete_blocker' => null, 'delete_blocker_label' => null, 'delete_warning' => null]);
    // The same version the full report sends, so a history item can be deleted without opening it.
    expect($items[$own['id']]['updated_at'])->toBe($this->getJson("{$setup['url']}/reports/{$own['id']}")->json('data.updated_at'))
        ->and($items[$otherCrop['id']]['updated_at'])->toBe($otherCrop['updated_at'])->toBeString();
    // The two completed crops without a report of their own show the farm report.
    expect($items[$farm['id']])->toMatchArray(['can_delete' => true, 'delete_blocker' => null,
        'delete_warning' => 'This report is also used by 2 other crops on this farm.']);
    expect($items[$otherCrop['id']])->toMatchArray(['can_delete' => false, 'delete_blocker' => 'other_crop',
        'delete_blocker_label' => "Delete it from that crop's timeline.", 'delete_warning' => null]);
    expect($items[$old['id']])->toMatchArray(['can_delete' => false, 'delete_blocker' => 'historical_crop',
        'delete_blocker_label' => 'This report belongs to a completed or cancelled crop, so it cannot be deleted.']);
    expect($items[$orphan['id']])->toMatchArray(['can_delete' => true, 'delete_blocker' => null]);

    soilTestCropStatus($completedB['cycle_id'], 'draft');
    $hindi = collect($this->getJson("{$setup['url']}/history", ['X-Locale' => 'hi'])->json('data'))->keyBy('id');
    expect($hindi[$farm['id']]['delete_warning'])->toBe('यह रिपोर्ट इस खेत की 1 अन्य फसल में भी उपयोग हो रही है।');
    expect(soilTestHistoryItems($this, $setup['url'])[$farm['id']]['delete_warning'])->toBe('This report is also used by 1 other crop on this farm.');

    // Opened from a completed crop: nothing can be deleted.
    expect(collect(soilTestHistoryItems($this, $historical['url']))->pluck('delete_blocker')->unique()->all())->toBe(['read_only']);
    expect(soilTestHistoryItems($this, $historical['url'])[$farm['id']]['delete_blocker_label'])
        ->toBe('This crop is no longer active, so its soil test reports cannot be deleted.');

    // The dialog's report and the full report have no delete fields.
    expect($this->getJson($setup['url'])->json('data.displayed_report'))->not->toHaveKeys(['can_delete', 'updated_at']);
    expect($this->getJson("{$setup['url']}/reports/{$own['id']}")->json('data'))->not->toHaveKey('can_delete');

    // A history item carries what a delete needs.
    soilTestDelete($this, $setup['url'], $items[$own['id']])->assertOk();
    $this->assertDatabaseMissing('soil_tests', ['id' => $own['id']]);
});

test('after a delete the soil report uses the remaining report, and deleting the last one leaves a clean empty state', function () {
    $setup = soilTestSetup($this);
    $older = reportSoilTest($this, $setup, ['soil_ph' => ['reported_value' => '7.1']], '2026-10-01')->json('data.report');
    $newer = reportSoilTest($this, $setup, ['soil_ph' => ['reported_value' => '8.2']], '2026-11-10')->json('data.report');
    expect($this->getJson(reportUrl($setup['activity']->id))->json('data.soil_test.id'))->toBe($newer['id']);

    soilTestDelete($this, $setup['url'], $newer)->assertOk();

    $report = $this->getJson(reportUrl($setup['activity']->id))->assertOk()->json('data');
    expect($report['soil_test']['id'])->toBe($older['id'])
        ->and($report['evidence']['soil_test'])->toMatchArray(['done' => true, 'id' => $older['id']]);

    $data = soilTestDelete($this, $setup['url'], $older)->assertOk()->json('data');

    expect($data['soil_test'])->toMatchArray(['has_reports' => false, 'history_available' => false, 'displayed_report' => null, 'banner' => null]);
    expect($data['history'])->toBe(['items' => [], 'pagination' => ['total' => 0]]);
    // No assessment and no soil test: the card goes away, and the action is no longer used. The
    // activity stays started.
    expect($data['activity'])->not->toHaveKey('soil_report_summary')
        ->and($data['activity']['status'])->toBe('in_progress')
        ->and($data['activity']['tools_remaining'])->toBe(1)
        ->and(collect($data['activity']['smart_actions'])->keyBy('key')['soil_test'])->toMatchArray(['used' => false, 'used_at_label' => null]);
    expect($this->getJson(reportUrl($setup['activity']->id))->assertOk()->json('data'))->toMatchArray(['soil_test' => null])
        ->and($this->getJson(reportUrl($setup['activity']->id))->json('data.basis.code'))->toBe('none');
    $this->assertDatabaseCount('soil_tests', 0);
    $this->assertDatabaseCount('soil_test_results', 0);
});
