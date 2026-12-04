<?php

use App\Models\FarmerSoilAssessment;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../SoilAssessmentFixtures.php';

uses(LazilyRefreshDatabase::class);

function soilLegacyRecord(array $setup, array $values = []): array
{
    soilAssessmentLegacySchema();
    $context = app(SoilAssessmentContextResolver::class)->forActivity($setup['user']->id, (string) $setup['activity']->id);
    $date = now()->subDays(2)->format('Y-m-d H:i:s.u');
    $snapshot = json_encode($context->areaSnapshot, JSON_THROW_ON_ERROR);
    $profile = DB::table('farm_soil_profiles')->insertGetId(['farm_id' => $setup['farm']->id, 'area_scope' => $context->areaScope,
        'area_snapshot' => $snapshot, 'soil_texture' => 'loamy', 'soil_color' => 'black', 'water_behavior' => 'retains_moisture',
        'source' => 'farmer', 'recorded_at' => $date, 'created_at' => $date, 'updated_at' => $date]);
    $assessment = DB::table('farm_soil_assessments')->insertGetId(array_replace(['farm_id' => $setup['farm']->id,
        'farm_crop_cycle_id' => $setup['cycle_id'], 'farm_soil_profile_id' => $profile, 'area_scope' => $context->areaScope,
        'area_snapshot' => $snapshot, 'crop_performance' => 'good', 'soil_moisture' => 'unknown', 'soil_problems' => '[]',
        'notes' => 'Historical notes', 'photos' => null, 'source' => 'farmer', 'assessed_at' => $date, 'created_at' => $date, 'updated_at' => $date], $values));

    return ['assessment_id' => $assessment, 'profile_id' => $profile, 'snapshot' => $snapshot, 'date' => $date];
}

function soilLegacyDraft(array $setup, ?int $activityId = null): int
{
    soilAssessmentLegacySchema();
    $activityId ??= $setup['activity']->id;
    $context = app(SoilAssessmentContextResolver::class)->forActivity($setup['user']->id, (string) $activityId);
    $answers = array_fill_keys(SoilAssessmentOptions::fields(), null);
    $answers['soil_texture'] = 'loamy';
    $answers['soil_color'] = 'other';
    $steps = array_fill_keys(SoilAssessmentOptions::fields(), ['state' => 'not_visited', 'reused_previous' => false, 'condition_confirmed' => null]);
    $steps['soil_texture']['state'] = 'answered';
    $steps['soil_color']['state'] = 'answered';
    $steps['water_behavior']['state'] = 'skipped';
    $date = now()->subDay()->format('Y-m-d H:i:s.u');

    return DB::table('farm_soil_assessment_drafts')->insertGetId(['farm_crop_activity_id' => $activityId, 'farm_id' => null,
        'state' => 'in_progress', 'active_slot' => 1, 'current_step' => 2, 'revision' => 5,
        'payload' => json_encode(['farm_id' => $setup['farm']->id, 'farm_crop_cycle_id' => $setup['cycle_id'],
            'area_scope' => $context->areaScope, 'area_snapshot' => $context->areaSnapshot, 'context_fingerprint' => $context->fingerprint,
            'answers' => $answers, 'steps' => $steps, 'notes' => 'Draft notes', 'photos' => [], 'selection' => null], JSON_THROW_ON_ERROR),
        'created_at' => $date, 'updated_at' => $date]);
}

test('the backfill dry run is read only and importing preserves IDs answers photos notes context and dates', function () {
    $setup = soilAssessmentSetup($this);
    $photo = [['id' => 'original-photo', 'storage_key' => 'soil-assessments/old.png', 'mime_type' => 'image/png', 'size' => 100]];
    $legacy = soilLegacyRecord($setup, ['photos' => json_encode($photo)]);
    $draft = soilLegacyDraft($setup);
    $this->artisan('soil-assessments:migrate')->assertSuccessful();
    $this->assertDatabaseCount('farmer_soil_assessments', 0);

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $assessment = FarmerSoilAssessment::with('results.option')->findOrFail($legacy['assessment_id']);
    expect($assessment->answers())->toBe(['soil_texture' => 'loamy', 'soil_color' => 'black', 'water_behavior' => 'retains_moisture',
        'crop_performance' => 'good', 'soil_moisture' => 'unknown', 'soil_problems' => []]);
    expect($assessment->only(['user_id', 'crop_id', 'farm_crop_cycle_id', 'notes', 'photos']))->toBe([
        'user_id' => $setup['user']->id, 'crop_id' => $setup['crop']->id, 'farm_crop_cycle_id' => $setup['cycle_id'], 'notes' => 'Historical notes', 'photos' => $photo]);
    expect($assessment->assessed_at->format('Y-m-d H:i:s.u'))->toBe($legacy['date']);
    $this->assertDatabaseHas('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $assessment->id,
        'assessment_type' => 'soil_texture', 'created_at' => $legacy['date']]);
    $imported = FarmerSoilAssessment::where('setup_status', 'draft')->sole();
    expect($imported->completed_step)->toBe(3);
    expect($imported->notes)->toBe('Draft notes');
    $this->assertDatabaseHas('farmer_soil_assessment_results', ['farmer_soil_assessment_id' => $imported->id, 'assessment_type' => 'soil_color', 'other_type' => 'other', 'soil_assessment_type_id' => null]);
    $this->assertDatabaseCount('farm_soil_assessments', 1);
    $this->assertDatabaseCount('farm_soil_assessment_drafts', 1);
});

test('the import is repeatable and verifies existing normalized results without creating duplicates', function () {
    $setup = soilAssessmentSetup($this);
    $legacy = soilLegacyRecord($setup);
    soilLegacyDraft($setup);
    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $this->artisan('soil-assessments:migrate', ['--verify' => true])->assertSuccessful();
    $this->assertDatabaseCount('farmer_soil_assessments', 2);
    $this->assertDatabaseCount('farmer_soil_assessment_results', 8);
});

test('multiple legacy activity drafts for one cycle are reported and never merged overwritten or deleted', function () {
    $setup = soilAssessmentSetup($this);
    soilLegacyDraft($setup);
    $template = soilAssessmentTemplate($setup);
    $activity = $setup['activity']->replicate();
    $activity->forceFill(['crop_activity_template_id' => $template->id])->save();
    soilLegacyDraft($setup, $activity->id);

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->expectsOutputToContain('multiple_active_drafts_for_shared_context')->assertFailed();
    $this->assertDatabaseCount('farmer_soil_assessments', 0);
    $this->assertDatabaseCount('farm_soil_assessment_drafts', 2);
});

test('unsupported historical codes and conflicting profile snapshots block import without partial writes', function (string $kind) {
    $setup = soilAssessmentSetup($this);
    $legacy = soilLegacyRecord($setup);
    if ($kind === 'code') {
        DB::table('farm_soil_assessments')->where('id', $legacy['assessment_id'])->update(['crop_performance' => 'invalid_old_code']);
    } else {
        DB::table('farm_soil_profiles')->where('id', $legacy['profile_id'])->update(['area_scope' => 'farm']);
    }

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertFailed();
    $this->assertDatabaseCount('farmer_soil_assessments', 0);
    $this->assertDatabaseCount('farm_soil_assessments', 1);
})->with(['code', 'scope']);

test('standalone profile history is migrated without inventing missing answers', function () {
    $setup = soilAssessmentSetup($this);
    $legacy = soilLegacyRecord($setup);
    DB::table('farm_soil_assessments')->where('id', $legacy['assessment_id'])->delete();

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $assessment = FarmerSoilAssessment::with('results.option')->sole();
    expect($assessment->answers()['crop_performance'])->toBeNull();
    expect($assessment->answers()['soil_texture'])->toBe('loamy');
    $this->assertDatabaseCount('farmer_soil_assessment_results', 3);
});

test('finalized legacy draft receipts map to existing completed assessments without duplicate history', function () {
    $setup = soilAssessmentSetup($this);
    $legacy = soilLegacyRecord($setup);
    $id = soilLegacyDraft($setup);
    DB::table('farm_soil_assessment_drafts')->where('id', $id)->update(['state' => 'finalized', 'active_slot' => null,
        'final_assessment_id' => $legacy['assessment_id'], 'finalized_at' => $legacy['date']]);

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $this->assertDatabaseCount('farmer_soil_assessments', 1);
});

test('verified retired codes receive inactive catalog entries and retain bilingual history', function () {
    $setup = soilAssessmentSetup($this);
    $legacy = soilLegacyRecord($setup, ['crop_performance' => 'first_crop']);
    DB::table('farm_soil_profiles')->where('id', $legacy['profile_id'])->update(['soil_color' => 'white_gray']);

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $this->assertDatabaseHas('soil_assessment_types', ['assessment_type' => 'soil_color', 'slug' => 'white_gray', 'status' => false]);
    $this->getJson("{$setup['url']}/history/{$legacy['assessment_id']}")->assertOk()
        ->assertJsonPath('data.answers.crop_performance.label', 'First-time Cultivation')->assertJsonPath('data.answers.soil_color.other_label', 'सफेद / धूसर');
});

test('a changed target draft is reported on repeat import and its newer answers remain intact', function () {
    $setup = soilAssessmentSetup($this);
    soilLegacyDraft($setup);
    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $draft = FarmerSoilAssessment::where('setup_status', 'draft')->sole();
    $draft->notes = 'New farmer notes';
    $draft->saveVersion();

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->expectsOutputToContain('target_changed_or_id_collision')->assertFailed();
    expect($draft->fresh()->notes)->toBe('New farmer notes');
});

test('import refuses a second active draft when the new context already contains newer work', function () {
    $setup = soilAssessmentSetup($this);
    soilLegacyDraft($setup);
    $new = FarmerSoilAssessment::factory()->create(['id' => 99, 'user_id' => $setup['user']->id, 'farm_id' => $setup['farm']->id,
        'crop_id' => $setup['crop']->id, 'farm_crop_cycle_id' => $setup['cycle_id'], 'area_scope' => 'crop_area']);

    $this->artisan('soil-assessments:migrate', ['--apply' => true])->expectsOutputToContain('existing_target_active_draft_for_context')->assertFailed();

    $this->assertModelExists($new);
    $this->assertDatabaseCount('farmer_soil_assessments', 1);
    $this->assertDatabaseCount('farm_soil_assessment_drafts', 1);
});

test('retirement verification preserves a finalized imported draft and its newer shared draft', function () {
    $setup = soilAssessmentSetup($this);
    soilLegacyDraft($setup);
    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    $completedId = soilAssessmentFinalize($this, $setup['url'], $draft);
    $next = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $before = DB::table('farmer_soil_assessments')->get()->all();

    $this->artisan('soil-assessments:migrate', ['--verify' => true, '--allow-updated-drafts' => true])
        ->expectsOutputToContain('newer_draft_revision_preserved')->assertSuccessful();

    expect(DB::table('farmer_soil_assessments')->get()->all())->toEqual($before);
    $this->assertDatabaseHas('farmer_soil_assessments', ['id' => $completedId, 'setup_status' => 'completed']);
    $this->assertDatabaseHas('farmer_soil_assessments', ['id' => $next['id'], 'setup_status' => 'draft']);
});

test('retirement verification still rejects changed draft ownership or area identity', function () {
    $setup = soilAssessmentSetup($this);
    soilLegacyDraft($setup);
    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $draft = FarmerSoilAssessment::where('setup_status', 'draft')->sole();
    $draft->forceFill(['area_scope' => 'farm'])->saveVersion();

    $this->artisan('soil-assessments:migrate', ['--verify' => true, '--allow-updated-drafts' => true])
        ->expectsOutputToContain('target_changed_or_id_collision')->assertFailed();
});

test('updated draft acceptance cannot be used to overwrite records through import', function () {
    $this->artisan('soil-assessments:migrate', ['--apply' => true, '--allow-updated-drafts' => true])
        ->expectsOutputToContain('updated_drafts_allowed_only_for_read_only_verification')->assertFailed();
});
