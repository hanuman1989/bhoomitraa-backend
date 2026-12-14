<?php

use App\Models\Crop;
use App\Models\CropCategory;
use App\Models\CropTranslation;
use Database\Seeders\CropCategorySeeder;
use Database\Seeders\CropSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('imports the whole catalogue with both translations and does not duplicate it on rerun', function () {
    $this->seed(CropCategorySeeder::class);
    $this->seed(CropSeeder::class);
    $this->seed(CropSeeder::class);

    $this->assertDatabaseCount('crops', 52);
    $this->assertDatabaseCount('crop_translations', 104);
    expect(Crop::query()->where('is_active', true)->whereNull('image')->where('ai_diagnosis_enabled', false)->count())->toBe(52);
    $wheat = Crop::query()->with(['category', 'translations'])->where('slug', 'wheat')->firstOrFail();
    expect($wheat->category->slug)->toBe('cereals');
    expect($wheat->translations->pluck('name', 'locale')->all())->toBe(['en' => 'Wheat', 'hi' => 'गेहूँ']);
    expect($wheat->is_recommendate)->toBeTrue();
});

test('preserves existing crop fields and translations and backfills only the missing language', function () {
    $category = CropCategory::factory()->create(['slug' => 'cereals']);
    $wheat = Crop::factory()->create(['category_id' => $category->id, 'slug' => 'wheat', 'crop_code' => 'WHEAT001',
        'image' => 'crops/existing.jpg', 'is_active' => false]);
    $wheat->translations()->create(['locale' => 'en', 'name' => 'Local wheat']);
    $before = $wheat->refresh()->getRawOriginal();

    $this->seed(CropSeeder::class);

    expect($wheat->refresh()->getRawOriginal())->toBe($before);
    expect($wheat->translations->pluck('name', 'locale')->all())->toBe(['en' => 'Local wheat', 'hi' => 'गेहूँ']);
    expect(Crop::query()->orderBy('slug')->pluck('slug')->all())->toBe(['barley', 'maize', 'wheat']);
    $this->assertDatabaseCount('crop_categories', 1);
});

test('skips duplicate identifiers, cross-record conflicts and invalid rows', function () {
    $category = CropCategory::factory()->create(['slug' => 'cereals']);
    Crop::factory()->create(['category_id' => $category->id, 'slug' => 'wheat', 'crop_code' => 'OTHER']);
    Crop::factory()->create(['category_id' => $category->id, 'slug' => 'other', 'crop_code' => 'WHEAT001']);
    [$wheat, $maize] = File::json(database_path(CropSeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(CropSeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([
        $wheat, $maize, [...$maize, 'crop_code' => 'NEW001'], [...$maize, 'slug' => 'new-crop'],
        [...$maize, 'slug' => 'invalid', 'crop_code' => 'BAD001', 'crop_color' => 'blue'],
    ]);

    $this->artisan('db:seed', ['--class' => CropSeeder::class])
        ->expectsOutputToContain('Conflicting records: 1')
        ->expectsOutputToContain('Duplicate records skipped: 2')
        ->expectsOutputToContain('Invalid records: 1')
        ->assertSuccessful();

    $this->assertDatabaseCount('crops', 3);
    $this->assertDatabaseCount('crop_translations', 2);
});

test('rejects malformed JSON before importing anything', function () {
    File::partialMock()->shouldReceive('get')->with(database_path(CropSeeder::FILE), false)->andReturn('{');

    expect(fn () => $this->seed(CropSeeder::class))->toThrow(RuntimeException::class, 'Could not read crop seed JSON');
    $this->assertDatabaseCount('crops', 0);
});

test('rolls back all crop and translation writes after an unexpected failure', function () {
    $this->seed(CropCategorySeeder::class);
    CropTranslation::creating(function (CropTranslation $translation): void {
        if ($translation->name === 'Maize') {
            throw new RuntimeException('Simulated translation failure');
        }
    });

    expect(fn () => $this->seed(CropSeeder::class))->toThrow(RuntimeException::class, 'All writes were rolled back.');
    $this->assertDatabaseCount('crops', 0);
    $this->assertDatabaseCount('crop_translations', 0);
});
