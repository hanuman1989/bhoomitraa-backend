<?php

use App\Models\ActivityCategory;
use Database\Seeders\stagesAndActivities\ActivityCategorySeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('imports the activity category catalogue and updates matching records without duplicates', function () {
    $existing = ActivityCategory::factory()->withNames('Old name')->create(['slug' => 'farm-planning']);
    $createdAt = $existing->refresh()->getRawOriginal('created_at');
    $unrelated = ActivityCategory::factory()->create(['slug' => 'unrelated']);

    $this->seed(ActivityCategorySeeder::class);
    $this->artisan('db:seed', ['--class' => ActivityCategorySeeder::class])
        ->expectsOutputToContain('Activity categories created: 0')->expectsOutputToContain('Activity categories updated: 0')
        ->expectsOutputToContain('Translations updated: 0')->expectsOutputToContain('Invalid records: 0')->assertSuccessful();

    $this->assertDatabaseCount('activity_categories', 37);
    $this->assertDatabaseCount('activity_category_translations', 72);
    expect($existing->refresh()->getRawOriginal('created_at'))->toBe($createdAt);
    expect($unrelated->refresh()->is_active)->toBeFalse();
    $records = File::json(database_path(ActivityCategorySeeder::FILE), JSON_THROW_ON_ERROR);
    $categories = ActivityCategory::query()->with('translations')->where('is_active', true)->where('is_system', true)->get()->keyBy('slug');
    expect($categories)->toHaveCount(36);
    foreach ($records as $record) {
        $category = $categories[$record['slug']];
        expect($category->icon)->toBe($record['icon']);
        expect($category->translations->sortBy('locale')->values()->map->only(['locale', 'name', 'description'])->all())
            ->toBe(collect($record['translation'])->sortBy('locale')->values()->all());
    }
});

test('reports invalid and duplicate category records without importing them', function () {
    [$record] = File::json(database_path(ActivityCategorySeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(ActivityCategorySeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([
        $record, $record, [...$record, 'slug' => 'invalid', 'translation' => [$record['translation'][0]]],
    ]);

    $this->artisan('db:seed', ['--class' => ActivityCategorySeeder::class])
        ->expectsOutputToContain('Skipped records: 2')->expectsOutputToContain('Invalid records: 1')->assertSuccessful();

    $this->assertDatabaseCount('activity_categories', 1);
    $this->assertDatabaseCount('activity_category_translations', 2);
});
