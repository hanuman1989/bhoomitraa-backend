<?php

use App\Models\Crop;
use App\Models\SowingMethod;
use App\Models\SowingMethodImage;
use Database\Seeders\CropCategorySeeder;
use Database\Seeders\CropSeeder;
use Database\Seeders\SowingMethodSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('imports the full sowing catalogue and preserves source content, crop links, and image paths on rerun', function () {
    Crop::factory()->create(['slug' => 'unrelated']);
    $this->seed([CropCategorySeeder::class, CropSeeder::class, SowingMethodSeeder::class]);
    $this->seed(SowingMethodSeeder::class);

    $this->assertDatabaseCount('sowing_methods', 7);
    $this->assertDatabaseCount('sowing_method_translations', 14);
    $this->assertDatabaseCount('sowing_method_images', 18);
    $this->assertDatabaseCount('sowing_method_crops', 33);
    $catalogue = SowingMethod::query()->where('is_active', true)->with(['translations', 'images', 'crops'])->get()->keyBy('slug');
    expect($catalogue)->toHaveCount(7);
    foreach (File::json(database_path(SowingMethodSeeder::FILE), JSON_THROW_ON_ERROR) as $record) {
        $method = $catalogue[$record['slug']];
        expect($method->crops->pluck('slug')->sort()->values()->all())->toBe(collect($record['crops'])->pluck('crop_slug')->sort()->values()->all());
        expect($method->images->pluck('image')->all())->toBe(array_column($record['images'], 'image'));
        foreach ($record['translation'] as $translation) {
            expect($method->translations->firstWhere('locale', $translation['locale'])->only(SowingMethod::TRANSLATED_FIELDS))
                ->toMatchArray(array_intersect_key($translation, array_flip(SowingMethod::TRANSLATED_FIELDS)));
        }
    }
});

test('reuses matching records, fills missing children and reports unavailable crop slugs', function () {
    $crop = Crop::factory()->create(['slug' => 'pearl-millet']);
    $other = Crop::factory()->create(['slug' => 'local-crop']);
    $method = SowingMethod::factory()->create(['slug' => 'broadcasting', 'code' => 'broadcasting', 'sort_order' => 99, 'is_active' => false]);
    $method->translations()->create(['locale' => 'en', 'title' => 'Local title']);
    [$record] = File::json(database_path(SowingMethodSeeder::FILE), JSON_THROW_ON_ERROR);
    $method->images()->create(['image' => $record['images'][0]['image'], 'sort_order' => 42]);
    $method->crops()->attach($other->id);
    $record['crops'][] = ['crop_slug' => $crop->slug];
    File::partialMock()->shouldReceive('json')->with(database_path(SowingMethodSeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([$record]);

    $this->artisan('db:seed', ['--class' => SowingMethodSeeder::class])
        ->expectsOutputToContain('Existing methods reused: 1')->expectsOutputToContain('Missing crop slugs: sorghum, soybean, sesame')->assertSuccessful();

    expect($method->refresh()->only(['is_active', 'sort_order']))->toBe(['is_active' => true, 'sort_order' => 99]);
    expect($method->translations()->where('locale', 'en')->value('title'))->toBe('Local title');
    expect($method->images()->where('image', $record['images'][0]['image'])->value('sort_order'))->toBe(42);
    expect($method->crops()->pluck('crops.id')->sort()->values()->all())->toBe([$crop->id, $other->id]);
    $this->assertDatabaseCount('sowing_method_translations', 2);
    $this->assertDatabaseCount('sowing_method_images', 4);
});

test('rolls back the method and translations when image insertion fails', function () {
    SowingMethodImage::creating(fn () => throw new RuntimeException('Simulated image failure'));

    expect(fn () => $this->seed(SowingMethodSeeder::class))->toThrow(RuntimeException::class, 'Its transaction was rolled back.');
    $this->assertDatabaseCount('sowing_methods', 0);
    $this->assertDatabaseCount('sowing_method_translations', 0);
    $this->assertDatabaseCount('sowing_method_images', 0);
});
