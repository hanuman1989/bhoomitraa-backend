<?php

use App\Models\Crop;
use App\Models\CropFieldLayout;
use App\Models\SowingMethod;
use Database\Seeders\CropCategorySeeder;
use Database\Seeders\CropFieldLayoutSeeder;
use Database\Seeders\CropSeeder;
use Database\Seeders\SowingMethodSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('imports the eight completed layouts using current IDs and ignores the draft on every run', function () {
    Crop::factory()->create(['slug' => 'unrelated']);
    $this->seed([CropCategorySeeder::class, CropSeeder::class, SowingMethodSeeder::class]);
    $this->artisan('db:seed', ['--class' => CropFieldLayoutSeeder::class])
        ->expectsOutputToContain('Incomplete wizard drafts skipped: 1')->expectsOutputToContain('Field layouts inserted: 8')->assertSuccessful();
    $this->seed(CropFieldLayoutSeeder::class);

    $this->assertDatabaseCount('crop_field_layouts', 8);
    $this->assertDatabaseCount('crop_field_layout_translations', 16);
    $this->assertDatabaseCount('crop_field_layout_crops', 11);
    $layouts = CropFieldLayout::query()->where('is_active', true)->whereNull('wizard_draft')->with(['crops', 'sowingMethod', 'translations'])->get();
    expect($layouts)->toHaveCount(8);
    foreach (File::json(database_path(CropFieldLayoutSeeder::FILE), JSON_THROW_ON_ERROR) as $record) {
        if ($record['wizard_draft'] !== null) {
            continue;
        }
        $layout = $layouts->first(fn (CropFieldLayout $layout): bool => $layout->sowingMethod->slug === $record['sowing_method_slug']
            && $layout->layout_type === $record['layout_type'] && $layout->configuration === $record['configuration']);
        expect($layout->crop_variety_id)->toBeNull();
        expect($layout->crops->pluck('slug')->sort()->values()->all())->toBe(collect($record['crops'])->pluck('crop_slug')->sort()->values()->all());
        expect($layout->translations->firstWhere('locale', 'hi')->title)->toBe(collect($record['translation'])->firstWhere('locale', 'hi')['title']);
    }
});

test('matches a partial layout without overwriting its translation and skips missing dependencies', function () {
    $wheat = Crop::factory()->create(['slug' => 'wheat']);
    $groundnut = Crop::factory()->create(['slug' => 'groundnut']);
    $mustard = Crop::factory()->create(['slug' => 'mustard']);
    $method = SowingMethod::factory()->create(['slug' => 'line-sowing']);
    $layout = CropFieldLayout::factory()->create([
        'sowing_method_id' => $method->id, 'crop_scope' => 'specific', 'crop_variety_id' => null,
        'layout_type' => 'individual_row', 'configuration' => ['plant_spacing_m' => 0.1, 'row_spacing_m' => 0.3],
        'farming_type' => 'open_field', 'growing_system' => 'soil_based', 'is_active' => false, 'wizard_draft' => null,
    ]);
    $layout->crops()->attach($wheat);
    $layout->translations()->create(['locale' => 'en', 'title' => 'Existing English']);
    $records = File::json(database_path(CropFieldLayoutSeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(CropFieldLayoutSeeder::FILE), JSON_THROW_ON_ERROR)
        ->andReturn([$records[7], $records[1], $records[3]]);

    $this->artisan('db:seed', ['--class' => CropFieldLayoutSeeder::class])
        ->expectsOutputToContain('Existing field layouts reused: 1')
        ->expectsOutputToContain('Missing crop slugs: pearl-millet, sorghum')
        ->expectsOutputToContain('Missing sowing method slugs: dibbling')->assertSuccessful();

    $this->assertDatabaseCount('crop_field_layouts', 1);
    expect($layout->refresh()->is_active)->toBeTrue();
    expect($layout->crops()->pluck('crops.id')->sort()->values()->all())->toBe([$wheat->id, $groundnut->id, $mustard->id]);
    expect($layout->translations()->where('locale', 'en')->value('title'))->toBe('Existing English');
    $this->assertDatabaseCount('crop_field_layout_translations', 2);
});
