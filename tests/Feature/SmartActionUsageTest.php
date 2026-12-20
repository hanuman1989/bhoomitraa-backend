<?php

use App\Models\ActivityCategory;
use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilTest;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/../SoilTestFixtures.php';
require_once __DIR__.'/../SoilReportFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
});

/** @return array<string, mixed> the activity as the timeline shows it */
function usageActivity(TestCase $test, int $cycleId, int $activityId): array
{
    return collect($test->getJson("/api/account/farm-crops/$cycleId/timeline")->assertOk()->json('data.sections'))
        ->flatMap(fn (array $section): array => $section['activities'])->firstWhere('id', $activityId);
}

/** Another activity on the same crop whose template offers the given smart actions. */
function usageOtherActivity(array $setup, array $smartActions): FarmCropActivity
{
    $template = CropActivityTemplate::factory()->for($setup['crop'], 'crop')
        ->for(ActivityCategory::factory()->withNames('Other', 'अन्य')->create(['is_active' => true, 'icon' => 'ShovelIcon']), 'category')
        ->withTitles('Other work', 'अन्य काम')->create(['season_scope' => 'all', 'is_active' => true, 'schedule_type' => 'before_sowing',
            'start_offset_days' => 2, 'end_offset_days' => 10, 'smart_actions' => $smartActions]);
    $activity = $setup['activity']->replicate();
    $activity->forceFill(['crop_activity_template_id' => $template->id, 'status' => 'pending'])->save();

    return $activity;
}

/** @return array<string, array<string, mixed>> the activity's smart actions keyed by action */
function usageActions(TestCase $test, int $cycleId, int $activityId): array
{
    return collect(usageActivity($test, $cycleId, $activityId)['smart_actions'])->keyBy('key')->all();
}

test('a soil test is used while its report exists, dated by the report, and stops being used once deleted', function () {
    $setup = soilTestSetup($this);
    expect(usageActions($this, $setup['cycle_id'], $setup['activity']->id)['soil_test'])->toMatchArray(['used' => false, 'used_at_label' => null]);

    $report = soilTestCreate($this, $setup['url'], ['test_date' => '2026-11-12', 'results' => ['soil_ph' => ['reported_value' => '7']]])
        ->assertCreated()->json('data.report');

    expect(usageActions($this, $setup['cycle_id'], $setup['activity']->id)['soil_test'])->toMatchArray(['used' => true, 'used_at_label' => '12 Nov']);

    $this->deleteJson("{$setup['url']}/reports/{$report['id']}", ['expected_updated_at' => $report['updated_at']])->assertOk();
    $activity = usageActivity($this, $setup['cycle_id'], $setup['activity']->id);

    expect(collect($activity['smart_actions'])->keyBy('key')['soil_test'])->toMatchArray(['used' => false, 'used_at_label' => null])
        // The activity stays started: a delete does not move it back.
        ->and($activity['status'])->toBe('in_progress');
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
});

test('a farm report saved on an earlier crop makes the action used on a later crop', function () {
    $setup = soilTestSetup($this);
    $report = soilTestCreate($this, $setup['url'], ['test_date' => '2026-10-05', 'results' => ['soil_ph' => ['reported_value' => '7']]])
        ->assertCreated()->json('data.report.id');
    $test = SoilTest::query()->findOrFail($report);
    $test->forceFill(['area_scope' => 'farm', 'area_snapshot' => [...$test->area_snapshot, 'boundary_hash' => null, 'boundary' => null]])->save();
    $later = soilTestSecondCrop($this, $setup);
    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['status' => 'completed']);

    expect(usageActions($this, $later['cycle_id'], $later['activity']->id)['soil_test'])->toMatchArray(['used' => true, 'used_at_label' => '5 Oct']);
    // The later crop's activity was never started by it.
    expect($later['activity']->refresh()->status)->toBe('pending');
});

test('a completed assessment makes the action used with its date; a draft does not', function () {
    $setup = soilTestSetup($this, ['soil_assessment', 'soil_test']);
    $cycle = FarmCropCycle::query()->with('farm')->findOrFail($setup['cycle_id']);
    $assessment = reportAssessment($cycle, [], '2026-11-20 20:00:00');
    DB::table('farmer_soil_assessments')->where('id', $assessment->id)->update(['setup_status' => 'draft', 'assessed_at' => null]);

    expect(usageActions($this, $setup['cycle_id'], $setup['activity']->id)['soil_assessment'])->toMatchArray(['used' => false, 'used_at_label' => null]);

    FarmerSoilAssessment::query()->whereKey($assessment->id)->update(['setup_status' => 'completed', 'assessed_at' => '2026-11-20 20:00:00']);

    // 20:00 UTC is already 21 Nov in India.
    expect(usageActions($this, $setup['cycle_id'], $setup['activity']->id)['soil_assessment'])->toMatchArray(['used' => true, 'used_at_label' => '21 Nov']);
});

test('tools remaining counts the activity\'s own record-saving actions that are not used, also those not built yet', function () {
    $setup = soilTestSetup($this, ['crop_details', 'soil_test', 'harvest_record', 'weather_forecast']);
    $before = usageActivity($this, $setup['cycle_id'], $setup['activity']->id);
    $actions = collect($before['smart_actions'])->keyBy('key');

    expect($before['tools_remaining'])->toBe(2)
        // Information-only actions are never used and never counted.
        ->and($actions['crop_details'])->toMatchArray(['required' => false, 'used' => false, 'used_at_label' => null])
        ->and($actions['weather_forecast'])->toMatchArray(['required' => false, 'used' => false, 'used_at_label' => null])
        // Harvest Record is not built yet: it stays remaining.
        ->and($actions['harvest_record'])->toMatchArray(['required' => true, 'used' => false, 'used_at_label' => null]);

    soilTestCreate($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]])->assertCreated();
    $after = usageActivity($this, $setup['cycle_id'], $setup['activity']->id);

    expect($after['tools_remaining'])->toBe(1)
        ->and(collect($after['smart_actions'])->keyBy('key')['soil_test'])->toMatchArray(['used' => true, 'used_at_label' => '24 Nov']);
    // Another activity without the action is not affected by the crop's report.
    $plain = usageOtherActivity($setup, ['harvest_record', 'weather_forecast']);
    expect(usageActivity($this, $setup['cycle_id'], $plain->id)['tools_remaining'])->toBe(1);
});

test('reopening a completed activity starts it again while its smart action data exists, else returns it to pending', function () {
    $setup = soilTestSetup($this);
    $status = fn (string $action) => $this->patchJson("/api/account/crop-activities/{$setup['activity']->id}/status", ['action' => $action])->assertOk();
    $report = soilTestCreate($this, $setup['url'], ['results' => ['soil_ph' => ['reported_value' => '7']]])->assertCreated()->json('data.report');

    $status('complete');
    $status('reopen')->assertJsonPath('data.activity.status', 'in_progress');

    $this->deleteJson("{$setup['url']}/reports/{$report['id']}", ['expected_updated_at' => $report['updated_at']])->assertOk();
    $status('complete');
    $status('reopen')->assertJsonPath('data.activity.status', 'pending');
});
