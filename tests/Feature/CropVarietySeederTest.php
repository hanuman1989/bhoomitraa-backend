<?php

use App\Models\Crop;
use App\Models\CropVariety;
use Database\Seeders\CropVarietySeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('imports a variety without both maturity values inactive, a complete one active, and creates no duplicates', function () {
    Crop::factory()->create(['slug' => 'wheat']);
    [$first, $second, $third, $fourth] = File::json(database_path(CropVarietySeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(CropVarietySeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([
        [...$first, 'maturity_days_min' => 90, 'maturity_days_max' => 110],
        [...$second, 'maturity_days_min' => 90, 'maturity_days_max' => null], [...$third, 'maturity_days_min' => null, 'maturity_days_max' => 110],
        [...$fourth, 'maturity_days_min' => null, 'maturity_days_max' => null],
    ]);

    $this->artisan('db:seed', ['--class' => CropVarietySeeder::class])
        ->expectsOutputToContain('wheat/raj-3077: imported inactive. A verified maturity source is required for publication.')
        ->expectsOutputToContain('Created: 4')->expectsOutputToContain('Imported inactive (missing maturity): 3')->assertSuccessful();
    $this->seed(CropVarietySeeder::class);

    $this->assertDatabaseCount('crop_varieties', 4);
    $this->assertDatabaseCount('crop_variety_translations', 8);
    $varieties = CropVariety::query()->with(['crop', 'translations'])->get()->keyBy('slug');
    expect($varieties->map(fn (CropVariety $variety): array => [$variety->is_active, $variety->maturity_days_min, $variety->maturity_days_max])->all())->toBe([
        'raj-1482' => [true, 90, 110], 'raj-3077' => [false, 90, null], 'raj-3765' => [false, null, 110], 'raj-3777' => [false, null, null],
    ]);
    expect($varieties['raj-1482']->crop->slug)->toBe('wheat');
    expect($varieties['raj-1482']->translations->pluck('name', 'locale')->all())->toBe(['en' => 'Raj 1482', 'hi' => 'राज 1482']);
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
