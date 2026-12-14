<?php

use App\Models\SoilAssessmentType;
use App\Models\SoilAssessmentTypeTranslation;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;

uses(LazilyRefreshDatabase::class);

test('skips slugs already present in another assessment type and imports the first valid source occurrence', function () {
    $existing = SoilAssessmentType::factory()->create(['assessment_type' => 'soil_color', 'slug' => 'loamy']);
    [$record] = File::json(database_path(SoilAssessmentTypeSeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(SoilAssessmentTypeSeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([
        $record, [...$record, 'slug' => 'new-soil', 'assessment_type' => 'invalid'],
        [...$record, 'slug' => 'new-soil'], [...$record, 'slug' => 'new-soil', 'assessment_type' => 'soil_color'],
        [...$record, 'slug' => 'missing-hindi', 'translation' => [$record['translation'][0]]],
    ]);

    $this->artisan('db:seed', ['--class' => SoilAssessmentTypeSeeder::class])
        ->expectsOutputToContain('Existing database slugs skipped: 1')
        ->expectsOutputToContain('Duplicate JSON slugs skipped: 1')
        ->expectsOutputToContain('Invalid records skipped: 2')->assertSuccessful();

    expect($existing->translations()->count())->toBe(0);
    $option = SoilAssessmentType::query()->where('slug', 'new-soil')->with('translations')->sole();
    expect($option->assessment_type)->toBe('soil_texture');
    expect($option->getRawOriginal('created_at'))->toBe($record['created_at']);
    expect($option->translations->map->only(['locale', 'title', 'short_description', 'description'])->all())->toBe($record['translation']);
    $this->assertDatabaseCount('soil_assessment_type_translations', 2);
});

test('imports reserved slugs once per assessment type', function (string $slug) {
    SoilAssessmentType::factory()->create(['assessment_type' => 'soil_texture', 'slug' => $slug]);
    [$record] = File::json(database_path(SoilAssessmentTypeSeeder::FILE), JSON_THROW_ON_ERROR);
    File::partialMock()->shouldReceive('json')->with(database_path(SoilAssessmentTypeSeeder::FILE), JSON_THROW_ON_ERROR)->andReturn([
        [...$record, 'slug' => $slug],
        [...$record, 'slug' => $slug, 'assessment_type' => 'soil_problems'],
        [...$record, 'slug' => $slug, 'assessment_type' => 'soil_problems'],
    ]);

    $this->seed(SoilAssessmentTypeSeeder::class);
    $this->seed(SoilAssessmentTypeSeeder::class);

    $this->assertDatabaseCount('soil_assessment_types', 2);
    $this->assertDatabaseCount('soil_assessment_type_translations', 2);
    $this->assertDatabaseHas('soil_assessment_types', ['assessment_type' => 'soil_problems', 'slug' => $slug]);
})->with(['other', 'unknown', 'no_problem']);

test('rejects malformed JSON before processing records', function () {
    File::partialMock()->shouldReceive('get')->with(database_path(SoilAssessmentTypeSeeder::FILE), false)->andReturn('{');

    expect(fn () => $this->seed(SoilAssessmentTypeSeeder::class))->toThrow(RuntimeException::class, 'Invalid soil assessment JSON');
    $this->assertDatabaseCount('soil_assessment_types', 0);
});

test('reports a missing source file before writing records', function () {
    $original = database_path();
    app()->useDatabasePath(sys_get_temp_dir().'/soil-assessment-seeder-'.bin2hex(random_bytes(12)));

    try {
        expect(fn () => $this->seed(SoilAssessmentTypeSeeder::class))->toThrow(RuntimeException::class, 'missing or unreadable');
    } finally {
        app()->useDatabasePath($original);
    }
});

test('rolls back the parent and its first translation if the second translation fails', function () {
    SoilAssessmentTypeTranslation::creating(function (SoilAssessmentTypeTranslation $translation): void {
        if ($translation->locale === 'hi') {
            throw new RuntimeException('Simulated translation failure');
        }
    });

    expect(fn () => $this->seed(SoilAssessmentTypeSeeder::class))->toThrow(RuntimeException::class, 'Its writes were rolled back.');
    $this->assertDatabaseCount('soil_assessment_types', 0);
    $this->assertDatabaseCount('soil_assessment_type_translations', 0);
});
