<?php

use App\Models\ActivityCategory;
use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmSoilAssessment;
use App\Models\FarmSoilAssessmentDraft;
use App\Models\FarmSoilProfile;
use App\Models\KnowledgeSource;
use App\Models\User;
use App\Services\SoilAssessment\SoilContextService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../FarmCropFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
});

/** A Before Sowing "Soil and Field Assessment" template offering the given smart actions. */
function soilAssessmentTemplate(array $context, array $smartActions = ['soil_assessment', 'weather_forecast']): CropActivityTemplate
{
    $category = ActivityCategory::factory()->withNames('Soil', 'मिट्टी')->create(['is_active' => true, 'icon' => 'ShovelIcon']);
    $template = CropActivityTemplate::factory()->for($context['crop'], 'crop')->for($category, 'category')
        ->withTitles('Soil and Field Assessment', 'मिट्टी और खेत का आकलन')
        ->create(['season_scope' => 'all', 'is_active' => true, 'schedule_type' => 'before_sowing',
            'start_offset_days' => 2, 'end_offset_days' => 10, 'smart_actions' => $smartActions]);
    $template->knowledgeSources()->sync([KnowledgeSource::factory()->active()->create()->id]);

    return $template;
}

/** An active crop (manual 1 ha area, no boundary) with a generated timeline. */
function soilAssessmentCrop(TestCase $test, array $context, CropActivityTemplate $template): array
{
    $ready = cropManagerReady($test, $context);
    $test->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();
    $test->postJson("/api/account/farm-crops/{$ready['id']}/timeline/generate")->assertOk();

    return soilAssessmentActivity($ready['id'], $template);
}

function soilAssessmentActivity(int $cycleId, CropActivityTemplate $template): array
{
    $activity = FarmCropActivity::query()->where('farm_crop_cycle_id', $cycleId)->where('crop_activity_template_id', $template->id)->firstOrFail();

    return ['cycle_id' => $cycleId, 'activity' => $activity, 'url' => "/api/account/crop-activities/{$activity->id}/smart-actions/soil-assessment"];
}

/**
 * A second active crop on the same farm, copied from the first. The crop wizard only allows several
 * active crops on a mapped farm, which these tests set up directly.
 */
function soilAssessmentSecondCrop(TestCase $test, array $setup): array
{
    $copy = FarmCropCycle::query()->findOrFail($setup['cycle_id'])->replicate();
    $copy->forceFill(['creation_key' => (string) Str::uuid(), 'timeline_generated_at' => null, 'timeline_alert_seen_at' => null])->save();
    $test->postJson("/api/account/farm-crops/{$copy->id}/timeline/generate")->assertOk();

    return soilAssessmentActivity($copy->id, $setup['template']);
}

function soilAssessmentSetup(TestCase $test, array $smartActions = ['soil_assessment', 'weather_forecast']): array
{
    // Each setup signs in its own new farmer.
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $template = soilAssessmentTemplate($context, $smartActions);

    return [...$context, 'template' => $template, ...soilAssessmentCrop($test, $context, $template)];
}

/** Starts a draft and saves the given answers (step => answer|null for skip); returns the draft payload. */
function soilAssessmentAnswer(TestCase $test, string $url, array $answers): array
{
    $draft = $test->postJson("$url/drafts")->assertSuccessful()->json('data');
    foreach ($answers as $step => $answer) {
        $body = $answer === null ? ['status' => 'skipped'] : ['status' => 'answered', 'answer' => $answer];
        $draft = $test->putJson("$url/drafts/{$draft['id']}/steps/$step", [...$body, 'revision' => $draft['revision']])->assertOk()->json('data');
    }

    return $draft;
}

function soilAssessmentFull(): array
{
    return [1 => 'loamy', 2 => 'black', 3 => 'retains_moisture', 4 => 'good', 5 => 'moist', 6 => ['waterlogging', 'soil_compaction']];
}

/** Draws the same square boundary on a crop (and optionally the farm) directly; SQLite stores the GeoJSON as text. */
function soilAssessmentBoundary(int $cycleId, ?int $farmId = null, string $source = 'manual'): void
{
    $json = json_encode(cropManagerPolygon(), JSON_THROW_ON_ERROR);
    DB::table('farm_crop_cycles')->where('id', $cycleId)->update(['boundary' => $json, 'boundary_source' => $source]);
    if ($farmId !== null) {
        // A mapped farm also carries its measured area (enforced by the farms constraints).
        DB::table('farms')->where('id', $farmId)->update(['boundary' => $json, 'boundary_source' => 'manual',
            'actual_area' => '4.900', 'actual_area_unit' => 'hectare']);
    }
}

test('the read payload starts a new assessment with the 6 questions and 64 options in order', function () {
    $setup = soilAssessmentSetup($this);

    $data = $this->getJson($setup['url'])->assertOk()->assertJsonPath('message', 'Soil assessment retrieved successfully.')->json('data');
    expect($data['state'])->toBe('new');
    expect($data['activity'])->toBe(['id' => $setup['activity']->id, 'title' => 'Soil and Field Assessment']);
    $crop = $setup['crop']->load('translations')->translatedName();
    expect($data['subtitle'])->toBe("For Soil and Field Assessment · $crop · {$setup['farm']->name} 1 Hectare");
    expect($data['permissions'])->toBe(['can_edit' => true, 'read_only_message' => null]);
    expect($data['context']['area'])->toBe(['scope' => 'crop_area', 'label' => 'Crop area', 'size_label' => '1 Hectare']);
    expect($data['draft'])->toBeNull();
    expect($data['saved'])->toBeNull();
    expect($data['previous'])->toBeNull();
    expect($data['history'])->toBe(['available' => false, 'count' => 0]);
    expect($data['photo_rules'])->toBe(['max_files' => 5, 'max_size_kb' => 5120, 'extensions' => ['jpg', 'jpeg', 'png', 'webp']]);
    expect(array_column($data['questions'], 'field'))->toBe(['soil_texture', 'soil_color', 'water_behavior', 'crop_performance', 'soil_moisture', 'soil_problems']);
    expect(array_map(fn (array $question): int => count($question['options']), $data['questions']))->toBe([14, 12, 7, 7, 8, 16]);
    // Loam, Clay and Sand keep the codes of the earlier Loamy, Clayey and Sandy Soil options.
    expect(array_column($data['questions'][0]['options'], 'code'))->toBe(['loamy', 'silt', 'silty_clay_loam', 'silty_clay', 'loamy_sand',
        'clay_loam', 'clayey', 'sandy_loam', 'sandy_clay', 'sandy_clay_loam', 'silt_loam', 'sandy', 'other', 'unknown']);
    expect(array_slice($data['questions'][1]['options'], -2))->toBe([
        ['code' => 'other', 'label' => 'Other', 'other_label' => 'अन्य', 'image' => 'soil_color_other'],
        ['code' => 'unknown', 'label' => "Don't Know", 'other_label' => 'पता नहीं', 'image' => 'soil_color_unknown']]);
    expect($data['questions'][0]['options'][0])->toBe(['code' => 'loamy', 'label' => 'Loam', 'other_label' => 'दोमट मिट्टी', 'image' => 'soil_texture_loamy']);
    expect($data['questions'][0]['question'])->toBe('What type of soil do you have on your farm?');
    expect($data['questions'][0])->toMatchArray(['other_title' => 'मिट्टी का प्रकार', 'other_question' => 'आपके खेत की मिट्टी कैसी है?', 'other_confirmation' => null]);
    expect($data['questions'][4]['other_confirmation'])->toBe('क्या अभी भी मिट्टी में इतनी ही नमी है?');
    expect($data['questions'][4]['confirmation'])->toBe('Is the moisture still the same?');
    expect($data['questions'][5])->toMatchArray(['mode' => 'multiple', 'exclusive_codes' => ['no_problem', 'unknown']]);
    expect(array_column($data['questions'][5]['options'], 'code'))->toBe(['soil_compaction', 'surface_white_crust', 'waterlogging',
        'soil_erosion', 'stony_soil', 'surface_crusting', 'deep_cracks', 'excessive_stickiness', 'hard_clods', 'shallow_soil',
        'subsoil_hardpan', 'excessive_dust', 'soil_debris', 'other', 'no_problem', 'unknown']);
    expect(array_column($data['questions'][3]['options'], 'label'))->toBe(['Excellent', 'Good', 'Average', 'Slow Growth', 'Poor', 'Uneven Growth', 'Unknown']);
    // Retired options are no longer offered.
    $codes = collect($data['questions'])->mapWithKeys(fn (array $question): array => [$question['field'] => array_column($question['options'], 'code')]);
    expect($codes['soil_color'])->not->toContain('white_gray');
    expect($codes['crop_performance'])->not->toContain('first_crop');

    $hindi = $this->getJson($setup['url'], ['X-Locale' => 'hi'])->assertOk()->json('data');
    expect($hindi['questions'][0]['question'])->toBe('आपके खेत की मिट्टी कैसी है?');
    expect($hindi['questions'][1]['options'][4])->toMatchArray(['label' => 'लाल-भूरी मिट्टी', 'other_label' => 'Reddish Brown']);
    expect(array_column($hindi['questions'], 'title'))->toBe(['मिट्टी का प्रकार', 'मिट्टी का रंग', 'मिट्टी में पानी का व्यवहार', 'फसल की बढ़वार', 'मिट्टी की नमी', 'मिट्टी की समस्याएँ']);
    expect($hindi['questions'][0]['other_title'])->toBe('Soil Type');
    expect($hindi['context']['area']['label'])->toBe('फसल क्षेत्र');
});

test('another farmer gets 404 and a template without the action gets 422', function () {
    $setup = soilAssessmentSetup($this);
    $without = soilAssessmentSetup($this, ['crop_details']);

    $this->getJson($without['url'])->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->postJson("{$without['url']}/drafts")->assertUnprocessable();

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson($setup['url'])->assertNotFound();
    $this->postJson("{$setup['url']}/drafts")->assertNotFound();
    $this->getJson("{$setup['url']}/history")->assertNotFound();
});

test('starting a draft is idempotent and only one open draft per activity can exist', function () {
    $setup = soilAssessmentSetup($this);

    $first = $this->postJson("{$setup['url']}/drafts")->assertCreated()->assertJsonPath('message', 'Soil assessment started.')->json('data');
    $again = $this->postJson("{$setup['url']}/drafts")->assertOk()->assertJsonPath('message', 'Soil assessment resumed.')->json('data');
    expect($again['id'])->toBe($first['id']);
    expect($first)->toMatchArray(['state' => 'in_progress', 'revision' => 1, 'current_step' => 1, 'can_review' => false, 'can_finalize' => false]);
    expect(array_column($first['steps'], 'state'))->toBe(array_fill(0, 6, 'not_visited'));
    $this->assertDatabaseCount('farm_soil_assessment_drafts', 1);

    // The unique open slot is what keeps concurrent starts to one draft.
    expect(fn () => FarmSoilAssessmentDraft::query()->forceCreate(['farm_crop_activity_id' => $setup['activity']->id,
        'active_slot' => 1, 'payload' => []]))->toThrow(UniqueConstraintViolationException::class);
    // Opening, reading and starting never record usage.
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
});

function soilAssessmentFinalize(TestCase $test, string $url, array $draft): int
{
    return $test->postJson("$url/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()->json('data.soil_assessment.id');
}

test('each step accepts only its own options and Soil Problems stores [], ["unknown"] or NULL', function () {
    $setup = soilAssessmentSetup($this);
    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $step = function (int $step, array $body, array $headers = []) use (&$draft, $setup) {
        return $this->putJson("{$setup['url']}/drafts/{$draft['id']}/steps/$step", [...$body, 'revision' => $draft['revision']], $headers);
    };
    $stored = fn (): mixed => FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->payload['answers']['soil_problems'];

    $step(1, ['status' => 'answered', 'answer' => 'black'])->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'Choose one of the listed options.']);
    $step(1, ['status' => 'answered', 'answer' => 'black'], ['X-Locale' => 'hi'])->assertJsonValidationErrors(['answer' => 'सूची में से कोई विकल्प चुनें।']);
    $step(1, ['status' => 'answered'])->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'Choose an answer or skip this question.']);
    $step(1, ['status' => 'skipped', 'answer' => 'loamy'])->assertUnprocessable()->assertJsonValidationErrors('answer');
    $step(1, ['status' => 'skipped', 'reused_previous' => true])->assertUnprocessable()->assertJsonValidationErrors('reused_previous');
    $step(1, ['status' => 'answered', 'answer' => 'loamy', 'condition_confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('condition_confirmed');
    $step(6, ['status' => 'answered', 'answer' => ['no_problem', 'waterlogging']])->assertUnprocessable()
        ->assertJsonValidationErrors(['answer' => '"No Problem" cannot be combined with other problems.']);
    $step(6, ['status' => 'answered', 'answer' => ['other', 'unknown']])->assertUnprocessable()->assertJsonValidationErrors('answer');
    $step(6, ['status' => 'answered', 'answer' => ['waterlogging', 'waterlogging']])->assertUnprocessable()->assertJsonValidationErrors(['answer.1' => 'Choose each problem only once.']);
    $step(6, ['status' => 'answered', 'answer' => []])->assertUnprocessable()->assertJsonValidationErrors('answer');
    $step(6, ['status' => 'answered', 'answer' => 'waterlogging'])->assertUnprocessable()->assertJsonValidationErrors('answer');
    $this->putJson("{$setup['url']}/drafts/{$draft['id']}/steps/7", ['revision' => 1, 'status' => 'skipped'])->assertNotFound();
    expect(FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->revision)->toBe(1);

    $draft = $step(6, ['status' => 'answered', 'answer' => ['no_problem']])->assertOk()->assertJsonPath('message', 'Answer saved.')->json('data');
    expect($stored())->toBe([]);
    expect($draft['steps'][5]['answer'])->toBe(['value' => ['no_problem'], 'label' => 'No Problem', 'other_label' => 'कोई समस्या नहीं']);
    $draft = $step(6, ['status' => 'answered', 'answer' => ['unknown']])->assertOk()->json('data');
    expect($stored())->toBe(['unknown']);
    $draft = $step(6, ['status' => 'skipped'])->assertOk()->json('data');
    expect($stored())->toBeNull();
    $draft = $step(6, ['status' => 'answered', 'answer' => ['stony_soil', 'soil_compaction']])->assertOk()->json('data');
    // Stored in option order, so equal answers compare equal.
    expect($stored())->toBe(['soil_compaction', 'stony_soil']);
    expect($draft['steps'][5]['answer']['label'])->toBe('Hard Soil, Excessive Stones / Gravel');
});

test('next, skip and checkpoints are saved and GET resumes the open draft at its step', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'sandy', 2 => null]);
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    expect($draft)->toMatchArray(['current_step' => 3, 'revision' => 3, 'step_label' => 'Step 3 of 7', 'can_review' => false]);
    expect(array_column($draft['steps'], 'state'))->toBe(['answered', 'skipped', 'not_visited', 'not_visited', 'not_visited', 'not_visited']);
    expect($draft['steps'][1])->toMatchArray(['state_label' => 'Skipped', 'answer' => null]);

    $this->patchJson("$base/progress", ['revision' => 3, 'current_step' => 3, 'selection' => 'water_accumulates', 'notes' => '  Low patch near the canal.  '])
        ->assertOk()->assertJsonPath('data.selection', ['step' => 3, 'answer' => 'water_accumulates'])
        ->assertJsonPath('data.notes', 'Low patch near the canal.')->assertJsonPath('data.steps.2.state', 'not_visited');
    $this->patchJson("$base/progress", ['revision' => 4, 'current_step' => 3, 'selection' => ['dries_quickly']])->assertUnprocessable()->assertJsonValidationErrors('selection');
    // Review & Save is reachable only after every question is answered or skipped.
    $this->patchJson("$base/progress", ['revision' => 4, 'current_step' => 7])->assertUnprocessable()->assertJsonValidationErrors('current_step');
    $this->putJson("$base/steps/3", ['revision' => 4, 'status' => 'answered', 'answer' => 'dries_quickly', 'next_step' => 7])
        ->assertUnprocessable()->assertJsonValidationErrors(['next_step' => 'Answer or skip every question before the review.']);

    $data = $this->getJson($setup['url'])->assertOk()->json('data');
    expect($data['state'])->toBe('draft');
    expect($data['draft'])->toMatchArray(['id' => $draft['id'], 'current_step' => 3, 'revision' => 4, 'notes' => 'Low patch near the canal.',
        'selection' => ['step' => 3, 'answer' => 'water_accumulates'], 'started_on_label' => 'Started on 24 Nov 2026', 'context_changed' => false]);
    // Saving the step clears the in-progress choice.
    $this->putJson("$base/steps/3", ['revision' => 4, 'status' => 'answered', 'answer' => 'dries_quickly'])->assertOk()
        ->assertJsonPath('data.selection', null)->assertJsonPath('data.current_step', 4);
});

test('a stale revision or a changed crop area returns 409 with a reload hint', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'sandy']);
    $base = "{$setup['url']}/drafts/{$draft['id']}";

    $this->putJson("$base/steps/2", ['revision' => 1, 'status' => 'skipped'])->assertStatus(409)
        ->assertExactJson(['status' => false, 'data' => null, 'pagination' => null,
            'message' => 'This assessment was changed in another window. Reload to continue.', 'errors' => ['reload' => ['stale_revision']]]);

    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['cultivated_area' => '2']);
    $this->putJson("$base/steps/2", ['revision' => 2, 'status' => 'skipped'])->assertStatus(409)->assertJsonPath('errors.reload', ['context_changed']);
    $this->postJson("$base/finalize", ['revision' => 2])->assertStatus(409)->assertJsonPath('errors.reload', ['context_changed']);
    expect($this->getJson($setup['url'])->json('data.draft'))->toMatchArray(['context_changed' => true, 'can_finalize' => false,
        'context_changed_message' => 'The crop area changed after this assessment was started. Discard it and start a new assessment.']);

    // The way out: discard, then start again on the new area.
    $this->deleteJson($base)->assertOk()->assertJsonPath('message', 'Soil assessment discarded.')->assertJsonPath('data.state', 'new');
    $this->deleteJson($base)->assertOk();
    $this->putJson("$base/steps/2", ['revision' => 3, 'status' => 'skipped'])->assertStatus(409)->assertJsonPath('errors.reload', ['draft_closed']);
    $this->postJson("{$setup['url']}/drafts")->assertCreated()->assertJsonPath('data.context_changed', false);
});

test('finalize saves the profile and assessment once, records usage and starts the activity', function () {
    $setup = soilAssessmentSetup($this);
    $card = fn (): array => collect($this->getJson("/api/account/farm-crops/{$setup['cycle_id']}/timeline")->json('data.sections'))
        ->pluck('activities')->flatten(1)->firstWhere('id', $setup['activity']->id);
    // Soil Assessment is required; Weather Forecast is information-only.
    expect($card())->toMatchArray(['status' => 'pending', 'tools_remaining' => 1]);

    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    expect($draft)->toMatchArray(['current_step' => 7, 'can_review' => true, 'can_finalize' => true]);
    $this->assertDatabaseCount('farm_soil_assessments', 0);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);

    $data = $this->postJson("{$setup['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()
        ->assertJsonPath('message', 'Soil assessment saved.')->json('data');
    expect(array_keys($data))->toBe(['activity', 'stats', 'current_stage_id', 'section', 'soil_assessment']);
    expect($data['activity'])->toMatchArray(['id' => $setup['activity']->id, 'status' => 'in_progress', 'tools_remaining' => 0]);
    $actions = collect($data['activity']['smart_actions'])->keyBy('key');
    expect($actions['soil_assessment']['used_at_label'])->toBe('24 Nov');
    expect($actions['weather_forecast']['used_at_label'])->toBeNull();
    $crop = $setup['crop']->load('translations')->translatedName();
    expect($data['soil_assessment'])->toMatchArray(['origin' => 'current_crop', 'area_scope' => 'crop_area', 'area_label' => 'Crop area',
        'applicability' => 'applicable', 'is_applicable' => true, 'source_label' => "$crop crop assessment",
        'assessed_on_label' => 'Assessed on 24 Nov 2026', 'notes' => null, 'photos' => [], 'photo_count' => 0]);
    expect($data['soil_assessment']['answers']['soil_problems'])->toBe(['value' => ['soil_compaction', 'waterlogging'], 'label' => 'Hard Soil, Waterlogging', 'other_label' => 'कठोर मिट्टी, जलभराव']);

    $assessment = FarmSoilAssessment::query()->sole();
    expect($assessment->only(['farm_id', 'farm_crop_cycle_id', 'area_scope', 'crop_performance', 'soil_moisture', 'soil_problems', 'source']))->toBe([
        'farm_id' => $setup['farm']->id, 'farm_crop_cycle_id' => $setup['cycle_id'], 'area_scope' => 'crop_area', 'crop_performance' => 'good',
        'soil_moisture' => 'moist', 'soil_problems' => ['soil_compaction', 'waterlogging'], 'source' => 'farmer']);
    expect($assessment->area_snapshot)->toBe(['source_crop_cycle_id' => $setup['cycle_id'], 'crop_id' => $setup['crop']->id,
        'boundary_source' => 'manual_area', 'cultivated_area' => '1.00000000', 'area_unit' => 'hectare', 'boundary_hash' => null, 'boundary' => null]);
    expect($assessment->profile->values())->toBe(['soil_texture' => 'loamy', 'soil_color' => 'black', 'water_behavior' => 'retains_moisture']);
    expect(FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->only(['state', 'active_slot', 'final_assessment_id', 'current_step']))
        ->toBe(['state' => 'finalized', 'active_slot' => null, 'final_assessment_id' => $assessment->id, 'current_step' => 7]);
    // The receipt keeps no answers or reuse/confirmation flags (SRS §10.2).
    expect(array_keys(FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->payload))
        ->toBe(['farm_id', 'farm_crop_cycle_id', 'area_scope', 'context_fingerprint']);

    // A repeated Finalize returns the same assessment and writes nothing.
    $this->postJson("{$setup['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()
        ->assertJsonPath('data.soil_assessment.id', $assessment->id);
    $this->assertDatabaseCount('farm_soil_assessments', 1);
    $this->assertDatabaseCount('farm_soil_profiles', 1);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);
    expect($card())->toMatchArray(['status' => 'in_progress', 'tools_remaining' => 0]);

    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.state', 'saved')->assertJsonPath('data.saved.id', $assessment->id)
        ->assertJsonPath('data.draft', null)->assertJsonPath('data.history', ['available' => true, 'count' => 1]);
    // Finalize never completes the activity; reopening a completed one with a saved assessment returns it to in progress.
    $this->patchJson("/api/account/crop-activities/{$setup['activity']->id}/status", ['action' => 'complete'])->assertOk();
    $this->patchJson("/api/account/crop-activities/{$setup['activity']->id}/status", ['action' => 'reopen'])->assertOk()
        ->assertJsonPath('data.activity.status', 'in_progress');
});

test('finalize rejects a wholly empty assessment, accepts a note alone, and rolls back on failure', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], array_fill(1, 6, null));
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    expect($draft)->toMatchArray(['can_review' => true, 'can_finalize' => false]);
    $this->postJson("$base/finalize", ['revision' => $draft['revision']])->assertUnprocessable()
        ->assertJsonValidationErrors(['answers' => 'Answer at least one question, or add a note or a photo, before saving.']);

    $revision = $this->patchJson("$base/progress", ['revision' => $draft['revision'], 'current_step' => 7, 'notes' => 'Field is flooded this week.'])
        ->assertOk()->assertJsonPath('data.can_finalize', true)->json('data.revision');
    Event::listen('eloquent.created: '.FarmSoilAssessment::class, fn () => throw new RuntimeException('Simulated failure.'));
    $this->postJson("$base/finalize", ['revision' => $revision])->assertServerError();
    $this->assertDatabaseCount('farm_soil_assessments', 0);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
    expect(FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->only(['state', 'active_slot', 'revision']))
        ->toBe(['state' => 'in_progress', 'active_slot' => 1, 'revision' => $revision]);
    expect(FarmCropActivity::query()->findOrFail($setup['activity']->id)->status)->toBe('pending');

    Event::forget('eloquent.created: '.FarmSoilAssessment::class);
    $this->postJson("$base/finalize", ['revision' => $revision])->assertOk()->assertJsonPath('data.soil_assessment.notes', 'Field is flooded this week.');
    expect(FarmSoilAssessment::query()->sole()->only(['farm_soil_profile_id', 'soil_problems']))->toBe(['farm_soil_profile_id' => null, 'soil_problems' => null]);
    $this->assertDatabaseCount('farm_soil_profiles', 0);
});

test('profiles are reused when unchanged, versioned when changed, and history keeps the original values', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->travel(1)->days();
    $second = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [5 => 'dry'])));
    expect(FarmSoilAssessment::query()->pluck('farm_soil_profile_id')->unique()->count())->toBe(1);
    $this->travel(1)->days();
    $third = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [1 => 'clayey'])));
    $this->assertDatabaseCount('farm_soil_profiles', 2);
    expect(FarmSoilProfile::query()->orderBy('id')->pluck('soil_texture')->all())->toBe(['loamy', 'clayey']);

    $history = $this->getJson("{$setup['url']}/history")->assertOk()->assertJsonPath('pagination.total', 3)->json('data');
    expect(array_column($history, 'id'))->toBe([$third, $second, $first]);
    expect($history[0]['answers']['soil_texture'])->toBe(['value' => 'clayey', 'label' => 'Clay', 'other_label' => 'चिकनी मिट्टी']);
    expect($history[2]['answers']['soil_texture'])->toBe(['value' => 'loamy', 'label' => 'Loam', 'other_label' => 'दोमट मिट्टी']);
    expect($history[1]['answers']['soil_moisture']['value'])->toBe('dry');
});

test('retired option codes still read on saved assessments but cannot be saved again', function () {
    $setup = soilAssessmentSetup($this);
    $saved = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    // An assessment saved before these options were retired.
    $assessment = FarmSoilAssessment::query()->findOrFail($saved);
    $assessment->forceFill(['crop_performance' => 'first_crop'])->save();
    $assessment->profile->forceFill(['soil_color' => 'white_gray'])->save();

    $answers = $this->getJson("{$setup['url']}/history/$saved")->assertOk()->json('data.answers');
    expect($answers['soil_color'])->toBe(['value' => 'white_gray', 'label' => 'White / Grey', 'other_label' => 'सफेद / धूसर']);
    expect($answers['crop_performance'])->toBe(['value' => 'first_crop', 'label' => 'First-time Cultivation', 'other_label' => 'पहली बार खेती']);
    expect($this->getJson($setup['url'])->json('data.previous.answers.soil_color.value'))->toBe('white_gray');

    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $steps = "{$setup['url']}/drafts/{$draft['id']}/steps";
    $this->putJson("$steps/4", ['revision' => 1, 'status' => 'answered', 'answer' => 'first_crop'])
        ->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'Choose one of the listed options.']);
    // Not even as the previous answer: the wizard offers no reuse for a retired code.
    $this->putJson("$steps/2", ['revision' => 1, 'status' => 'answered', 'answer' => 'white_gray', 'reused_previous' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('answer');
    $this->putJson("$steps/1", ['revision' => 1, 'status' => 'answered', 'answer' => 'silt_loam'])->assertOk()
        ->assertJsonPath('data.steps.0.answer', ['value' => 'silt_loam', 'label' => 'Silt Loam', 'other_label' => 'गादयुक्त दोमट मिट्टी']);
    $this->putJson("$steps/2", ['revision' => 2, 'status' => 'answered', 'answer' => 'unknown'])->assertOk()
        ->assertJsonPath('data.steps.1.answer', ['value' => 'unknown', 'label' => "Don't Know", 'other_label' => 'पता नहीं']);
});

test('the previous reference is fixed per draft, never fills NULL answers, and steps 5–6 need a confirmation to reuse', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [2 => null])));

    $previous = $this->getJson($setup['url'])->json('data.previous');
    expect($previous)->toMatchArray(['assessment_id' => $first, 'origin' => 'current_crop', 'area_label' => 'Crop area', 'assessed_on_label' => 'Assessed on 24 Nov 2026']);
    expect($previous['answers']['soil_color'])->toBe(['value' => null, 'label' => 'Not answered', 'other_label' => 'उत्तर नहीं दिया']);

    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $steps = "{$setup['url']}/drafts/{$draft['id']}/steps";
    $this->putJson("$steps/1", ['revision' => 1, 'status' => 'answered', 'answer' => 'sandy', 'reused_previous' => true])
        ->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'The answer must match the previous answer to reuse it.']);
    $this->putJson("$steps/1", ['revision' => 1, 'status' => 'answered', 'answer' => 'loamy', 'reused_previous' => true])->assertOk()
        ->assertJsonPath('data.steps.0.reused_previous', true);
    // The skipped colour is never filled from an older record.
    $this->putJson("$steps/2", ['revision' => 2, 'status' => 'answered', 'answer' => 'black', 'reused_previous' => true])
        ->assertUnprocessable()->assertJsonValidationErrors(['reused_previous' => 'There is no previous answer to reuse for this question.']);
    $this->putJson("$steps/5", ['revision' => 2, 'status' => 'answered', 'answer' => 'moist', 'reused_previous' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('condition_confirmed');
    $this->putJson("$steps/5", ['revision' => 2, 'status' => 'answered', 'answer' => 'moist', 'reused_previous' => true, 'condition_confirmed' => true])
        ->assertOk()->assertJsonPath('data.steps.4.condition_confirmed', true);
    // The farmer says the problems changed and picks a new answer.
    $this->putJson("$steps/6", ['revision' => 3, 'status' => 'answered', 'answer' => ['no_problem'], 'condition_confirmed' => false])->assertOk()
        ->assertJsonPath('data.steps.5', ['step' => 6, 'field' => 'soil_problems', 'title' => 'Soil Problems', 'state' => 'answered', 'state_label' => 'Answered',
            'answer' => ['value' => ['no_problem'], 'label' => 'No Problem', 'other_label' => 'कोई समस्या नहीं'], 'reused_previous' => false, 'condition_confirmed' => false]);

    // A newer assessment saved meanwhile does not change this draft's reference.
    FarmSoilAssessment::query()->findOrFail($first)->replicate()->fill(['assessed_at' => now()->addMinute()])->save();
    expect($this->getJson($setup['url'])->json('data.previous.assessment_id'))->toBe($first);
});

test('only the same area is offered for reuse: a crop without a boundary cannot reuse another crop', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $second = soilAssessmentSecondCrop($this, $setup);

    $data = $this->getJson($second['url'])->assertOk()->json('data');
    expect($data['previous'])->toBeNull();
    expect($data['history'])->toBe(['available' => true, 'count' => 1]);
    expect($this->getJson("{$second['url']}/history")->json('data.0'))->toMatchArray(['id' => $first, 'origin' => 'previous_crop',
        'area_label' => 'Previous crop area', 'applicability' => 'uncertain_area', 'applicability_label' => 'Area not confirmed', 'is_applicable' => false]);
    $draft = $this->postJson("{$second['url']}/drafts")->assertCreated()->json('data');
    $this->putJson("{$second['url']}/drafts/{$draft['id']}/steps/1", ['revision' => 1, 'status' => 'answered', 'answer' => 'loamy', 'reused_previous' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('reused_previous');

    // The historical snapshot keeps the crop's name after the first crop is deleted (SRS §6.1).
    $crop = $setup['crop']->load('translations')->translatedName();
    FarmCropCycle::query()->whereKey($setup['cycle_id'])->delete();
    expect(FarmSoilAssessment::query()->findOrFail($first)->farm_crop_cycle_id)->toBeNull();
    expect($this->getJson("{$second['url']}/history/$first")->json('data'))->toMatchArray([
        'source_label' => "$crop crop assessment", 'area_label' => 'Previous crop area', 'applicability' => 'uncertain_area']);
});

test('the saved summary is shown only while it matches the crop area', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    expect($this->getJson($setup['url'])->json('data.state'))->toBe('saved');

    // The crop's area changed: the old assessment is history, not the current summary or a reuse candidate.
    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['cultivated_area' => '2']);
    $data = $this->getJson($setup['url'])->assertOk()->json('data');
    expect($data)->toMatchArray(['state' => 'new', 'saved' => null, 'previous' => null, 'history' => ['available' => true, 'count' => 1]]);
    expect($this->getJson("{$setup['url']}/history")->json('data.0'))->toMatchArray(['id' => $first, 'origin' => 'current_crop',
        'applicability' => 'uncertain_area']);
});

test('an earlier crop on the same boundary and a whole-farm assessment are reusable', function () {
    $setup = soilAssessmentSetup($this);
    $second = soilAssessmentSecondCrop($this, $setup);
    soilAssessmentBoundary($setup['cycle_id']);
    soilAssessmentBoundary($second['cycle_id']);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    expect($this->getJson($second['url'])->json('data.previous'))->toMatchArray(['assessment_id' => $first, 'origin' => 'previous_crop',
        'area_label' => 'Previous crop area']);

    // The first crop now uses the whole farm boundary, so its next assessment covers the entire farm.
    soilAssessmentBoundary($setup['cycle_id'], $setup['farm']->id, 'farm_boundary');
    expect($this->getJson($setup['url'])->json('data.context.area'))->toMatchArray(['scope' => 'farm', 'label' => 'Entire farm']);
    $this->travel(1)->days();
    $farmWide = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [4 => 'poor'])));
    expect(FarmSoilAssessment::query()->findOrFail($farmWide)->area_scope)->toBe('farm');
    expect($this->getJson($second['url'])->json('data.previous'))->toMatchArray(['assessment_id' => $farmWide, 'origin' => 'farm',
        'area_label' => 'Entire farm', 'source_label' => 'Farm Assessment']);
    $farmAssessment = FarmSoilAssessment::query()->findOrFail($farmWide);
    expect($farmAssessment->area_snapshot['boundary'])->toBe(json_decode(json_encode(cropManagerPolygon()), true));
    expect($farmAssessment->profile->area_scope)->toBe('farm');

    // A crop-area assessment may reference the applicable whole-farm profile (SRS §9.2) ...
    $this->travel(1)->days();
    $cropArea = soilAssessmentFinalize($this, $second['url'], soilAssessmentAnswer($this, $second['url'], array_replace(soilAssessmentFull(), [4 => 'average'])));
    expect(FarmSoilAssessment::query()->findOrFail($cropArea)->farm_soil_profile_id)->toBe($farmAssessment->farm_soil_profile_id);
    // ... but a crop-area profile is never reused for the whole farm.
    $this->travel(1)->days();
    soilAssessmentFinalize($this, $second['url'], soilAssessmentAnswer($this, $second['url'], array_replace(soilAssessmentFull(), [1 => 'sandy'])));
    $this->travel(1)->days();
    $farmAgain = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [1 => 'sandy'])));
    expect(FarmSoilAssessment::query()->findOrFail($farmAgain)->profile->area_scope)->toBe('farm');
    expect(FarmSoilProfile::query()->orderBy('id')->pluck('area_scope')->all())->toBe(['crop_area', 'farm', 'crop_area', 'farm']);
});

test('history filters by question, shows skipped answers as not answered and never includes drafts', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [1 => null, 6 => ['unknown']])));
    $this->travel(1)->days();
    $second = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    soilAssessmentAnswer($this, $setup['url'], [1 => 'sandy']);

    $texture = $this->getJson("{$setup['url']}/history?question=soil_texture")->assertOk()
        ->assertJsonPath('message', 'Soil assessment history retrieved successfully.')->assertJsonPath('pagination.total', 2)->json('data');
    expect($texture[0])->toMatchArray(['id' => $second, 'question' => 'soil_texture', 'question_title' => 'Soil Type',
        'answer' => ['value' => 'loamy', 'label' => 'Loam', 'other_label' => 'दोमट मिट्टी']]);
    expect($texture[1])->toMatchArray(['id' => $first, 'answer' => ['value' => null, 'label' => 'Not answered', 'other_label' => 'उत्तर नहीं दिया']]);
    expect($texture[0])->not->toHaveKeys(['answers', 'notes', 'photos']);
    $problems = $this->getJson("{$setup['url']}/history?question=soil_problems")->json('data');
    expect(array_column($problems, 'answer'))->toBe([
        ['value' => ['soil_compaction', 'waterlogging'], 'label' => 'Hard Soil, Waterlogging', 'other_label' => 'कठोर मिट्टी, जलभराव'], ['value' => ['unknown'], 'label' => "Don't Know", 'other_label' => 'जानकारी नहीं']]);
    $this->getJson("{$setup['url']}/history?question=nitrogen")->assertUnprocessable()->assertJsonValidationErrors('question');

    $full = $this->getJson("{$setup['url']}/history")->assertJsonPath('pagination.total', 2)->json('data');
    expect(array_column($full, 'id'))->toBe([$second, $first]);
    expect(array_keys($full[0]['answers']))->toBe(['soil_texture', 'soil_color', 'water_behavior', 'crop_performance', 'soil_moisture', 'soil_problems']);
    $this->getJson("{$setup['url']}/history/$first")->assertOk()->assertJsonPath('message', 'Soil assessment retrieved successfully.')
        ->assertJsonPath('data.answers.soil_texture', ['value' => null, 'label' => 'Not answered', 'other_label' => 'उत्तर नहीं दिया']);
    expect($this->getJson("{$setup['url']}/history/$first", ['X-Locale' => 'hi'])->json('data.area_label'))->toBe('फसल क्षेत्र');

    // Another farmer's activity cannot reach this farm's assessments.
    $other = soilAssessmentSetup($this);
    $this->getJson("{$other['url']}/history/$first")->assertNotFound();
    $this->getJson("{$other['url']}/history")->assertOk()->assertJsonPath('data', []);
});

test('a completed crop is readable, and every write returns 409', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'sandy']);
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['status' => 'completed']);

    $data = $this->getJson($setup['url'])->assertOk()->json('data');
    expect($data['permissions'])->toBe(['can_edit' => false,
        'read_only_message' => 'This crop is no longer active. You can view its soil assessment but cannot change it.']);
    // An unfinished draft is not shown for a crop that can no longer change.
    expect($data)->toMatchArray(['state' => 'new', 'draft' => null]);
    $responses = [
        $this->postJson("{$setup['url']}/drafts"),
        $this->putJson("$base/steps/2", ['revision' => 2, 'status' => 'skipped']),
        $this->patchJson("$base/progress", ['revision' => 2, 'current_step' => 2]),
        $this->post("$base/photos", ['revision' => 2, 'photo' => UploadedFile::fake()->image('soil.jpg')], ['Accept' => 'application/json']),
        $this->postJson("$base/finalize", ['revision' => 2]),
        $this->deleteJson($base),
    ];
    foreach ($responses as $response) {
        $response->assertStatus(409)->assertJsonPath('errors.reload', ['read_only'])
            ->assertJsonPath('message', 'This crop is no longer active, so its soil assessment cannot be changed.');
    }
    $this->getJson("{$setup['url']}/history")->assertOk();
    expect(Storage::disk('private')->allFiles())->toBe([]);
});

test('photos are private, validated, owner-only and deleted when a draft is discarded', function () {
    $setup = soilAssessmentSetup($this);
    $draft = $this->postJson("{$setup['url']}/drafts")->json('data');
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $upload = fn (UploadedFile $file, int $revision) => $this->post("$base/photos", ['revision' => $revision, 'photo' => $file], ['Accept' => 'application/json']);

    $upload(UploadedFile::fake()->create('field.jpg', 10, 'text/plain'), 1)->assertUnprocessable()
        ->assertJsonValidationErrors(['photo' => 'Upload a JPG, PNG or WebP image.']);
    $upload(UploadedFile::fake()->image('field.jpg')->size(6000), 1)->assertUnprocessable()
        ->assertJsonValidationErrors(['photo' => 'Each photo may not be larger than 5120 KB.']);
    $data = $upload(UploadedFile::fake()->image('field.jpg', 40, 40), 1)->assertCreated()->assertJsonPath('message', 'Photo added.')->json('data');
    $photo = $data['photos'][0];
    expect(array_keys($photo))->toBe(['id', 'mime_type', 'size']);
    expect($photo['mime_type'])->toBe('image/jpeg');
    $path = FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->photoRefs()[0]['storage_key'];
    expect($path)->toStartWith("soil-assessments/{$setup['farm']->id}/");
    Storage::disk('private')->assertExists($path);
    $this->get("$base/photos/{$photo['id']}")->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $revision = $data['revision'];
    foreach (range(2, 5) as $number) {
        $revision = $upload(UploadedFile::fake()->image("field-$number.png"), $revision)->assertCreated()->json('data.revision');
    }
    $upload(UploadedFile::fake()->image('field-6.jpg'), $revision)->assertUnprocessable()->assertJsonValidationErrors(['photo' => 'You can add up to 5 photos.']);
    expect(Storage::disk('private')->allFiles())->toHaveCount(5);

    $remaining = $this->deleteJson("$base/photos/{$photo['id']}")->assertOk()->assertJsonCount(4, 'data.photos')->json('data.photos');
    Storage::disk('private')->assertMissing($path);
    $this->deleteJson("$base/photos/{$photo['id']}")->assertNotFound();

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->get("$base/photos/{$remaining[0]['id']}", ['Accept' => 'application/json'])->assertNotFound();
    $this->deleteJson("$base/photos/{$remaining[0]['id']}")->assertNotFound();
    $this->deleteJson($base)->assertNotFound();

    app('auth')->forgetGuards();
    $this->withToken($setup['user']->createToken('owner', ['frontend'])->plainTextToken);
    $this->deleteJson($base)->assertOk();
    expect(Storage::disk('private')->allFiles())->toBe([]);
});

test('finalized photos stay stored and are served from history', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], array_fill(1, 6, null));
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $revision = $this->post("$base/photos", ['revision' => $draft['revision'], 'photo' => UploadedFile::fake()->image('crust.png')], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.revision');
    // A photo alone is enough to save.
    $saved = $this->postJson("$base/finalize", ['revision' => $revision])->assertOk()->json('data.soil_assessment');
    expect($saved['photo_count'])->toBe(1);

    $ref = FarmSoilAssessment::query()->sole()->photoRefs()[0];
    expect($saved['photos'][0])->toBe(['id' => $ref['id'], 'mime_type' => 'image/png', 'size' => $ref['size']]);
    expect(FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->photoRefs())->toBe([]);
    $this->get("{$setup['url']}/history/{$saved['id']}/photos/{$ref['id']}")->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get("$base/photos/{$ref['id']}", ['Accept' => 'application/json'])->assertNotFound();

    // Discarding a later draft never touches a finalized record's files.
    $next = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $this->deleteJson("{$setup['url']}/drafts/{$next['id']}")->assertOk();
    Storage::disk('private')->assertExists($ref['storage_key']);
});

test('soil context prefers the current crop, falls back to the farm, flags historical values and never writes', function () {
    $setup = soilAssessmentSetup($this);
    $second = soilAssessmentSecondCrop($this, $setup);
    soilAssessmentBoundary($setup['cycle_id'], $setup['farm']->id, 'farm_boundary');
    soilAssessmentBoundary($second['cycle_id']);
    $service = app(SoilContextService::class);
    $secondCycle = FarmCropCycle::query()->findOrFail($second['cycle_id']);
    expect($service->forCycle($secondCycle))->toBeNull();

    // Drafts are never soil context.
    $open = soilAssessmentAnswer($this, $second['url'], [1 => 'sandy']);
    expect($service->forCycle($secondCycle))->toBeNull();
    $this->deleteJson("{$second['url']}/drafts/{$open['id']}")->assertOk();

    $farmWide = soilAssessmentFinalize($this, $setup['url'],
        soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [2 => 'unknown', 3 => null])));
    $context = $service->forCycle($secondCycle);
    expect($context)->toMatchArray(['farm_id' => $setup['farm']->id, 'farm_crop_cycle_id' => $second['cycle_id'],
        'source_crop_cycle_id' => $setup['cycle_id'], 'area_scope' => 'farm', 'assessment_id' => $farmWide, 'origin' => 'farm', 'applicability' => 'applicable',
        'missing' => ['water_behavior'], 'uncertain' => ['soil_color'], 'historical' => ['soil_moisture', 'soil_problems']]);
    expect($context['values']['soil_moisture'])->toBe(['code' => 'moist', 'label' => 'Moderately Moist', 'historical' => true]);
    expect($context['values']['soil_texture'])->toBe(['code' => 'loamy', 'label' => 'Loam', 'historical' => false]);
    expect($context['values']['soil_problems']['code'])->toBe(['soil_compaction', 'waterlogging']);

    $this->travel(1)->days();
    $own = soilAssessmentFinalize($this, $second['url'], soilAssessmentAnswer($this, $second['url'], [1 => 'sandy', 2 => null, 3 => null, 4 => null, 5 => null, 6 => null]));
    $this->travel(1)->days();
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    // The crop's own assessment wins even though a newer whole-farm assessment exists; reading writes nothing.
    $counts = fn (): array => collect(['farm_soil_assessments', 'farm_soil_profiles', 'farm_soil_assessment_drafts', 'farm_crop_activity_smart_actions'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    $before = $counts();
    expect($service->forCycle($secondCycle))->toMatchArray(['assessment_id' => $own, 'origin' => 'current_crop']);
    expect($counts())->toBe($before);
});

/** A signed-in farmer with a farm (5 ha, not mapped) and the farm's Soil Assessment URL. */
function soilAssessmentFarm(TestCase $test): array
{
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $test->withToken($context['user']->createToken('farm-manager', ['frontend'])->plainTextToken);

    return [...$context, 'url' => "/api/account/farms/{$context['farm']->id}/soil-assessment"];
}

test('the Farm Manager assesses a whole farm without a crop and reopens its saved summary', function () {
    $farm = soilAssessmentFarm($this);

    $data = $this->getJson($farm['url'])->assertOk()->json('data');
    expect($data)->toMatchArray(['state' => 'new', 'activity' => null, 'subtitle' => "{$farm['farm']->name} 5 Hectare · Entire farm"]);
    expect($data['context'])->toMatchArray(['crop' => null, 'area' => ['scope' => 'farm', 'label' => 'Entire farm', 'size_label' => '5 Hectare']]);
    expect($data['permissions'])->toBe(['can_edit' => true, 'read_only_message' => null]);

    $draft = soilAssessmentAnswer($this, $farm['url'], soilAssessmentFull());
    expect(FarmSoilAssessmentDraft::query()->findOrFail($draft['id'])->only(['farm_id', 'farm_crop_activity_id']))
        ->toBe(['farm_id' => $farm['farm']->id, 'farm_crop_activity_id' => null]);
    $saved = $this->postJson("{$farm['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()->json('data');
    // No crop activity, so no timeline change and no smart action usage.
    expect(array_keys($saved))->toBe(['soil_assessment']);
    expect($saved['soil_assessment'])->toMatchArray(['origin' => 'farm', 'area_scope' => 'farm', 'area_label' => 'Entire farm',
        'source_label' => 'Farm Assessment', 'applicability' => 'applicable']);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
    $assessment = FarmSoilAssessment::query()->sole();
    expect($assessment->farm_crop_cycle_id)->toBeNull();
    expect($assessment->area_snapshot)->toMatchArray(['source_crop_cycle_id' => null, 'crop_id' => null, 'cultivated_area' => '5.000',
        'area_unit' => 'hectare', 'boundary_hash' => null]);

    // Reopening shows the saved summary, and a new assessment offers its answers.
    $reopened = $this->getJson($farm['url'])->assertOk()->json('data');
    expect($reopened)->toMatchArray(['state' => 'saved', 'history' => ['available' => true, 'count' => 1]]);
    expect($reopened['saved']['id'])->toBe($assessment->id);
    expect($reopened['previous']['assessment_id'])->toBe($assessment->id);

    $this->getJson("{$farm['url']}/history/{$assessment->id}")->assertOk()->assertJsonPath('data.id', $assessment->id);
    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson($farm['url'])->assertNotFound();
    $this->postJson("{$farm['url']}/drafts")->assertNotFound();
    $this->getJson("{$farm['url']}/history/{$assessment->id}")->assertNotFound();
});

test('a whole-farm assessment applies to crops on the farm, but a crop area is never reused for the whole farm', function () {
    $setup = soilAssessmentSetup($this);
    $farmUrl = "/api/account/farms/{$setup['farm']->id}/soil-assessment";
    $cropOwn = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    $data = $this->getJson($farmUrl)->assertOk()->json('data');
    expect($data)->toMatchArray(['state' => 'new', 'previous' => null, 'history' => ['available' => true, 'count' => 1]]);
    expect($this->getJson("$farmUrl/history")->json('data.0'))->toMatchArray(['id' => $cropOwn, 'area_label' => 'Crop area',
        'applicability' => 'different_area', 'is_applicable' => false]);

    // A crop's unfinished draft is not the farm's draft, and the reverse.
    $cropDraft = soilAssessmentAnswer($this, $setup['url'], [1 => 'clayey']);
    expect($this->getJson($farmUrl)->json('data.state'))->toBe('new');
    $this->travel(1)->days();
    $farmWide = soilAssessmentFinalize($this, $farmUrl, soilAssessmentAnswer($this, $farmUrl, array_replace(soilAssessmentFull(), [1 => 'sandy'])));
    expect($this->getJson($setup['url'])->json('data.draft.id'))->toBe($cropDraft['id']);
    $this->deleteJson("{$setup['url']}/drafts/{$cropDraft['id']}")->assertOk();

    // The crop on this unmapped farm now gets the whole-farm answers as its previous reference.
    expect($this->getJson($setup['url'])->json('data'))->toMatchArray(['state' => 'saved'])
        ->and($this->getJson($setup['url'])->json('data.previous'))->toMatchArray(['assessment_id' => $farmWide, 'origin' => 'farm',
            'area_label' => 'Entire farm', 'source_label' => 'Farm Assessment']);

    // Once the farm is mapped, the assessment of the unmapped farm can no longer be matched to it.
    soilAssessmentBoundary($setup['cycle_id'], $setup['farm']->id);
    expect($this->getJson($farmUrl)->json('data'))->toMatchArray(['state' => 'new', 'previous' => null]);
    expect($this->getJson("$farmUrl/history")->json('data.0'))->toMatchArray(['id' => $farmWide, 'applicability' => 'uncertain_area']);
});

test('an inactive farm is read-only from the Farm Manager', function () {
    $farm = soilAssessmentFarm($this);
    DB::table('farms')->where('id', $farm['farm']->id)->update(['is_active' => false]);

    $this->getJson($farm['url'])->assertOk()->assertJsonPath('data.permissions', ['can_edit' => false,
        'read_only_message' => 'This farm is inactive. You can view its soil assessment but cannot change it.']);
    $this->postJson("{$farm['url']}/drafts")->assertStatus(409)->assertJsonPath('errors.reload', ['read_only'])
        ->assertJsonPath('message', 'This farm is inactive, so its soil assessment cannot be changed.');
    $this->assertDatabaseCount('farm_soil_assessment_drafts', 0);
});
