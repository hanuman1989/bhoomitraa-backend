<?php

use App\Models\ActivityCategory;
use App\Models\AdminUser;
use App\Models\CropActivityTemplate;
use App\Models\CropStage;
use App\Models\CropStageTimeline;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropPhoto;
use App\Models\KnowledgeSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/../FarmCropFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; the crop is sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
});

/**
 * An active crop sown on 1 Nov 2026 with a generated timeline: two before-sowing templates
 * (`early` 12–20 days before → 12–20 Oct, `late` 2–10 days before → 22–30 Oct), one growth-stage
 * template on Tillering (days 20–45) and a second stage, Booting (days 50–70).
 *
 * @return array{crop_id: int, early: CropActivityTemplate, late: CropActivityTemplate, stage: CropActivityTemplate, tillering: CropStage, booting: CropStage}
 */
function followSetup(TestCase $test): array
{
    $context = cropManagerContext();
    $category = ActivityCategory::factory()->withNames('Irrigation', 'सिंचाई')->create(['is_active' => true, 'icon' => 'DropletsIcon']);
    $source = KnowledgeSource::factory()->active()->create();
    $stages = [];
    foreach (['tillering' => ['Tillering', 'कल्ले निकलना', 3, 20, 45], 'booting' => ['Booting', 'गाभा', 5, 50, 70]] as $key => [$name, $hindi, $sequence, $min, $max]) {
        $stages[$key] = CropStage::factory()->for($context['crop'])->withNames($name, $hindi)->create(['is_active' => true, 'sequence' => $sequence]);
        CropStageTimeline::factory()->for($stages[$key], 'cropStage')->create(['is_active' => true, 'days_after_sowing_min' => $min, 'days_after_sowing_max' => $max])
            ->knowledgeSources()->sync([$source->id]);
    }
    $template = function (array $attributes, string $title) use ($context, $category, $source): CropActivityTemplate {
        $template = CropActivityTemplate::factory()->for($context['crop'], 'crop')->for($category, 'category')->withTitles($title, $title)
            ->create(['season_scope' => 'all', 'is_active' => true, ...$attributes]);
        $template->knowledgeSources()->sync([$source->id]);

        return $template;
    };
    $templates = [
        'early' => $template(['schedule_type' => 'before_sowing', 'start_offset_days' => 12, 'end_offset_days' => 20, 'allow_rescheduling' => true], 'Seed selection'),
        'late' => $template(['schedule_type' => 'before_sowing', 'start_offset_days' => 2, 'end_offset_days' => 10, 'smart_actions' => ['soil_test']], 'Field preparation'),
        'stage' => $template(['schedule_type' => 'after_sowing', 'schedule_basis' => 'growth_stage', 'crop_stage_id' => $stages['tillering']->id,
            'start_offset_days' => null, 'end_offset_days' => null], 'First irrigation'),
    ];
    $ready = cropManagerReady($test, $context);
    $test->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();
    $test->postJson("/api/account/farm-crops/{$ready['id']}/timeline/generate")->assertOk();

    return ['crop_id' => $ready['id'], ...$templates, ...$stages];
}

function followActivity(array $setup, string $template): FarmCropActivity
{
    return FarmCropActivity::query()->where('farm_crop_cycle_id', $setup['crop_id'])->where('crop_activity_template_id', $setup[$template]->id)->firstOrFail();
}

/** @return list<string|null> [planned start, planned end, start, end] */
function followDates(FarmCropActivity $activity): array
{
    $activity->refresh();

    return [$activity->planned_start_date->toDateString(), $activity->planned_end_date->toDateString(), $activity->start_date->toDateString(), $activity->end_date->toDateString()];
}

/** Saves a template change as a super admin; the farmer's session is restored afterwards. */
function followAdminSave(TestCase $test, CropActivityTemplate $template, array $changes): TestResponse
{
    $user = auth('user')->user();
    $response = $test->withToken(AdminUser::factory()->superUser()->create()->createToken('test', ['admin'])->plainTextToken)
        ->patchJson('/api/admin/crop-activity-templates/'.$template->id, $changes)->assertOk();
    app('auth')->forgetGuards();
    $test->flushHeaders();
    $test->actingAs($user, 'user');

    return $response;
}

/** @return list<string> activity titles of the timeline's before-sowing section, in order */
function followBeforeSowing(TestCase $test, int $cropId): array
{
    $sections = $test->getJson("/api/account/farm-crops/$cropId/timeline")->assertOk()->json('data.sections');

    return array_column(collect($sections)->firstWhere('key', 'before_sowing')['activities'], 'title');
}

test('a pending, untouched activity follows new offsets, both planned and current dates, and the order changes', function () {
    $setup = followSetup($this);
    expect(followBeforeSowing($this, $setup['crop_id']))->toBe(['Seed selection', 'Field preparation']);

    followAdminSave($this, $setup['early'], ['start_offset_days' => 0, 'end_offset_days' => 1]);

    expect(followDates(followActivity($setup, 'early')))->toBe(['2026-10-31', '2026-11-01', '2026-10-31', '2026-11-01']);
    expect(followDates(followActivity($setup, 'late')))->toBe(['2026-10-22', '2026-10-30', '2026-10-22', '2026-10-30']);
    // One Before Sowing section, ordered by start date.
    expect(followBeforeSowing($this, $setup['crop_id']))->toBe(['Field preparation', 'Seed selection']);
});

test('a done, rescheduled, noted or photographed activity keeps its dates', function (string $touch) {
    $setup = followSetup($this);
    $activity = followActivity($setup, 'early');
    match ($touch) {
        'done' => $activity->forceFill(['status' => 'completed', 'completed_at' => now()])->save(),
        'rescheduled' => $this->patchJson("/api/account/crop-activities/{$activity->id}/schedule", ['start_date' => '2026-10-14', 'end_date' => '2026-10-24'])->assertOk(),
        // Written directly so the activity stays pending: only the note blocks the move.
        'noted' => DB::table('farm_crop_activity_notes')->insert(['farm_crop_activity_id' => $activity->id, 'user_id' => auth('user')->id(),
            'note' => 'Seed ordered.', 'note_date' => '2026-10-15', 'created_at' => now(), 'updated_at' => now()]),
        'photographed' => FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $activity->farm_crop_cycle_id, 'activity_id' => $activity->id]),
    };
    $before = followDates($activity);

    followAdminSave($this, $setup['early'], ['start_offset_days' => 0, 'end_offset_days' => 1]);

    expect(followDates($activity))->toBe($before);
})->with(['done', 'rescheduled', 'noted', 'photographed']);

test('an activity whose smart action is used keeps its dates', function () {
    $setup = followSetup($this);
    $activity = followActivity($setup, 'late');
    $this->post("/api/account/crop-activities/{$activity->id}/smart-actions/soil-test/reports", ['results' => ['soil_ph' => ['reported_value' => '7']]],
        ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    // Put back to pending, so only the used soil test blocks the move.
    $activity->forceFill(['status' => 'pending', 'started_at' => null])->save();
    $before = followDates($activity);

    followAdminSave($this, $setup['late'], ['start_offset_days' => 0, 'end_offset_days' => 1]);

    expect(followDates($activity))->toBe($before);
});

test('a completed crop does not change', function () {
    $setup = followSetup($this);
    FarmCropCycle::query()->whereKey($setup['crop_id'])->update(['status' => 'completed']);
    $before = followDates(followActivity($setup, 'early'));

    followAdminSave($this, $setup['early'], ['start_offset_days' => 0, 'end_offset_days' => 1]);

    expect(followDates(followActivity($setup, 'early')))->toBe($before);
});

test('a save that leaves the timing alone moves nothing', function () {
    $setup = followSetup($this);
    $activity = followActivity($setup, 'early');
    // A stale date that a timing change would correct.
    $activity->forceFill(['planned_start_date' => '2026-10-10', 'start_date' => '2026-10-10'])->save();

    followAdminSave($this, $setup['early'], ['priority' => 'high']);

    expect(followDates($activity))->toBe(['2026-10-10', '2026-10-20', '2026-10-10', '2026-10-20']);
});

test('a new stage moves the activity to that stage window and section', function () {
    $setup = followSetup($this);
    expect(followDates(followActivity($setup, 'stage')))->toBe(['2026-11-21', '2026-12-16', '2026-11-21', '2026-12-16']);

    followAdminSave($this, $setup['stage'], ['crop_stage_id' => $setup['booting']->id]);

    // Booting is days 50–70 after sowing on 1 Nov 2026.
    expect(followDates(followActivity($setup, 'stage')))->toBe(['2026-12-21', '2027-01-10', '2026-12-21', '2027-01-10']);
    $sections = collect($this->getJson("/api/account/farm-crops/{$setup['crop_id']}/timeline")->assertOk()->json('data.sections'));
    $section = $sections->first(fn (array $section): bool => in_array(followActivity($setup, 'stage')->id, array_column($section['activities'], 'id'), true));
    expect($section['key'])->toBe('growth_stage:'.$setup['booting']->id);
});
