<?php

use App\Models\Crop;
use App\Models\CropStage;
use Database\Seeders\CropCategorySeeder;
use Database\Seeders\CropSeeder;
use Database\Seeders\CropStageSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

test('imports the catalogue, updates matching stages and translations, and is repeatable', function () {
    $this->seed([CropCategorySeeder::class, CropSeeder::class]);
    $mustard = Crop::query()->where('slug', 'mustard')->firstOrFail();
    $first = CropStage::factory()->for($mustard)->create(['code' => 'seed-imbibition', 'sequence' => 2, 'is_active' => false]);
    CropStage::factory()->for($mustard)->create(['code' => 'germination', 'sequence' => 1]);
    $first->translations()->create(['locale' => 'en', 'name' => 'Old name']);

    $this->seed(CropStageSeeder::class);
    $this->artisan('db:seed', ['--class' => CropStageSeeder::class])
        ->expectsOutputToContain('Crop stages updated: 0')->expectsOutputToContain('Translations updated: 0')->assertSuccessful();

    $this->assertDatabaseCount('crop_stages', 33);
    $this->assertDatabaseCount('crop_stage_translations', 66);
    expect(CropStage::query()->where('is_active', true)->count())->toBe(33);
    expect(CropStage::query()->where('crop_id', $mustard->id)->count())->toBe(21);
    expect($first->refresh()->sequence)->toBe(1);
    expect($first->load('translations')->translatedName('en'))->toBe('Seed Imbibition');
    expect($first->translatedName('hi'))->toBe('बीज द्वारा जल अवशोषण');
});

test('skips missing crops and leaves unrelated stages intact', function () {
    $wheat = Crop::factory()->create(['slug' => 'wheat']);
    $custom = CropStage::factory()->for($wheat)->create(['code' => 'custom-stage', 'sequence' => 100, 'is_active' => false]);

    $this->artisan('db:seed', ['--class' => CropStageSeeder::class])
        ->expectsOutputToContain('Skipped records: 21')->expectsOutputToContain('Missing crop slugs: mustard')->assertSuccessful();

    $this->assertDatabaseCount('crop_stages', 13);
    expect($custom->refresh()->is_active)->toBeFalse();
});
