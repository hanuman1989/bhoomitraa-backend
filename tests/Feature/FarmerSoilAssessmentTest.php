<?php

use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilAssessmentResult;
use App\Models\SoilAssessmentType;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../SoilAssessmentFixtures.php';

uses(LazilyRefreshDatabase::class);

test('normalized soil results enforce exactly one normal or special representation', function (?int $masterId, ?string $otherType) {
    $assessment = FarmerSoilAssessment::factory()->create();
    $option = SoilAssessmentType::factory()->create();
    $values = ['assessment_type' => 'soil_texture', 'soil_assessment_type_id' => $masterId === 1 ? $option->id : null, 'other_type' => $otherType];

    expect(fn () => $assessment->results()->create($values))->toThrow(QueryException::class);
    $this->assertDatabaseCount('farmer_soil_assessment_results', 0);
})->with([
    'missing value' => [null, null],
    'both values' => [1, 'unknown'],
    'misspelled unknown' => [null, 'unknow'],
]);

test('a duplicate option or special result is rejected and discarding removes only its own results', function () {
    $first = FarmerSoilAssessment::factory()->create();
    $second = FarmerSoilAssessment::factory()->completed()->create();
    $values = ['assessment_type' => 'soil_color', 'other_type' => 'unknown'];
    $first->results()->create($values);
    $second->results()->create($values);
    expect(fn () => $first->results()->create($values))->toThrow(QueryException::class);

    $first->delete();

    $this->assertDatabaseHas('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $second->id, 'other_type' => 'unknown']);
    $this->assertDatabaseMissing('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $first->id]);
});

test('completed history prevents destructive farm and option deletion', function () {
    $assessment = FarmerSoilAssessment::factory()->completed()->create();
    $option = SoilAssessmentType::factory()->create();
    $assessment->results()->create(['assessment_type' => 'soil_texture', 'soil_assessment_type_id' => $option->id]);

    expect(fn () => $option->delete())->toThrow(QueryException::class);
    expect(fn () => $assessment->farm->delete())->toThrow(QueryException::class);
    $this->assertModelExists($assessment);
});

test('microsecond optimistic tokens advance under a frozen clock without a version column', function () {
    $this->freezeTime();
    $assessment = FarmerSoilAssessment::factory()->create();
    $first = $assessment->version();
    $assessment->notes = 'First write';
    $assessment->saveVersion();
    $second = $assessment->fresh()->version();
    $assessment->notes = 'Second write';
    $assessment->saveVersion();

    expect($second)->toBeGreaterThan($first);
    expect($assessment->fresh()->version())->toBeGreaterThan($second);
    expect(Schema::hasColumn('farmer_soil_assessments', 'revision'))->toBeFalse();
});

test('forged owner crop area and progress fields never alter the route derived assessment', function (string $field, mixed $value) {
    $setup = soilAssessmentSetup($this);
    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');

    $this->putJson("{$setup['url']}/drafts/{$draft['id']}/steps/1",
        ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => 'loamy', $field => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseHas('farmer_soil_assessments', ['id' => $draft['id'], 'user_id' => $setup['user']->id, 'completed_step' => 0]);
    $this->assertDatabaseCount('farmer_soil_assessment_results', 0);
})->with([
    ['user_id', 999], ['farm_id', 999], ['crop_id', 999], ['farm_crop_cycle_id', 999],
    ['area_scope', 'farm'], ['area_snapshot', ['boundary_hash' => 'forged']], ['completed_step', 6], ['setup_status', 'completed'],
    ['assessment_type', 'soil_color'],
]);

test('soil assessment conflicts use the four key envelope and validation adds only errors', function () {
    $setup = soilAssessmentSetup($this);
    $draft = $this->postJson("{$setup['url']}/drafts")->json('data');
    $base = "{$setup['url']}/drafts/{$draft['id']}";
    $this->putJson("$base/steps/1", ['revision' => $draft['revision'], 'skip' => true])->assertOk();

    $response = $this->putJson("$base/steps/1", ['revision' => $draft['revision'], 'skip' => true])->assertConflict();
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
    $response->assertJsonPath('data.reload', ['stale_revision']);
    $validation = $this->putJson("$base/steps/1", ['answer' => 'invalid'])->assertUnprocessable();
    expect(array_keys($validation->json()))->toBe(['status', 'data', 'pagination', 'message', 'errors']);
});

test('step result replacement rolls back if writing any new result fails', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'loamy']);
    Event::listen('eloquent.creating: '.FarmerSoilAssessmentResult::class, fn () => throw new RuntimeException('Simulated result failure.'));

    $this->putJson("{$setup['url']}/drafts/{$draft['id']}/steps/1", ['revision' => $draft['revision'], 'status' => 'answered', 'answer' => 'sandy'])->assertServerError();
    Event::forget('eloquent.creating: '.FarmerSoilAssessmentResult::class);
    $this->getJson($setup['url'])->assertJsonPath('data.draft.revision', $draft['revision'])->assertJsonPath('data.draft.steps.0.answer.value', 'loamy');
});
test('checkpoint notes persist while back navigation and unsaved selections stay client local', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], [1 => 'loamy', 2 => 'black']);
    $this->patchJson("{$setup['url']}/drafts/{$draft['id']}/progress", [
        'revision' => $draft['revision'], 'current_step' => 1, 'selection' => 'sandy', 'notes' => 'Retain notes',
    ])->assertOk()->assertJsonPath('data.current_step', 1)->assertJsonPath('data.selection', ['step' => 1, 'answer' => 'sandy']);

    $this->getJson($setup['url'])->assertJsonPath('data.draft.current_step', 3)
        ->assertJsonPath('data.draft.selection', null)->assertJsonPath('data.draft.notes', 'Retain notes')
        ->assertJsonPath('data.draft.steps.0.answer.value', 'loamy');
});

test('discard does not delete a private file also referenced by completed history', function () {
    Storage::fake('private');
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    $draft = $this->post("{$setup['url']}/drafts/{$draft['id']}/photos", [
        'revision' => $draft['revision'], 'photo' => UploadedFile::fake()->image('shared.png'),
    ], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $id = soilAssessmentFinalize($this, $setup['url'], $draft);
    $refs = FarmerSoilAssessment::findOrFail($id)->photoRefs();
    $next = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    FarmerSoilAssessment::findOrFail($next['id'])->update(['photos' => $refs]);

    $this->deleteJson("{$setup['url']}/drafts/{$next['id']}")->assertOk();

    Storage::disk('private')->assertExists($refs[0]['storage_key']);
    $this->assertModelExists(FarmerSoilAssessment::findOrFail($id));
});

test('reserved problem choices support normal IDs and Other together without losing category', function () {
    $setup = soilAssessmentSetup($this);
    $draft = soilAssessmentAnswer($this, $setup['url'], array_fill(1, 5, null));
    $problem = SoilAssessmentType::where('assessment_type', 'soil_problems')->where('slug', 'soil_compaction')->firstOrFail();

    $this->putJson("{$setup['url']}/drafts/{$draft['id']}/steps/6", [
        'revision' => $draft['revision'], 'selected_option_ids' => [$problem->id], 'other_type' => 'other',
    ])->assertOk()->assertJsonCount(2, 'data.results');
    $this->assertDatabaseHas('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $draft['id'],
        'assessment_type' => 'soil_problems', 'soil_assessment_type_id' => null, 'other_type' => 'other']);
});
