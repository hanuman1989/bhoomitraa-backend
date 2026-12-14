<?php

use App\Models\CropStage;
use App\Models\CropStageTimeline;
use App\Models\Season;
use Database\Seeders\CropCategorySeeder;
use Database\Seeders\CropSeeder;
use Database\Seeders\CropStageSeeder;
use Database\Seeders\CropStageTimelineSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('imports the original timeline ranges and safely reruns alongside a timeline with selected applicability', function () {
    $this->seed([CropCategorySeeder::class, CropSeeder::class, CropStageSeeder::class]);
    $stage = CropStage::query()->where('code', 'seed-imbibition')->whereHas('crop', fn ($query) => $query->where('slug', 'mustard'))->firstOrFail();
    $specific = CropStageTimeline::factory()->for($stage)->create([
        'region_scope' => 'specific', 'variety_scope' => 'specific', 'season_scope' => 'specific',
    ]);
    $specific->seasons()->attach(Season::factory()->create());

    $this->seed(CropStageTimelineSeeder::class);
    $imported = CropStageTimeline::query()->where('crop_stage_id', $stage->id)->whereKeyNot($specific->id)->firstOrFail();
    $imported->update(['days_after_sowing_max' => 8, 'is_active' => false]);
    $this->artisan('db:seed', ['--class' => CropStageTimelineSeeder::class])
        ->expectsOutputToContain('Timeline records created: 0')->expectsOutputToContain('Timeline records updated: 1')->assertSuccessful();

    $this->assertDatabaseCount('crop_stage_timelines', 34);
    expect($specific->refresh()->days_after_sowing_max)->toBe(10);
    expect($specific->seasons()->count())->toBe(1);
    expect($imported->refresh()->days_after_sowing_max)->toBe(2);
    expect(CropStageTimeline::query()->where('is_active', true)->count())->toBe(33);

    $records = File::json(database_path(CropStageTimelineSeeder::FILE), JSON_THROW_ON_ERROR);
    $timelines = CropStageTimeline::query()->where('is_active', true)->with('cropStage.crop')->get()
        ->keyBy(fn (CropStageTimeline $timeline): string => $timeline->cropStage->crop->slug.':'.$timeline->cropStage->code);
    foreach ($records as $record) {
        $timeline = $timelines[$record['crop_slug'].':'.$record['stage_code']];
        $attributes = $timeline->only(['region_scope', 'variety_scope', 'season_scope', 'days_after_sowing_min', 'days_after_sowing_max']);
        expect($attributes)->toMatchArray(array_intersect_key($record, $attributes));
    }
});
