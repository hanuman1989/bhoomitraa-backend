<?php

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilAssessmentType;
use App\Models\User;
use App\Services\SoilAssessment\SoilContextService;
use Carbon\CarbonImmutable;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/../SoilAssessmentFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
});

test('the dialog loads six database driven questions and all 64 bilingual options', function () {
    $setup = soilAssessmentSetup($this);
    $data = $this->getJson($setup['url'])->assertOk()->json('data');

    expect($data['state'])->toBe('new');
    expect(array_column($data['questions'], 'field'))->toBe(['soil_texture', 'soil_color', 'water_behavior', 'crop_performance', 'soil_moisture', 'soil_problems']);
    expect(array_map(fn (array $question): int => count($question['options']), $data['questions']))->toBe([14, 12, 7, 7, 8, 16]);
    expect($data['questions'][0]['options'][0])->toMatchArray(['code' => 'loamy', 'label' => 'Loam', 'other_label' => 'दोमट मिट्टी', 'image' => 'soil_texture_loamy']);
    $this->getJson($setup['url'], ['X-Locale' => 'hi'])->assertOk()->assertJsonPath('data.questions.0.options.0.label', 'दोमट मिट्टी');
    $this->assertDatabaseCount('farmer_soil_assessments', 0);
});

test('another farmer gets 404 and a template without the action gets 422', function () {
    $setup = soilAssessmentSetup($this);
    $without = soilAssessmentSetup($this, ['crop_details']);
    $this->getJson($without['url'])->assertUnprocessable()->assertJsonValidationErrors('action');

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson($setup['url'])->assertNotFound();
    $this->postJson("{$setup['url']}/drafts")->assertNotFound();
    $this->getJson("{$setup['url']}/history")->assertNotFound();
});

test('starting from any activity shares one crop cycle draft while farm drafts stay separate', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentAnswer($this, $setup['url'], [1 => 'loamy']);
    $template = soilAssessmentTemplate($setup);
    $otherActivity = $setup['activity']->replicate();
    $otherActivity->forceFill(['crop_activity_template_id' => $template->id])->save();
    $otherUrl = "/api/account/crop-activities/{$otherActivity->id}/smart-actions/soil-assessment";

    $this->postJson("$otherUrl/drafts")->assertOk()->assertJsonPath('data.id', $first['id'])
        ->assertJsonPath('data.completed_step', 1)->assertJsonPath('data.steps.0.answer.value', 'loamy');
    $farmDraft = $this->postJson("/api/account/farms/{$setup['farm']->id}/soil-assessment/drafts")->assertCreated()->json('data');
    expect($farmDraft['id'])->not->toBe($first['id']);
    expect($farmDraft)->toMatchArray(['crop_id' => null, 'farm_crop_cycle_id' => null, 'completed_step' => 0]);
    $this->assertDatabaseCount('farmer_soil_assessments', 2);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
});

test('steps persist normalized IDs special choices and skip without duplicate header answers', function () {
    $setup = soilAssessmentSetup($this);
    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $url = "{$setup['url']}/drafts/{$draft['id']}/steps";
    $loam = SoilAssessmentType::query()->where('assessment_type', 'soil_texture')->where('slug', 'loamy')->firstOrFail();
    $draft = $this->putJson("$url/1", ['expected_updated_at' => $draft['expected_updated_at'], 'selected_option_ids' => [$loam->id]])->assertOk()->json('data');
    $this->assertDatabaseHas('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $draft['id'], 'assessment_type' => 'soil_texture', 'soil_assessment_type_id' => $loam->id, 'other_type' => null]);

    $draft = $this->putJson("$url/2", ['revision' => $draft['revision'], 'other_type' => 'other'])->assertOk()->json('data');
    $this->assertDatabaseHas('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $draft['id'], 'assessment_type' => 'soil_color', 'soil_assessment_type_id' => null, 'other_type' => 'other']);
    foreach ([3, 4] as $step) {
        $draft = $this->putJson("$url/$step", ['revision' => $draft['revision'], 'skip' => true])->assertOk()->json('data');
    }
    $draft = $this->putJson("$url/5", ['revision' => $draft['revision'], 'other_type' => 'unknown'])->assertOk()->json('data');
    $draft = $this->putJson("$url/6", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => ['no_problem']])->assertOk()->json('data');
    $this->assertDatabaseHas('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $draft['id'], 'assessment_type' => 'soil_problems', 'other_type' => null]);
    expect($draft)->toMatchArray(['setup_status' => 'draft', 'completed_step' => 6, 'current_step' => 7, 'can_finalize' => true]);
    expect(Schema::getColumnListing('farmer_soil_assessments'))->not->toContain('crop_performance', 'soil_moisture', 'soil_problems', 'revision', 'payload', 'current_step', 'farm_crop_activity_id');
});

test('invalid categories inactive IDs duplicate choices and exclusive problems are rejected atomically', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], array_fill(1, 5, null));
    $url = "{$setup['url']}/drafts/{$draft['id']}/steps/6";
    $invalid = [
        ['status' => 'answered', 'answer' => ['no_problem', 'waterlogging']],
        ['status' => 'answered', 'answer' => ['unknown', 'other']],
        ['status' => 'answered', 'answer' => ['waterlogging', 'waterlogging']],
        ['status' => 'answered', 'answer' => []],
        ['status' => 'answered', 'answer' => 'waterlogging'],
        ['selected_option_ids' => [SoilAssessmentType::query()->where('assessment_type', 'soil_texture')->value('id')]],
    ];
    foreach ($invalid as $input) {
        $this->putJson($url, ['revision' => $draft['revision'], ...$input])->assertUnprocessable();
    }
    expect(FarmerSoilAssessment::findOrFail($draft['id'])->completed_step)->toBe(5);
    $this->assertDatabaseCount('farmer_soil_assessment_results', 0);
});

test('next editing and skip replace only one step and resume preserves consecutive progress', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $draft = $this->putJson("$base/steps/1", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => 'sandy'])->assertOk()->json('data');
    $this->putJson("$base/steps/2", ['revision' => $draft['revision'], 'skip' => true])->assertOk()
        ->assertJsonPath('data.completed_step', 6)->assertJsonPath('data.steps.1.state', 'skipped')
        ->assertJsonPath('data.steps.5.answer.value', ['soil_compaction', 'waterlogging']);
    $this->getJson($setup['url'])->assertJsonPath('data.draft.current_step', 7)->assertJsonPath('data.draft.steps.0.answer.value', 'sandy');
    $this->assertDatabaseCount('farmer_soil_assessment_results', 6);
});

test('out of order steps and stale writes cannot advance progress or overwrite answers', function () {
    $setup = soilAssessmentSetup($this);
    $first = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $base = "{$setup['url']}/drafts/{$first['id']}";
    $this->putJson("$base/steps/3", ['revision' => $first['revision'], 'status' => 'skipped'])->assertUnprocessable()->assertJsonValidationErrors('step');
    $saved = $this->putJson("$base/steps/1", ['revision' => $first['revision'], 'status' => 'answered', 'answer' => 'loamy'])->assertOk()->json('data');
    expect($saved['revision'])->toBeGreaterThan($first['revision']);
    $this->putJson("$base/steps/1", ['revision' => $first['revision'], 'status' => 'answered', 'answer' => 'sandy'])->assertConflict();
    $this->getJson($setup['url'])->assertJsonPath('data.draft.steps.0.answer.value', 'loamy')->assertJsonPath('data.draft.completed_step', 1);
});

test('changed crop or farm area never overwrites the shared draft original snapshot', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'sandy']);
    $snapshot = $draft['area_snapshot'];
    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['cultivated_area' => '2']);

    $this->postJson("{$setup['url']}/drafts")->assertOk()->assertJsonPath('data.id', $draft['id'])
        ->assertJsonPath('data.area_snapshot', $snapshot)->assertJsonPath('data.context_changed', true);
    $this->putJson("{$setup['url']}/drafts/{$draft['id']}/steps/2", ['revision' => $draft['revision'], 'skip' => true])->assertConflict();
    $this->deleteJson("{$setup['url']}/drafts/{$draft['id']}")->assertOk();
    $this->assertDatabaseMissing('farmer_soil_assessments', ['id' => $draft['id']]);
});

test('finalize completes the same header once; the action is used from the assessment, with its date', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    $saved = $this->postJson("{$setup['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()
        ->assertJsonPath('data.soil_assessment.id', $draft['id'])->assertJsonPath('data.activity.status', 'in_progress')->json('data.soil_assessment');
    $this->assertDatabaseHas('farmer_soil_assessments', ['id' => $draft['id'], 'setup_status' => 'completed', 'completed_step' => 6]);
    $this->assertDatabaseCount('farmer_soil_assessments', 1);
    $this->travel(1)->days();
    $again = $this->postJson("{$setup['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()
        ->assertJsonPath('data.soil_assessment.assessed_at', $saved['assessed_at'])->json('data.activity');
    $assessedOn = CarbonImmutable::parse($saved['assessed_at'])->setTimezone(config('crop_timeline.timezone'))->format('j M');
    expect(collect($again['smart_actions'])->firstWhere('key', 'soil_assessment'))->toMatchArray(['used' => true, 'used_at_label' => $assessedOn]);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
    $this->getJson($setup['url'])->assertJsonPath('data.state', 'saved')->assertJsonPath('data.draft', null);
});

test('finalize rejects incomplete or wholly empty work and permits notes without answers', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => null]);
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $this->postJson("$base/finalize", ['revision' => $draft['revision']])->assertUnprocessable()->assertJsonValidationErrors('steps');
    $draft = soilAssessmentAnswer($this, $setup['url'], array_fill(1, 6, null));
    $this->postJson("$base/finalize", ['revision' => $draft['revision']])->assertUnprocessable()->assertJsonValidationErrors('answers');
    $draft = $this->patchJson("$base/progress", ['revision' => $draft['revision'], 'current_step' => 7, 'notes' => ' Field is flooded. '])->assertOk()->json('data');
    $this->postJson("$base/finalize", ['revision' => $draft['revision']])->assertOk()->assertJsonPath('data.soil_assessment.notes', 'Field is flooded.');
    $this->assertDatabaseCount('farmer_soil_assessment_results', 0);
});

test('failure while finalizing rolls back header state activity usage and timestamps', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    Event::listen('eloquent.updating: '.FarmerSoilAssessment::class, function (FarmerSoilAssessment $assessment): void {
        if ($assessment->setup_status === 'completed') {
            throw new RuntimeException('Simulated failure.');
        }
    });

    $this->postJson("{$setup['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertServerError();
    $this->assertDatabaseHas('farmer_soil_assessments', ['id' => $draft['id'], 'setup_status' => 'draft', 'assessed_at' => null]);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
    expect($setup['activity']->fresh()->status)->toBe('pending');
    Event::forget('eloquent.updating: '.FarmerSoilAssessment::class);
});

test('multiple completed assessments keep independent normalized historical answers', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->travel(1)->days();
    $second = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [1 => 'clayey', 5 => 'dry'])));
    $this->getJson("{$setup['url']}/history")->assertJsonPath('pagination.total', 2)
        ->assertJsonPath('data.0.id', $second)->assertJsonPath('data.0.answers.soil_texture.value', 'clayey')
        ->assertJsonPath('data.1.id', $first)->assertJsonPath('data.1.answers.soil_texture.value', 'loamy');
});

test('inactive options stay readable in history and cannot be newly selected or reused', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    SoilAssessmentType::query()->where('assessment_type', 'soil_texture')->where('slug', 'loamy')->update(['status' => false]);

    $this->getJson("{$setup['url']}/history/$first")->assertOk()->assertJsonPath('data.answers.soil_texture.label', 'Loam');
    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $this->putJson("{$setup['url']}/drafts/{$draft['id']}/steps/1", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => 'loamy', 'reused_previous' => true])->assertUnprocessable();
});

test('previous answers exclude Unknown and skipped values and confirmations remain required on steps five and six', function () {
    $setup = soilAssessmentSetup($this);
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [2 => 'unknown', 3 => null])));
    $this->getJson($setup['url'])->assertJsonPath('data.previous.answers.soil_color.value', null)->assertJsonPath('data.previous.answers.water_behavior.value', null);
    $draft = soilAssessmentAnswer($this, $setup['url'], array_fill(1, 4, null));
    $base = "{$setup['url']}/drafts/{$draft['id']}/steps";
    $this->putJson("$base/5", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => 'moist', 'reused_previous' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('condition_confirmed');
    $draft = $this->putJson("$base/5", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => 'moist', 'reused_previous' => true, 'condition_confirmed' => true])->assertOk()->json('data');
    $this->putJson("$base/6", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => ['soil_compaction', 'waterlogging'], 'reused_previous' => true])->assertUnprocessable()->assertJsonValidationErrors('condition_confirmed');
    $this->putJson("$base/6", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => ['soil_compaction', 'waterlogging'], 'reused_previous' => true, 'condition_confirmed' => true])->assertOk();
});

test('previous answers use the latest known category value and ignore assessments completed after draft creation', function () {
    $setup = soilAssessmentSetup($this);
    $old = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->travel(1)->days();
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [2 => null])));
    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $this->getJson($setup['url'])->assertJsonPath('data.previous.answers.soil_color.value', 'black')
        ->assertJsonPath('data.previous.answers.soil_color.source.assessment_id', $old);
    $this->travel(1)->days();
    $late = FarmerSoilAssessment::findOrFail($old)->replicate();
    $late->forceFill(['assessed_at' => now()])->save();
    $this->getJson($setup['url'])->assertJsonPath('data.draft.id', $draft['id'])
        ->assertJsonPath('data.previous.answers.soil_color.source.assessment_id', $old);
});

test('different unmapped crop areas remain history only and historical snapshots survive crop deletion', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $second = soilAssessmentSecondCrop($this, $setup);
    $this->getJson($second['url'])->assertJsonPath('data.previous', null);
    $this->getJson("{$second['url']}/history")->assertJsonPath('data.0.applicability', 'uncertain_area');
    FarmCropCycle::whereKey($setup['cycle_id'])->delete();
    $this->getJson("{$second['url']}/history/$first")->assertOk()->assertJsonPath('data.area_snapshot.source_crop_cycle_id', $setup['cycle_id']);
});

test('an earlier crop on the same boundary and a whole farm assessment are reusable', function () {
    $setup = soilAssessmentSetup($this);
    $second = soilAssessmentSecondCrop($this, $setup);
    soilAssessmentBoundary($setup['cycle_id']);
    soilAssessmentBoundary($second['cycle_id']);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->getJson($second['url'])->assertJsonPath('data.previous.assessment_id', $first);
    $this->travel(1)->days();
    soilAssessmentBoundary($setup['cycle_id'], $setup['farm']->id, 'farm_boundary');
    $whole = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->getJson($second['url'])->assertJsonPath('data.previous.assessment_id', $whole)->assertJsonPath('data.previous.origin', 'farm');
});

test('history paginates completed assessments and supports question filtering', function () {
    $setup = soilAssessmentSetup($this);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], array_replace(soilAssessmentFull(), [1 => null])));
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'sandy']);
    $this->getJson("{$setup['url']}/history?question=soil_texture")->assertOk()->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('data.0.id', $first)->assertJsonPath('data.0.answer.value', null);
    $this->getJson("{$setup['url']}/history?question=nitrogen")->assertUnprocessable()->assertJsonValidationErrors('question');
    $this->getJson("{$setup['url']}/history/{$draft['id']}")->assertNotFound();
});

test('completed and cancelled crops are readable and reject draft writes', function (string $status) {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'sandy']);
    FarmCropCycle::whereKey($setup['cycle_id'])->update(['status' => $status]);
    $this->getJson($setup['url'])->assertJsonPath('data.permissions.can_edit', false)->assertJsonPath('data.draft', null);
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $this->postJson("{$setup['url']}/drafts")->assertConflict();
    $this->putJson("$base/steps/2", ['revision' => $draft['revision'], 'skip' => true])->assertConflict();
    $this->postJson("$base/finalize", ['revision' => $draft['revision']])->assertConflict();
    $this->deleteJson($base)->assertConflict();
})->with(['completed', 'cancelled']);

test('private draft photos are validated owner scoped and removed on discard', function () {
    $setup = soilAssessmentSetup($this);
    $draft = $this->postJson("{$setup['url']}/drafts")->json('data');
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $this->post("$base/photos", ['revision' => $draft['revision'], 'photo' => UploadedFile::fake()->create('fake.jpg', 10, 'text/plain')], ['Accept' => 'application/json'])->assertUnprocessable();
    $draft = $this->post("$base/photos", ['revision' => $draft['revision'], 'photo' => UploadedFile::fake()->image('soil.jpg')], ['Accept' => 'application/json'])->assertCreated()->json('data');
    expect(array_keys($draft['photos'][0]))->toBe(['id', 'mime_type', 'size']);
    $path = FarmerSoilAssessment::findOrFail($draft['id'])->photoRefs()[0]['storage_key'];
    $this->get("$base/photos/{$draft['photos'][0]['id']}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->deleteJson($base)->assertOk();
    Storage::disk('private')->assertMissing($path);
    $this->assertDatabaseCount('farmer_soil_assessments', 0);
});

test('finalized photos remain private history files and completed records cannot be discarded', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], array_fill(1, 6, null));
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $draft = $this->post("$base/photos", ['revision' => $draft['revision'], 'photo' => UploadedFile::fake()->image('soil.png')], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $id = soilAssessmentFinalize($this, $setup['url'], $draft);
    $photo = $draft['photos'][0]['id'];
    $this->get("{$setup['url']}/history/$id/photos/$photo")->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->getJson("$base/photos/$photo")->assertNotFound();
    $this->deleteJson($base)->assertConflict();
    expect(Storage::disk('private')->allFiles())->toHaveCount(1);
});

test('soil context excludes drafts prefers current crop and flags historical observations without writing', function () {
    $setup = soilAssessmentSetup($this);
    $service = app(SoilContextService::class);
    $cycle = FarmCropCycle::findOrFail($setup['cycle_id']);
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    expect($service->forCycle($cycle))->toBeNull();
    $id = soilAssessmentFinalize($this, $setup['url'], $draft);
    $before = DB::table('farmer_soil_assessment_results')->count();
    expect($service->forCycle($cycle))->toMatchArray(['assessment_id' => $id, 'historical' => ['soil_moisture', 'soil_problems']]);
    expect(DB::table('farmer_soil_assessment_results')->count())->toBe($before);
});

function soilAssessmentFarm(TestCase $test): array
{
    $test->seed(SoilAssessmentTypeSeeder::class);
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $test->withToken($context['user']->createToken('farm-manager', ['frontend'])->plainTextToken);

    return [...$context, 'url' => "/api/account/farms/{$context['farm']->id}/soil-assessment"];
}

test('the farm manager finalizes without a crop and never records activity usage', function () {
    $farm = soilAssessmentFarm($this);
    $draft = soilAssessmentAnswer($this, $farm['url'], soilAssessmentFull());
    expect($draft)->toMatchArray(['crop_id' => null, 'farm_crop_cycle_id' => null, 'farm_id' => $farm['farm']->id]);
    $saved = $this->postJson("{$farm['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()->json('data');
    expect(array_keys($saved))->toBe(['soil_assessment']);
    expect($saved['soil_assessment'])->toMatchArray(['id' => $draft['id'], 'area_scope' => 'farm', 'origin' => 'farm']);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
});

test('whole farm history applies to crop areas and crop area history never supplies whole farm answers', function () {
    $setup = soilAssessmentSetup($this);
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $farmUrl = "/api/account/farms/{$setup['farm']->id}/soil-assessment";
    $this->getJson($farmUrl)->assertJsonPath('data.previous', null);
    $this->travel(1)->days();
    $id = soilAssessmentFinalize($this, $farmUrl, soilAssessmentAnswer($this, $farmUrl, soilAssessmentFull()));
    $this->getJson($setup['url'])->assertJsonPath('data.previous.assessment_id', $id);
    soilAssessmentBoundary($setup['cycle_id'], $setup['farm']->id);
    $this->getJson($farmUrl)->assertJsonPath('data.previous', null);
});

test('inactive farms stay readable and cannot start assessments', function () {
    $farm = soilAssessmentFarm($this);
    DB::table('farms')->where('id', $farm['farm']->id)->update(['is_active' => false]);
    $this->getJson($farm['url'])->assertJsonPath('data.permissions.can_edit', false);
    $this->postJson("{$farm['url']}/drafts")->assertConflict();
    $this->assertDatabaseCount('farmer_soil_assessments', 0);
});
