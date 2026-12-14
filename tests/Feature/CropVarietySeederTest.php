<?php

use App\Models\Crop;
use App\Models\CropVariety;
use Database\Seeders\CropVarietySeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('imports only complete maturity ranges and does not create duplicates', function () {
    Crop::factory()->create(['slug' => 'wheat']);
    [$first, $second, $third, $fourth] = File::json(database_path(CropVarietySeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(CropVarietySeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([
        [...$first, 'maturity_days_min' => 90, 'maturity_days_max' => 110],
        [...$second, 'maturity_days_min' => 90], [...$third, 'maturity_days_max' => 110], $fourth,
    ]);

    $this->artisan('db:seed', ['--class' => CropVarietySeeder::class])
        ->expectsOutputToContain('Missing maturity values: 3')->assertSuccessful();
    $this->seed(CropVarietySeeder::class);

    $this->assertDatabaseCount('crop_varieties', 1);
    $this->assertDatabaseCount('crop_variety_translations', 2);
    $variety = CropVariety::query()->with(['crop', 'translations'])->where('slug', 'raj-1482')->firstOrFail();
    expect($variety->crop->slug)->toBe('wheat');
    expect($variety->maturity_days_min)->toBe(90);
    expect($variety->maturity_days_max)->toBe(110);
    expect($variety->translations->pluck('name', 'locale')->all())->toBe(['en' => 'Raj 1482', 'hi' => 'राज 1482']);
});

test('preserves existing varieties, skips missing crops and rejects invalid maturity ranges', function () {
    $crop = Crop::factory()->create(['slug' => 'wheat']);
    $existing = CropVariety::factory()->withNames('Local name')->for($crop)->create(['slug' => 'local-raj', 'variety_code' => 'WHT-RAJ1482']);
    $original = $existing->refresh()->getRawOriginal();
    [$first, $second, $third] = File::json(database_path(CropVarietySeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(CropVarietySeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([
        [...$first, 'maturity_days_min' => 90, 'maturity_days_max' => 110],
        [...$second, 'crop_slug' => 'missing', 'maturity_days_min' => 90, 'maturity_days_max' => 110],
        [...$third, 'maturity_days_min' => 90, 'maturity_days_max' => 40],
    ]);

    $this->artisan('db:seed', ['--class' => CropVarietySeeder::class])
        ->expectsOutputToContain('Existing skipped: 1')->expectsOutputToContain('Missing crops: 1')
        ->expectsOutputToContain('Invalid records: 1')->assertSuccessful();

    $this->assertDatabaseCount('crop_varieties', 1);
    $this->assertDatabaseCount('crop_variety_translations', 2);
    expect($existing->refresh()->getRawOriginal())->toBe($original);
    expect($existing->load('translations')->translatedName('en'))->toBe('Local name');
});
