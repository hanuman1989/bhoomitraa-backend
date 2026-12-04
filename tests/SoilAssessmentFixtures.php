<?php

use App\Models\ActivityCategory;
use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\KnowledgeSource;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/FarmCropFixtures.php';

/** Historical schema is recreated only by tests that exercise the pre-retirement backfill. */
function soilAssessmentLegacySchema(): void
{
    if (! Schema::hasTable('farm_soil_profiles')) {
        (require database_path('migrations/2026_11_28_120001_create_farm_soil_profiles_table.php'))->up();
    }
    if (! Schema::hasTable('farm_soil_assessments')) {
        (require database_path('migrations/2026_11_28_120002_create_farm_soil_assessments_table.php'))->up();
    }
    if (! Schema::hasTable('farm_soil_assessment_drafts')) {
        (require database_path('migrations/2026_11_28_120003_create_farm_soil_assessment_drafts_table.php'))->up();
        (require database_path('migrations/2026_11_28_150000_add_farm_to_farm_soil_assessment_drafts_table.php'))->up();
    }
}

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
    $test->seed(SoilAssessmentTypeSeeder::class);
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

function soilAssessmentFinalize(TestCase $test, string $url, array $draft): int
{
    return $test->postJson("$url/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()->json('data.soil_assessment.id');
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
