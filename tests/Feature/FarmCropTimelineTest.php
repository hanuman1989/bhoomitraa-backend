<?php

use App\Models\ActivityCategory;
use App\Models\Crop;
use App\Models\CropActivityTemplate;
use App\Models\CropStage;
use App\Models\CropStageTimeline;
use App\Models\CropVariety;
use App\Models\Farm;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropExpense;
use App\Models\FarmCropLabour;
use App\Models\FarmCropPhoto;
use App\Models\KnowledgeSource;
use App\Models\LabourContact;
use App\Models\Season;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/../FarmCropFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; the crop is sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
});

/** A published crop with one timed growth stage (days 20–45), an irrigation category and a source. */
function cropTimelineContext(): array
{
    $context = cropManagerContext();
    $context['stage'] = CropStage::factory()->for($context['crop'])->withNames('Tillering', 'कल्ले निकलना')->create(['is_active' => true, 'sequence' => 3]);
    $context['category'] = ActivityCategory::factory()->withNames('Irrigation', 'सिंचाई')->create(['is_active' => true, 'icon' => 'DropletsIcon']);
    $context['source'] = KnowledgeSource::factory()->active()->create();
    $timeline = CropStageTimeline::factory()->for($context['stage'], 'cropStage')
        ->create(['is_active' => true, 'days_after_sowing_min' => 20, 'days_after_sowing_max' => 45]);
    $timeline->knowledgeSources()->sync([$context['source']->id]);

    return $context;
}

function cropTimelineTemplate(array $context, array $overrides = [], string $title = 'Field Preparation', string $hindi = 'खेत की तैयारी'): CropActivityTemplate
{
    $template = CropActivityTemplate::factory()->for($context['crop'], 'crop')->for($context['category'], 'category')
        ->withTitles($title, $hindi)->create(array_replace(['season_scope' => 'all', 'is_active' => true], $overrides));
    $template->knowledgeSources()->sync([$context['source']->id]);

    return $template;
}

/** Saves the crop (draft → active) and returns its id. */
function cropTimelineActiveCrop(TestCase $test, array $context): int
{
    $ready = cropManagerReady($test, $context);
    $test->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();

    return $ready['id'];
}

/** Before sowing, growth-stage based, after harvest, and one stage-based template whose stage has no window. */
function cropTimelineStandardTemplates(array $context): array
{
    $untimedStage = CropStage::factory()->for($context['crop'])->withNames('Booting', 'गाभा')->create(['is_active' => true, 'sequence' => 5]);

    return [
        'before' => cropTimelineTemplate($context, ['schedule_type' => 'before_sowing', 'start_offset_days' => 2, 'end_offset_days' => 10,
            'allow_rescheduling' => true, 'priority' => 'high', 'smart_actions' => ['weather_forecast', 'soil_test']]),
        'stage' => cropTimelineTemplate($context, ['schedule_type' => 'after_sowing', 'schedule_basis' => 'growth_stage',
            'crop_stage_id' => $context['stage']->id, 'start_offset_days' => null, 'end_offset_days' => null], 'First Irrigation', 'पहली सिंचाई'),
        'harvest' => cropTimelineTemplate($context, ['schedule_type' => 'after_harvesting', 'start_offset_days' => 0, 'end_offset_days' => 5], 'Storage', 'भंडारण'),
        'untimed' => cropTimelineTemplate($context, ['schedule_type' => 'after_sowing', 'schedule_basis' => 'growth_stage',
            'crop_stage_id' => $untimedStage->id, 'start_offset_days' => null, 'end_offset_days' => null], 'Booting check', 'गाभा जाँच'),
        'info' => cropTimelineTemplate($context, ['schedule_type' => 'before_sowing', 'start_offset_days' => 0, 'end_offset_days' => 7,
            'activity_type' => 'information', 'allow_status_update' => false], 'Good sowing conditions', 'अनुकूल परिस्थितियाँ'),
    ];
}

function cropTimelineActivity(int $cycleId, CropActivityTemplate $template): FarmCropActivity
{
    return FarmCropActivity::query()->where('farm_crop_cycle_id', $cycleId)->where('crop_activity_template_id', $template->id)->firstOrFail();
}

test('generates the timeline once from the existing resolver and skips templates without timing', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    Log::spy();

    $first = $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk()
        ->assertJsonPath('data.generated', true)->assertJsonPath('data.skipped', 1)
        ->assertJsonPath('data.alert.show', true)->assertJsonPath('data.stats.activities', 4)
        ->assertJsonPath('data.stats.total_tasks', 3)->assertJsonPath('data.stats.growth_stages', 1);
    // All before-sowing activities share one section.
    expect(array_column($first->json('data.sections'), 'type'))->toBe(['before_sowing', 'growth_stage', 'after_harvest']);
    expect(array_column($first->json('data.sections'), 'key'))->toBe(['before_sowing', 'growth_stage:'.$context['stage']->id, 'after_harvest']);
    expect(count($first->json('data.sections.0.activities')))->toBe(2);

    $before = cropTimelineActivity($id, $templates['before']);
    expect([$before->start_date->toDateString(), $before->end_date->toDateString()])->toBe(['2026-10-22', '2026-10-30']);
    $stage = cropTimelineActivity($id, $templates['stage']);
    expect([$stage->start_date->toDateString(), $stage->end_date->toDateString()])->toBe(['2026-11-21', '2026-12-16']);
    $harvest = cropTimelineActivity($id, $templates['harvest']);
    expect([$harvest->start_date->toDateString(), $harvest->end_date->toDateString()])->toBe(['2027-02-09', '2027-02-14']);
    expect(FarmCropActivity::query()->where('crop_activity_template_id', $templates['untimed']->id)->exists())->toBeFalse();
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context['skipped_template_ids'] === [$templates['untimed']->id])->once();

    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk()->assertJsonPath('data.skipped', 1);
    $this->assertDatabaseCount('farm_crop_activities', 4);
});

test('returns display-ready sections, current stage, labels and placeholder record counts', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();

    $data = $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data');
    $growth = collect($data['sections'])->firstWhere('type', 'growth_stage');
    expect($data['current_stage_id'])->toBe($context['stage']->id);
    expect($growth['stage'])->toMatchArray(['id' => $context['stage']->id, 'sequence_label' => 'Growth stage 03', 'state' => 'current']);
    expect($growth['title'])->toBe('Tillering');
    expect($growth['other_title'])->toBe('कल्ले निकलना');
    expect($growth['marker'])->toBe(['icon' => 'DropletsIcon', 'icons' => [], 'more' => 0]);
    $activity = $growth['activities'][0];
    expect($activity)->toMatchArray([
        'title' => 'First Irrigation', 'other_title' => 'पहली सिंचाई', 'time_state' => 'due', 'when_tone' => 'due',
        'status' => 'pending', 'status_label' => 'Pending', 'records_total' => 0, 'record_types_remaining' => 1,
        'records' => ['notes' => 0, 'expenses' => 0, 'labour' => 0, 'photos' => 0],
    ]);
    expect($activity['when_label'])->toBe('20–45 days after sowing · 21 Nov – 16 Dec 2026 · 22 days left');
    expect($activity['category'])->toMatchArray(['name' => 'Irrigation', 'icon' => 'DropletsIcon', 'tone' => 'blue']);

    $before = collect($data['sections'])->where('type', 'before_sowing')->pluck('activities')->flatten(1)
        ->firstWhere('title', 'Field Preparation');
    expect($before['time_state'])->toBe('late');
    expect($before['when_label'])->toBe('10–2 days before sowing · 22 Oct – 30 Oct 2026 · ended 25 days ago');
    // Saved as [weather_forecast, soil_test]; listed in the configured sort order.
    expect(array_column($before['smart_actions'], 'key'))->toBe(['soil_test', 'weather_forecast']);
    expect($before['smart_actions'][1])->toMatchArray(['label' => 'Weather Forecast', 'icon' => 'CloudSunIcon', 'used_at_label' => null]);
    // Only Soil Test is required; Weather Forecast is information-only and never counts as remaining.
    expect($before['tools_remaining'])->toBe(1);
    $info = collect($data['sections'])->pluck('activities')->flatten(1)->firstWhere('title', 'Good sowing conditions');
    expect($info)->toMatchArray(['status' => null, 'status_label' => null, 'time_state' => 'passed', 'when_tone' => null]);
    expect($data['stats'])->toBe(['growth_stages' => 1, 'activities' => 4, 'due_now' => 1, 'late' => 1, 'completed' => 0, 'total_tasks' => 3, 'total_expenses' => '0.00']);
    expect($data['crop'])->toMatchArray(['sowing_date' => '2026-11-01', 'sowing_date_label' => '1 Nov 2026',
        'expected_harvest_label' => '9 Feb – 1 Mar 2027', 'days' => ['label' => 'Days after sowing', 'value' => 'Day 23']]);
});

test('the timeline crop carries the state of its farm', function () {
    $id = cropTimelineActiveCrop($this, cropTimelineContext());
    $stateId = FarmCropCycle::query()->findOrFail($id)->farm->state_id;

    expect($stateId)->toBeInt();
    $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->assertJsonPath('data.crop.state_id', $stateId);
});

test('returns expenses linked to timeline activities with counts and category details', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['stage']);
    $cycle = FarmCropCycle::query()->findOrFail($id);

    $expense = FarmCropExpense::query()->create([
        'farm_crop_cycle_id' => $cycle->id,
        'activity_id' => $activity->id,
        'expense_category' => 'machinery_rental',
        'amount' => '800.00',
        'expense_date' => '2026-11-23',
        'notes' => 'Tractor hire',
    ]);
    FarmCropExpense::query()->create([
        'farm_crop_cycle_id' => $cycle->id,
        'activity_id' => null,
        'expense_category' => 'seeds',
        'amount' => '100.00',
        'expense_date' => '2026-11-23',
        'notes' => null,
    ]);

    $data = $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data');
    $timelineActivity = collect($data['sections'])->pluck('activities')->flatten(1)->firstWhere('id', $activity->id);

    expect($timelineActivity['records'])->toBe(['notes' => 0, 'expenses' => 1, 'labour' => 0, 'photos' => 0])
        ->and($timelineActivity['records_total'])->toBe(1)
        ->and($timelineActivity['expenses'])->toHaveCount(1)
        ->and($timelineActivity['expenses'][0])->toMatchArray([
            'id' => $expense->id,
            'farm_crop_cycle_id' => $cycle->id,
            'activity_id' => $activity->id,
            'expense_category' => 'machinery_rental',
            'category' => [
                'key' => 'machinery_rental',
                'label' => 'Machinery',
                'translations' => ['en' => 'Machinery', 'hi' => 'ट्रैक्टर / मशीन'],
                'icon' => 'tractor',
                'color' => '#487E42',
                'sort_order' => 4,
            ],
            'amount' => '800.00',
            'expense_date' => '2026-11-23',
            'notes' => 'Tractor hire',
        ]);
});

test('uses the requested locale for titles and labels', function () {
    $context = cropTimelineContext();
    cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();

    $data = $this->getJson("/api/account/farm-crops/$id/timeline", ['X-Locale' => 'hi'])->assertOk()->json('data');
    $activity = collect($data['sections'])->firstWhere('type', 'growth_stage')['activities'][0];
    expect($activity['title'])->toBe('पहली सिंचाई');
    expect($activity['other_title'])->toBe('First Irrigation');
    expect($activity['status_label'])->toBe('बाकी');
    expect($activity['when_label'])->toStartWith('बुवाई के 20–45 दिन बाद');
});

test('generation requires an active crop and the read shows when a timeline is missing', function () {
    $context = cropTimelineContext();
    cropTimelineStandardTemplates($context);
    $draft = cropManagerReady($this, $context);

    $this->postJson('/api/account/farm-crops/'.$draft['id'].'/timeline/generate')->assertUnprocessable()->assertJsonValidationErrors('timeline');
    $this->getJson('/api/account/farm-crops/'.$draft['id'].'/timeline')->assertOk()
        ->assertJsonPath('data.generated', false)->assertJsonPath('data.can_generate', false)->assertJsonPath('data.sections', []);
    $this->assertDatabaseCount('farm_crop_activities', 0);
});

test('returns 404 for another farmers timeline activities and notes', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['before']);
    $note = $this->postJson("/api/account/crop-activities/{$activity->id}/notes", ['note' => 'Ploughed', 'note_date' => '2026-11-20'])
        ->assertCreated()->json('data.activity.notes.0.id');

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson("/api/account/farm-crops/$id/timeline")->assertNotFound();
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertNotFound();
    $this->postJson("/api/account/farm-crops/$id/timeline/alert-seen")->assertNotFound();
    $this->patchJson("/api/account/crop-activities/{$activity->id}/status", ['action' => 'complete'])->assertNotFound();
    $this->patchJson("/api/account/crop-activities/{$activity->id}/schedule", ['reset' => true])->assertNotFound();
    $this->postJson("/api/account/crop-activities/{$activity->id}/notes", ['note' => 'x', 'note_date' => '2026-11-20'])->assertNotFound();
    $this->deleteJson("/api/account/crop-activity-notes/$note")->assertNotFound();
    // Ownership is checked before whether the activity offers Crop Details.
    $this->getJson("/api/account/crop-activities/{$activity->id}/smart-actions/crop-details")->assertNotFound();

    $this->assertDatabaseHas('farm_crop_activities', ['id' => $activity->id, 'status' => 'in_progress']);
    $this->assertDatabaseCount('farm_crop_activity_notes', 1);
});

/** The standard templates plus a current-stage activity offering Crop Details and Soil Test; the timeline is generated. */
function cropDetailsTimeline(TestCase $test, array $context): array
{
    $templates = cropTimelineStandardTemplates($context);
    $templates['details'] = cropTimelineTemplate($context, ['schedule_type' => 'after_sowing', 'schedule_basis' => 'growth_stage',
        'crop_stage_id' => $context['stage']->id, 'start_offset_days' => null, 'end_offset_days' => null,
        'smart_actions' => ['crop_details', 'soil_test']], 'Germination check', 'अंकुरण जाँच');
    $id = cropTimelineActiveCrop($test, $context);
    $test->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['details']);

    return ['id' => $id, 'templates' => $templates, 'activity' => $activity,
        'url' => "/api/account/crop-activities/{$activity->id}/smart-actions/crop-details"];
}

test('Crop Details returns the crop, dates, current stage and progress as display-ready labels', function () {
    $context = cropTimelineContext();
    $context['season']->update(['start_month' => 10, 'end_month' => 3]);
    $context['variety']->translations()->where('locale', 'en')->update(['description' => 'Climate-resilient wheat for early sowing.']);
    $setup = cropDetailsTimeline($this, $context);
    $timeline = $this->getJson("/api/account/farm-crops/{$setup['id']}/timeline")->assertOk()->json('data');

    $data = $this->getJson($setup['url'])->assertOk()->assertJsonPath('pagination', null)
        ->assertJsonPath('message', 'Crop details retrieved successfully.')->json('data');
    // Sown 1 Nov 2026 with verified 100–120 maturity days; today is 24 Nov 2026 (day 23, inside Tillering).
    expect($data['activity'])->toBe(['id' => $setup['activity']->id, 'title' => 'Germination check']);
    expect($data['crop'])->toBe(['name' => $timeline['crop']['name'], 'other_name' => $timeline['crop']['other_name'], 'image' => null]);
    expect($data['cycle'])->toBe(['id' => $setup['id'], 'status' => 'active', 'status_label' => 'Active', 'can_edit' => true]);
    expect($data['variety'])->toBe(['name' => 'HD 2967', 'description' => 'Climate-resilient wheat for early sowing.',
        'description_source_label' => 'Source: variety master data']);
    expect($data['season'])->toBe(['name' => 'Rabi', 'month_range_label' => 'Oct – Mar']);
    expect($data['farm'])->toBe(['name' => $timeline['crop']['farm'], 'area_label' => $timeline['crop']['area_label'],
        'location_label' => $timeline['crop']['location']]);
    expect($data['dates'])->toBe([
        'sowing' => ['date' => '2026-11-01', 'label' => '1 Nov 2026', 'day_label' => 'Day 23 after sowing'],
        'expected_harvest' => ['start' => '2027-02-09', 'end' => '2027-03-01', 'label' => '9 Feb – 1 Mar 2027', 'in_label' => 'in about 77 days'],
        'duration_label' => '100–120 days',
    ]);
    expect($data['stage'])->toBe(['id' => $context['stage']->id, 'name' => 'Tillering', 'other_name' => 'कल्ले निकलना',
        'sequence_label' => 'Growth stage 03', 'day_range_label' => '20–45 days after sowing']);
    expect($data['phase_label'])->toBeNull();
    // The timeline's counting rules: 4 tasks (the information activity is not one), 2 due now, 1 late.
    expect($data['progress'])->toBe(['done' => 0, 'total' => 4, 'percent' => 0, 'label' => '0 / 4 activities completed',
        'due_now' => 2, 'late' => 1, 'due_late_label' => '2 due now · 1 late']);
    expect($timeline['stats'])->toMatchArray(['completed' => 0, 'total_tasks' => 4, 'due_now' => 2, 'late' => 1]);
    // Crop Details is information-only: only Soil Test counts as remaining on this activity.
    $card = collect($timeline['sections'])->pluck('activities')->flatten(1)->firstWhere('id', $setup['activity']->id);
    expect($card['tools_remaining'])->toBe(1);

    $hindi = $this->getJson($setup['url'], ['X-Locale' => 'hi'])->assertOk()->json('data');
    expect($hindi['activity']['title'])->toBe('अंकुरण जाँच');
    expect($hindi['cycle']['status_label'])->toBe('सक्रिय');
    expect($hindi['dates']['sowing']['day_label'])->toBe('बुवाई के 23 दिन बाद');
    expect($hindi['dates']['expected_harvest']['in_label'])->toBe('लगभग 77 दिन में');
    expect($hindi['dates']['duration_label'])->toBe('100–120 दिन');
    expect($hindi['stage']['day_range_label'])->toBe('बुवाई के 20–45 दिन बाद');
    expect($hindi['progress']['label'])->toBe('4 में से 0 गतिविधियाँ पूरी');
    expect($hindi['progress']['due_late_label'])->toBe('2 अभी करनी हैं · 1 देर से');
    // The Hindi translation has no description of its own, so none is shown.
    expect($hindi['variety'])->toBe(['name' => 'एचडी 2967', 'description' => null, 'description_source_label' => null]);
});

test('Crop Details returns expected maturity days when saved harvest dates and season months are missing', function () {
    $context = cropTimelineContext();
    $setup = cropDetailsTimeline($this, $context);
    // As if the variety had no expected maturity values when the crop was saved.
    $cycle = FarmCropCycle::query()->findOrFail($setup['id']);
    $cycle->forceFill(['expected_harvest_date' => null, 'expected_harvest_date_min' => null, 'expected_harvest_date_max' => null,
        'planning_snapshot' => [...$cycle->planning_snapshot,
            'maturity' => ['maturity_status' => 'unavailable', 'maturity_days_min' => null, 'maturity_days_max' => null]]])->save();

    $data = $this->getJson($setup['url'])->assertOk()->json('data');
    expect($data['dates']['expected_harvest'])->toBeNull();
    expect($data['dates']['duration_label'])->toBe('100–120 days');
    expect($data['dates']['sowing']['day_label'])->toBe('Day 23 after sowing');
    expect($data['variety'])->toBe(['name' => 'HD 2967', 'description' => null, 'description_source_label' => null]);
    expect($data['season'])->toBe(['name' => 'Rabi', 'month_range_label' => null]);
});

test('Crop Details shows the crop phase when no growth stage holds today', function (string $today, ?string $phase, string $dayLabel, string $harvest) {
    $setup = cropDetailsTimeline($this, cropTimelineContext());
    $this->travelTo("$today 06:00:00");

    $data = $this->getJson($setup['url'])->assertOk()->json('data');
    expect($data['phase_label'])->toBe($phase);
    expect($data['stage'] === null)->toBe($phase !== null);
    expect($data['dates']['sowing']['day_label'])->toBe($dayLabel);
    expect($data['dates']['expected_harvest']['in_label'])->toBe($harvest);
})->with([
    'before sowing' => ['2026-10-25', 'Before sowing', '7 days to sowing', 'in about 107 days'],
    'sowing day' => ['2026-11-01', 'No growth stage today', 'Sowing day', 'in about 100 days'],
    'between stage windows' => ['2026-11-10', 'No growth stage today', 'Day 9 after sowing', 'in about 91 days'],
    'inside a stage' => ['2026-11-24', null, 'Day 23 after sowing', 'in about 77 days'],
    'harvest window open' => ['2027-02-20', 'No growth stage today', 'Day 111 after sowing', 'Harvest window is open'],
    'after harvest' => ['2027-03-02', 'After harvest', 'Day 121 after sowing', 'Harvest window has passed'],
]);

test('Crop Details is owner-scoped, needs the action on the template and stays readable for completed crops', function () {
    $context = cropTimelineContext();
    $setup = cropDetailsTimeline($this, $context);
    $without = cropTimelineActivity($setup['id'], $setup['templates']['before']);

    $this->getJson("/api/account/crop-activities/{$without->id}/smart-actions/crop-details")
        ->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->getJson('/api/account/crop-activities/999999/smart-actions/crop-details')->assertNotFound();

    FarmCropCycle::query()->whereKey($setup['id'])->update(['status' => 'completed']);
    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.cycle.status', 'completed')
        ->assertJsonPath('data.cycle.status_label', 'Completed')->assertJsonPath('data.cycle.can_edit', false);

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson($setup['url'])->assertNotFound();
});

test('the first note starts an activity, complete and reopen follow the status rules, and deleting notes never reverts', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $stage = cropTimelineActivity($id, $templates['stage']);
    $harvest = cropTimelineActivity($id, $templates['harvest']);

    $created = $this->postJson("/api/account/crop-activities/{$stage->id}/notes", ['note' => '  First watering done.  ', 'note_date' => '2026-11-23'])
        ->assertCreated()->assertJsonPath('data.activity.status', 'in_progress')->assertJsonPath('data.activity.records_total', 1)
        ->assertJsonPath('data.activity.record_types_remaining', 0)->assertJsonPath('data.activity.notes.0.text', 'First watering done.')
        ->assertJsonPath('data.activity.status_line', 'Status: In progress · since 24 Nov')->assertJsonPath('data.section.key', 'growth_stage:'.$context['stage']->id);
    $this->patchJson("/api/account/crop-activities/{$stage->id}/status", ['action' => 'complete'])->assertOk()
        ->assertJsonPath('data.activity.status', 'completed')->assertJsonPath('data.activity.time_state', 'done')
        ->assertJsonPath('data.activity.last_tile.key', 'completed_on')->assertJsonPath('data.stats.completed', 1)
        ->assertJsonPath('data.section.done_count', 1);
    $this->patchJson("/api/account/crop-activities/{$stage->id}/status", ['action' => 'reopen'])->assertOk()
        ->assertJsonPath('data.activity.status', 'in_progress')->assertJsonPath('data.activity.completed_at_label', null);
    $this->deleteJson('/api/account/crop-activity-notes/'.$created->json('data.activity.notes.0.id'))->assertOk()
        ->assertJsonPath('data.activity.status', 'in_progress')->assertJsonPath('data.activity.records_total', 0);

    // Completing early is allowed; reopening without records returns to pending.
    $this->patchJson("/api/account/crop-activities/{$harvest->id}/status", ['action' => 'complete'])->assertOk()->assertJsonPath('data.activity.status', 'completed');
    $this->patchJson("/api/account/crop-activities/{$harvest->id}/status", ['action' => 'reopen'])->assertOk()
        ->assertJsonPath('data.activity.status', 'pending');
    $this->assertDatabaseHas('farm_crop_activities', ['id' => $harvest->id, 'started_at' => null, 'completed_at' => null]);
    $this->patchJson("/api/account/crop-activities/{$harvest->id}/status", ['action' => 'archive'])->assertUnprocessable()->assertJsonValidationErrors('action');
});

test('information activities reject status changes and notes never give them a status', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $info = cropTimelineActivity($id, $templates['info']);

    $this->patchJson("/api/account/crop-activities/{$info->id}/status", ['action' => 'complete'])->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->postJson("/api/account/crop-activities/{$info->id}/notes", ['note' => 'Read it', 'note_date' => '2026-11-24'])->assertCreated()
        ->assertJsonPath('data.activity.status', null);
    $this->assertDatabaseHas('farm_crop_activities', ['id' => $info->id, 'status' => 'pending', 'started_at' => null]);
});

test('validates notes as plain text up to 1000 characters dated today or earlier', function (array $payload, string $field) {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();

    $this->postJson('/api/account/crop-activities/'.cropTimelineActivity($id, $templates['stage'])->id.'/notes', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('farm_crop_activity_notes', 0);
})->with([
    'empty' => [['note' => '   ', 'note_date' => '2026-11-24'], 'note'],
    'too long' => [['note' => str_repeat('a', 1001), 'note_date' => '2026-11-24'], 'note'],
    'future date' => [['note' => 'Later', 'note_date' => '2026-11-25'], 'note_date'],
    'invalid date' => [['note' => 'Later', 'note_date' => '24-11-2026'], 'note_date'],
]);

test('reschedules only this activity, keeps planned dates for reset and enforces the flags', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $before = cropTimelineActivity($id, $templates['before']);
    $stage = cropTimelineActivity($id, $templates['stage']);

    $this->patchJson("/api/account/crop-activities/{$before->id}/schedule", ['start_date' => '2026-11-26', 'end_date' => '2026-11-25'])
        ->assertUnprocessable()->assertJsonValidationErrors('end_date');
    $this->patchJson("/api/account/crop-activities/{$before->id}/schedule", ['start_date' => '2026-11-24', 'end_date' => '2026-11-28'])->assertOk()
        ->assertJsonPath('data.activity.is_rescheduled', true)->assertJsonPath('data.activity.time_state', 'due')
        ->assertJsonPath('data.activity.planned_start_date', '2026-10-22')->assertJsonPath('data.stats.late', 0);
    $moved = collect($this->getJson("/api/account/farm-crops/$id/timeline")->json('data.sections'))->pluck('activities')->flatten(1)
        ->firstWhere('id', $before->id);
    expect($moved['when_label'])->toStartWith('Rescheduled ·');
    $this->patchJson("/api/account/crop-activities/{$before->id}/schedule", ['reset' => true])->assertOk()
        ->assertJsonPath('data.activity.is_rescheduled', false)->assertJsonPath('data.activity.start_date', '2026-10-22');

    $this->patchJson("/api/account/crop-activities/{$stage->id}/schedule", ['start_date' => '2026-11-24', 'end_date' => '2026-11-28'])
        ->assertUnprocessable()->assertJsonValidationErrors('start_date');
    $this->patchJson("/api/account/crop-activities/{$before->id}/status", ['action' => 'complete'])->assertOk();
    $this->patchJson("/api/account/crop-activities/{$before->id}/schedule", ['reset' => true])->assertUnprocessable();
});

test('the ready alert shows once until it is marked seen', function () {
    $context = cropTimelineContext();
    cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);

    $this->postJson("/api/account/farm-crops/$id/timeline/alert-seen")->assertOk();
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk()->assertJsonPath('data.alert.show', true);
    $this->getJson("/api/account/farm-crops/$id/timeline")->assertJsonPath('data.alert.show', true);
    $this->postJson("/api/account/farm-crops/$id/timeline/alert-seen")->assertOk()->assertJsonPath('data.alert.show', false);
    $this->getJson("/api/account/farm-crops/$id/timeline")->assertJsonPath('data.alert.show', false);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk()->assertJsonPath('data.alert.show', false);
});

test('the crop list and detail report whether a timeline exists', function () {
    $context = cropTimelineContext();
    cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);

    $this->getJson('/api/account/farm-crops?status=active')->assertOk()->assertJsonPath('data.0.has_timeline', false);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $this->getJson('/api/account/farm-crops?status=active')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.has_timeline', true);
    $this->getJson("/api/account/farm-crops/$id")->assertOk()->assertJsonPath('data.timeline_generated', true)->assertJsonPath('data.has_timeline', true);
});

test('an active crop keeps its farm crop variety and season while the sowing date stays editable', function (string $field) {
    $context = cropTimelineContext();
    $id = cropTimelineActiveCrop($this, $context);
    $changes = [
        'crop_variety_id' => fn () => CropVariety::factory()->for($context['crop'])->withNames('Other', 'अन्य')->create(['is_active' => true])->id,
        'crop_id' => fn () => Crop::factory()->published('Mustard', 'सरसों')->create()->id,
        'season_id' => fn () => Season::factory()->withNames('Kharif', 'खरीफ')->create(['is_active' => true])->id,
        'farm_id' => fn () => Farm::factory()->for($context['user'])->inDistrict($context['district'])->create(['area' => '3.000', 'area_unit' => 'hectare'])->id,
    ];

    $this->putJson("/api/account/farm-crops/$id/step-1", [...cropManagerSelection($context), $field => $changes[$field](), 'revision' => 3])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('farm_crop_edit_drafts', 0);
})->with(['crop_variety_id', 'crop_id', 'season_id', 'farm_id']);

test('changing the sowing date of an active crop moves its timeline dates and keeps rescheduled activities and statuses', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $before = cropTimelineActivity($id, $templates['before']);
    $stage = cropTimelineActivity($id, $templates['stage']);
    $this->patchJson("/api/account/crop-activities/{$before->id}/schedule", ['start_date' => '2026-11-24', 'end_date' => '2026-11-28'])->assertOk();
    $this->patchJson("/api/account/crop-activities/{$stage->id}/status", ['action' => 'complete'])->assertOk();

    $this->putJson("/api/account/farm-crops/$id/step-1", [...cropManagerSelection($context), 'sowing_date' => '2026-11-08', 'revision' => 3])->assertOk();
    // Pending edits do not touch the live timeline.
    expect(cropTimelineActivity($id, $templates['stage'])->start_date->toDateString())->toBe('2026-11-21');
    $this->postJson("/api/account/farm-crops/$id/finalize", ['revision' => 4])->assertOk()->assertJsonPath('data.timeline_generated', true);

    $stage->refresh();
    expect([$stage->planned_start_date->toDateString(), $stage->start_date->toDateString(), $stage->end_date->toDateString(), $stage->status])
        ->toBe(['2026-11-28', '2026-11-28', '2026-12-23', 'completed']);
    $before->refresh();
    expect([$before->planned_start_date->toDateString(), $before->start_date->toDateString(), $before->end_date->toDateString()])
        ->toBe(['2026-10-29', '2026-11-24', '2026-11-28']);
    $this->assertDatabaseCount('farm_crop_activities', 4);
    $growth = collect($this->getJson("/api/account/farm-crops/$id/timeline")->json('data.sections'))->firstWhere('type', 'growth_stage');
    expect($growth['stage']['range_label'])->toBe('20–45 days after sowing · 28 Nov – 23 Dec 2026');
});

test('a cancelled crop can be deleted permanently with its timeline activities and notes', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['stage']);
    $this->postJson("/api/account/crop-activities/{$activity->id}/notes", ['note' => 'Wrong crop', 'note_date' => '2026-11-24'])->assertCreated();

    // The first delete cancels the active crop and keeps its history.
    $this->deleteJson("/api/account/farm-crops/$id")->assertOk();
    $this->assertDatabaseHas('farm_crop_cycles', ['id' => $id, 'status' => 'cancelled']);
    $this->assertDatabaseCount('farm_crop_activities', 4);

    $other = User::factory()->create()->createToken('other', ['frontend'])->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($other)->deleteJson("/api/account/farm-crops/$id")->assertNotFound();
    $this->assertDatabaseHas('farm_crop_cycles', ['id' => $id]);

    app('auth')->forgetGuards();
    $this->withToken($context['user']->createToken('owner', ['frontend'])->plainTextToken)
        ->deleteJson("/api/account/farm-crops/$id")->assertOk();
    $this->assertDatabaseMissing('farm_crop_cycles', ['id' => $id]);
    $this->assertDatabaseCount('farm_crop_activities', 0);
    $this->assertDatabaseCount('farm_crop_activity_notes', 0);
    $this->getJson("/api/account/farm-crops/$id/timeline")->assertNotFound();
});

test('completed crops stay in history and cannot be deleted', function () {
    $context = cropTimelineContext();
    $id = cropTimelineActiveCrop($this, $context);
    FarmCropCycle::query()->whereKey($id)->update(['status' => 'completed']);

    $this->deleteJson("/api/account/farm-crops/$id")->assertConflict();
    $this->assertDatabaseHas('farm_crop_cycles', ['id' => $id, 'status' => 'completed']);
});

test('returns activity labour records and refreshes counts after creation and deletion', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $templates['stage']->update(['allow_notes' => true, 'allow_expenses' => true, 'allow_labour' => true, 'allow_attachments' => true]);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['stage']);
    $empty = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))
        ->pluck('activities')->flatten(1)->firstWhere('id', $activity->id);
    expect($empty['labours'])->toBe([])->and($empty['records']['labour'])->toBe(0)
        ->and($empty['record_types_remaining'])->toBe(4);
    $this->postJson("/api/account/crop-activities/{$activity->id}/notes", ['note' => 'Harvest', 'note_date' => '2026-11-23'])->assertCreated();
    $contact = LabourContact::factory()->for($context['user'])->create(['name' => 'Ramesh']);
    $created = $this->postJson('/api/account/farm-crop-labours', [
        'farm_crop_cycle_id' => $id, 'activity_id' => $activity->id, 'labour_contact_id' => $contact->id,
        'work_date' => '2026-11-22', 'amount' => '5000.00', 'payment_date' => '2026-11-23', 'notes' => 'Harvesting completed',
    ])->assertCreated()->json('data');
    $data = $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data');
    $activities = collect($data['sections'])->pluck('activities')->flatten(1);
    $result = $activities->firstWhere('id', $activity->id);
    expect($result['records'])->toBe(['notes' => 1, 'expenses' => 1, 'labour' => 1, 'photos' => 0])
        ->and($result['records_total'])->toBe(3)->and($result['record_types_remaining'])->toBe(1)
        ->and($result['labours'])->toBe([$created])
        ->and($result['expenses'][0]['id'])->toBe($created['farm_crop_expense_id'])
        ->and($result['notes'][0]['text'])->toBe('Harvest');
    $keys = array_keys($result);
    expect(array_search('labours', $keys))->toBe(array_search('expenses', $keys) + 1)
        ->and(array_search('photos', $keys))->toBe(array_search('labours', $keys) + 1)
        ->and(array_search('smart_actions', $keys))->toBe(array_search('photos', $keys) + 1);
    foreach ($activities->where('id', '!=', $activity->id) as $other) {
        expect($other['labours'])->toBe([])->and($other['records']['labour'])->toBe(0);
    }
    $this->deleteJson('/api/account/farm-crop-labours/'.$created['id'])->assertOk();
    $after = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))
        ->pluck('activities')->flatten(1)->firstWhere('id', $activity->id);
    expect($after['labours'])->toBe([])->and($after['records']['labour'])->toBe(0)
        ->and($after['records']['expenses'])->toBe(0)->and($after['records_total'])->toBe(1)
        ->and($after['record_types_remaining'])->toBe(3)
        ->and($after['expenses'])->toBe([])
        ->and($after['status'])->toBe($result['status']);
    $this->assertDatabaseHas('farm_crop_cycles', ['id' => $id, 'status' => 'active']);
});

test('loads labour contacts payments and attachments in batches and respects disabled record flags', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    foreach ($templates as $template) {
        $template->update(['allow_notes' => false, 'allow_expenses' => false, 'allow_labour' => false, 'allow_attachments' => false]);
    }
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activities = FarmCropActivity::query()->where('farm_crop_cycle_id', $id)->orderBy('id')->get();
    $contact = LabourContact::factory()->for($context['user'])->create();
    $first = FarmCropLabour::factory()->create([
        'farm_crop_cycle_id' => $id, 'activity_id' => $activities[0]->id, 'labour_contact_id' => $contact->id,
    ]);
    $first->expense->update(['activity_id' => $activities[0]->id]);
    $first->expense->attachments()->create(['image' => 'receipt.pdf', 'sort_order' => 0]);
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk();
        $before = count(DB::getQueryLog());
        foreach ($activities as $activity) {
            $labour = FarmCropLabour::factory()->create([
                'farm_crop_cycle_id' => $id, 'activity_id' => $activity->id, 'labour_contact_id' => $contact->id,
            ]);
            $labour->expense->update(['activity_id' => $activity->id]);
        }
        DB::flushQueryLog();
        $response = $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk();
        expect(count(DB::getQueryLog()))->toBe($before);
        $results = collect($response->json('data.sections'))->pluck('activities')->flatten(1);
        foreach ($results as $result) {
            expect($result['record_types_remaining'])->toBe(0);
        }
        $result = $results->firstWhere('id', $activities[0]->id);
        expect($result['records']['labour'])->toBe(2)->and($result['labours'])->toHaveCount(2)
            ->and($result['labours'][0]['labour_contact']['id'])->toBe($contact->id);
        $withAttachment = collect($result['labours'])->firstWhere('id', $first->id);
        expect($withAttachment['expense']['attachments'])->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('excludes crop level and mismatched cycle labour records from activities', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['stage']);
    FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $id]);
    $otherCycle = FarmCropCycle::factory()->create();
    FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $otherCycle->id, 'activity_id' => $activity->id]);
    $results = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))
        ->pluck('activities')->flatten(1);
    foreach ($results as $result) {
        expect($result['labours'])->toBe([])->and($result['records']['labour'])->toBe(0);
    }
    $otherToken = User::factory()->create()->createToken('other', ['frontend'])->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($otherToken)->getJson("/api/account/farm-crops/$id/timeline")->assertNotFound();
});

test('returns ordered photo resources and refreshes counts after batch upload and individual deletion', function () {
    Storage::fake('expense-attachments');
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $templates['stage']->update(['allow_notes' => false, 'allow_expenses' => false, 'allow_labour' => false, 'allow_attachments' => true]);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['stage']);
    $empty = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))->pluck('activities')->flatten(1);
    foreach ($empty as $item) {
        expect($item['photos'])->toBe([])->and($item['records']['photos'])->toBe(0);
    }
    expect($empty->firstWhere('id', $activity->id)['record_types_remaining'])->toBe(1);
    $created = $this->post('/api/account/farm-crop-photos', [
        'farm_crop_cycle_id' => $id, 'activity_id' => $activity->id,
        'photos' => [
            ['image' => UploadedFile::fake()->image('older.jpg'), 'photo_date' => '2026-11-22'],
            ['image' => UploadedFile::fake()->image('newer.jpg'), 'photo_date' => '2026-11-23', 'notes' => 'Healthy plants'],
            ['image' => UploadedFile::fake()->image('latest.jpg'), 'photo_date' => '2026-11-23', 'notes' => 'Growth'],
        ],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $result = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))->pluck('activities')->flatten(1)->firstWhere('id', $activity->id);
    expect($result['photos'])->toBe([$created[2], $created[1], $created[0]])
        ->and($result['records']['photos'])->toBe(3)->and($result['records_total'])->toBe(3)
        ->and($result['record_types_remaining'])->toBe(0)->and($result['status'])->toBe('pending');
    $keys = array_keys($result);
    expect(array_search('photos', $keys))->toBe(array_search('labours', $keys) + 1);
    $this->deleteJson('/api/account/farm-crop-photos/'.$created[2]['id'])->assertOk();
    $after = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))->pluck('activities')->flatten(1)->firstWhere('id', $activity->id);
    expect($after['records']['photos'])->toBe(2)->and($after['records_total'])->toBe(2)->and($after['photos'])->toHaveCount(2);
    foreach ([$created[0], $created[1]] as $photo) {
        $this->deleteJson('/api/account/farm-crop-photos/'.$photo['id'])->assertOk();
    }
    $last = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))->pluck('activities')->flatten(1)->firstWhere('id', $activity->id);
    expect($last['photos'])->toBe([])->and($last['records']['photos'])->toBe(0)
        ->and($last['records_total'])->toBe(0)->and($last['record_types_remaining'])->toBe(1);
});

test('scopes timeline photos to their cycle and activity and excludes expense attachments', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activity = cropTimelineActivity($id, $templates['stage']);
    FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $id]);
    $otherCycle = FarmCropCycle::factory()->create();
    FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $otherCycle->id, 'activity_id' => $activity->id]);
    $expense = FarmCropExpense::query()->create(['farm_crop_cycle_id' => $id, 'activity_id' => $activity->id, 'expense_category' => 'seeds', 'amount' => 10, 'expense_date' => '2026-11-23']);
    $expense->attachments()->create(['image' => 'receipt.jpg', 'sort_order' => 0]);
    $results = collect($this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()->json('data.sections'))->pluck('activities')->flatten(1);
    foreach ($results as $result) {
        expect($result['photos'])->toBe([])->and($result['records']['photos'])->toBe(0);
    }
    $result = $results->firstWhere('id', $activity->id);
    expect($result['records_total'])->toBe(1)->and($result['expenses'][0]['attachments'])->toHaveCount(1);
});

test('loads historical photos in one batch without accessing physical images', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    foreach ($templates as $template) {
        $template->update(['allow_notes' => false, 'allow_expenses' => false, 'allow_labour' => false, 'allow_attachments' => false]);
    }
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $activities = FarmCropActivity::query()->where('farm_crop_cycle_id', $id)->get();
    FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $id, 'activity_id' => $activities[0]->id]);
    Storage::shouldReceive('disk')->with(config('filesystems.expense_attachments_disk'))->never();
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk();
        $before = count(DB::getQueryLog());
        foreach ($activities as $activity) {
            FarmCropPhoto::factory()->count(3)->create(['farm_crop_cycle_id' => $id, 'activity_id' => $activity->id]);
        }
        DB::flushQueryLog();
        $response = $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk();
        expect(count(DB::getQueryLog()))->toBe($before);
        $results = collect($response->json('data.sections'))->pluck('activities')->flatten(1);
        foreach ($results as $result) {
            expect($result['photos'])->not->toBeEmpty()->and($result['record_types_remaining'])->toBe(0);
        }
        expect($results->firstWhere('id', $activities[0]->id)['records']['photos'])->toBe(4);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('totals all crop expenses including crop level and linked labour payments once', function () {
    $context = cropTimelineContext();
    $templates = cropTimelineStandardTemplates($context);
    $id = cropTimelineActiveCrop($this, $context);
    $this->postJson("/api/account/farm-crops/$id/timeline/generate")->assertOk();
    $pending = cropTimelineActivity($id, $templates['before']);
    $completed = cropTimelineActivity($id, $templates['stage']);
    $completed->update(['status' => 'completed']);
    foreach ([[$pending->id, '1000.10'], [$completed->id, '2000.20'], [null, '999.70']] as [$activityId, $amount]) {
        FarmCropExpense::query()->create(['farm_crop_cycle_id' => $id, 'activity_id' => $activityId,
            'expense_category' => 'seeds', 'amount' => $amount, 'expense_date' => '2026-11-23']);
    }
    $labourExpense = FarmCropExpense::query()->create(['farm_crop_cycle_id' => $id, 'activity_id' => $completed->id,
        'expense_category' => 'labour', 'amount' => '500.00', 'expense_date' => '2026-11-23']);
    FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $id, 'activity_id' => $completed->id,
        'farm_crop_expense_id' => $labourExpense->id]);
    $otherCycle = FarmCropCycle::factory()->for($context['farm'])->create();
    FarmCropExpense::query()->create(['farm_crop_cycle_id' => $otherCycle->id,
        'expense_category' => 'seeds', 'amount' => '9000.00', 'expense_date' => '2026-11-23']);
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()
            ->assertJsonPath('data.stats.total_expenses', '4500.00')
            ->assertJsonPath('data.stats.completed', 1);
        $aggregates = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'sum(')
            && str_contains($query['query'], 'farm_crop_expenses'));
        expect($aggregates)->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('serializes crop expense totals with two decimal places before a timeline exists', function (array $amounts, string $expected) {
    $context = cropTimelineContext();
    $id = cropTimelineActiveCrop($this, $context);
    foreach ($amounts as $amount) {
        FarmCropExpense::query()->create(['farm_crop_cycle_id' => $id,
            'expense_category' => 'seeds', 'amount' => $amount, 'expense_date' => '2026-11-23']);
    }
    $this->getJson("/api/account/farm-crops/$id/timeline")->assertOk()
        ->assertJsonPath('data.stats.total_expenses', $expected)
        ->assertJsonPath('data.stats.activities', 0);
})->with([
    'no expenses' => [[], '0.00'],
    'fractional amounts' => [['0.10', '0.20'], '0.30'],
    'large amounts and cents' => [['9999999999.99', '0.01'], '10000000000.00'],
]);
