<?php

use App\Models\CropCategory;
use Database\Seeders\CropCategorySeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

test('the seeder imports translated categories and skips existing slugs on every run', function () {
    $existing = CropCategory::factory()->withEnglishName('Local cereals')->create(['slug' => 'cereals']);

    $this->seed(CropCategorySeeder::class);
    $this->seed(CropCategorySeeder::class);

    expect(CropCategory::query()->orderBy('slug')->pluck('slug')->all())->toBe([
        'cereals', 'fruits', 'millets', 'mushroom', 'oilseeds', 'pulses', 'spices', 'sugar-crops', 'vegetables',
    ]);
    $this->assertDatabaseCount('crop_category_translations', 17);

    $existing->refresh();
    expect($existing->is_active)->toBeFalse();
    expect($existing->translations->pluck('name', 'locale')->all())->toBe(['en' => 'Local cereals']);

    $fruits = CropCategory::query()->with('translations')->where('slug', 'fruits')->firstOrFail();
    expect($fruits->is_active)->toBeTrue();
    expect($fruits->translations->pluck('name', 'locale')->all())->toBe(['en' => 'Fruits', 'hi' => 'फल वाली फसलें']);
    expect($fruits->translations->firstWhere('locale', 'en')->description)
        ->toBe('Farmers grow these crops for edible fruits such as mango, guava, papaya and dragon fruit.');
});
