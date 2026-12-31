<?php

use App\Models\Crop;
use App\Models\CropStage;
use Database\Seeders\stagesAndActivities\MustardStageSeeder;
use Database\Seeders\stagesAndActivities\StagesAndActivitiesSeeder;
use Database\Seeders\stagesAndActivities\WheatStageSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

test('the main seeder imports wheat and mustard stages and is repeatable', function () {
    $wheat = Crop::factory()->create(['slug' => 'wheat']);
    $mustard = Crop::factory()->create(['slug' => 'mustard']);

    $this->seed(StagesAndActivitiesSeeder::class);
    $this->seed(StagesAndActivitiesSeeder::class);

    expect(CropStage::query()->where('crop_id', $wheat->id)->orderBy('sequence')->pluck('sequence')->all())->toBe(range(1, 12))
        ->and(CropStage::query()->where('crop_id', $mustard->id)->orderBy('sequence')->pluck('sequence')->all())->toBe(range(1, 15));
    $this->assertDatabaseCount('crop_stage_translations', 54);
    $this->assertDatabaseCount('activity_categories', 36);
});

test('each crop seeder imports only its own crop', function (string $seeder, string $slug, int $count) {
    Crop::factory()->create(['slug' => 'wheat']);
    Crop::factory()->create(['slug' => 'mustard']);

    $this->seed($seeder);

    $this->assertDatabaseCount('crop_stages', $count);
    expect(CropStage::query()->whereRelation('crop', 'slug', $slug)->count())->toBe($count);
})->with([
    'wheat' => [WheatStageSeeder::class, 'wheat', 12],
    'mustard' => [MustardStageSeeder::class, 'mustard', 15],
]);

test('existing stages are skipped without being changed', function () {
    $wheat = Crop::factory()->create(['slug' => 'wheat']);
    $stage = CropStage::factory()->for($wheat)->create(['code' => 'germination', 'sequence' => 1, 'is_active' => false]);
    $stage->translations()->create(['locale' => 'en', 'name' => 'Edited name']);

    $this->artisan('db:seed', ['--class' => WheatStageSeeder::class])
        ->expectsOutputToContain('Crop stages created: 11')->expectsOutputToContain('Duplicates skipped: 1')->assertSuccessful();

    $this->assertDatabaseCount('crop_stages', 12);
    expect($stage->refresh()->is_active)->toBeFalse()
        ->and($stage->translations()->pluck('name')->all())->toBe(['Edited name']);
});

test('a stage whose sequence is taken by another stage is skipped with a warning', function () {
    $wheat = Crop::factory()->create(['slug' => 'wheat']);
    CropStage::factory()->for($wheat)->create(['code' => 'custom-stage', 'sequence' => 3]);

    $this->artisan('db:seed', ['--class' => WheatStageSeeder::class])
        ->expectsOutputToContain('Skipped wheat/crown-root-initiation: sequence 3 is already used by custom-stage.')->assertSuccessful();

    $this->assertDatabaseCount('crop_stages', 12);
    $this->assertDatabaseMissing('crop_stages', ['code' => 'crown-root-initiation']);
});

test('missing crops are skipped', function () {
    Crop::factory()->create(['slug' => 'wheat']);

    $this->artisan('db:seed', ['--class' => StagesAndActivitiesSeeder::class])
        ->expectsOutputToContain('Missing crop slugs: mustard')->assertSuccessful();

    $this->assertDatabaseCount('crop_stages', 12);
});
