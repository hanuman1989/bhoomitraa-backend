<?php

use App\Models\ActivityCategory;
use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\KnowledgeSource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/FarmCropFixtures.php';

/** An active 1 ha crop whose "Arrange soil testing" activity offers the given smart actions. Signs in a new farmer. */
function soilTestSetup(TestCase $test, array $smartActions = ['soil_test', 'weather_forecast']): array
{
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $category = ActivityCategory::factory()->withNames('Soil', 'मिट्टी')->create(['is_active' => true, 'icon' => 'ShovelIcon']);
    $template = CropActivityTemplate::factory()->for($context['crop'], 'crop')->for($category, 'category')
        ->withTitles('Arrange soil testing', 'मिट्टी जांच की व्यवस्था')
        ->create(['season_scope' => 'all', 'is_active' => true, 'schedule_type' => 'before_sowing',
            'start_offset_days' => 2, 'end_offset_days' => 10, 'smart_actions' => $smartActions]);
    $template->knowledgeSources()->sync([KnowledgeSource::factory()->active()->create()->id]);
    $ready = cropManagerReady($test, $context);
    $test->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();
    $test->postJson("/api/account/farm-crops/{$ready['id']}/timeline/generate")->assertOk();

    return [...$context, 'template' => $template, ...soilTestActivity($ready['id'], $template)];
}

function soilTestActivity(int $cycleId, CropActivityTemplate $template): array
{
    $activity = FarmCropActivity::query()->where('farm_crop_cycle_id', $cycleId)->where('crop_activity_template_id', $template->id)->firstOrFail();

    return ['cycle_id' => $cycleId, 'activity' => $activity, 'url' => "/api/account/crop-activities/{$activity->id}/smart-actions/soil-test"];
}

/** A second active crop on the same farm, copied from the first (set up directly, as the wizard needs a mapped farm). */
function soilTestSecondCrop(TestCase $test, array $setup): array
{
    $copy = FarmCropCycle::query()->findOrFail($setup['cycle_id'])->replicate();
    $copy->forceFill(['creation_key' => (string) Str::uuid(), 'timeline_generated_at' => null, 'timeline_alert_seen_at' => null])->save();
    $test->postJson("/api/account/farm-crops/{$copy->id}/timeline/generate")->assertOk();

    return soilTestActivity($copy->id, $setup['template']);
}

/** Saves a report through the API (multipart when files are given) with a new or the given Idempotency-Key. */
function soilTestCreate(TestCase $test, string $url, array $data, ?string $key = null): TestResponse
{
    return $test->post("$url/reports", $data, ['Accept' => 'application/json', 'Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/** Draws the same square boundary on a crop directly; SQLite stores the GeoJSON as text. */
function soilTestBoundary(int $cycleId): void
{
    DB::table('farm_crop_cycles')->where('id', $cycleId)->update(['boundary' => json_encode(cropManagerPolygon(), JSON_THROW_ON_ERROR), 'boundary_source' => 'manual']);
}

function soilTestPdf(string $name = 'report.pdf', int $kb = 200): UploadedFile
{
    return UploadedFile::fake()->create($name, $kb, 'application/pdf');
}

/** A small real PDF with the given number of pages, so its pages can be counted. */
function soilTestRealPdf(int $pages = 1, string $name = 'report.pdf'): UploadedFile
{
    $kids = implode(' ', array_map(fn (int $page): string => ($page + 3).' 0 R', range(0, $pages - 1)));
    $objects = "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [$kids] /Count $pages >> endobj\n";
    foreach (range(0, $pages - 1) as $page) {
        $objects .= ($page + 3)." 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >> endobj\n";
    }

    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n{$objects}trailer << /Root 1 0 R >>\n%%EOF\n");
}
