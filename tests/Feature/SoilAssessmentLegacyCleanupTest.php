<?php

use App\Models\Farm;
use App\Models\FarmerSoilAssessment;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../SoilAssessmentFixtures.php';

uses(LazilyRefreshDatabase::class);

function soilCleanupLegacyFarm(): array
{
    soilAssessmentLegacySchema();
    $farm = Farm::factory()->create();
    $context = app(SoilAssessmentContextResolver::class)->forFarm($farm->user_id, (string) $farm->id);
    $date = now()->subDay()->format('Y-m-d H:i:s.u');
    $snapshot = json_encode($context->areaSnapshot, JSON_THROW_ON_ERROR);
    $profile = DB::table('farm_soil_profiles')->insertGetId(['farm_id' => $farm->id, 'area_scope' => 'farm', 'area_snapshot' => $snapshot,
        'soil_texture' => 'loamy', 'soil_color' => 'black', 'water_behavior' => 'retains_moisture', 'source' => 'farmer',
        'recorded_at' => $date, 'created_at' => $date, 'updated_at' => $date]);
    $id = DB::table('farm_soil_assessments')->insertGetId(['farm_id' => $farm->id, 'farm_soil_profile_id' => $profile,
        'area_scope' => 'farm', 'area_snapshot' => $snapshot, 'soil_moisture' => 'unknown', 'soil_problems' => '[]',
        'notes' => 'Preserve original notes', 'source' => 'farmer', 'assessed_at' => $date, 'created_at' => $date, 'updated_at' => $date]);

    return ['farm' => $farm, 'id' => $id, 'profile_id' => $profile];
}

function soilCleanupMigration(): \Illuminate\Database\Migrations\Migration
{
    return require database_path('migrations/2026_12_03_183635_drop_legacy_soil_assessment_tables.php');
}

test('fresh installations contain only the normalized Soil Assessment tables', function () {
    // Trigger the test database migrations before inspecting the final schema.
    FarmerSoilAssessment::query()->count();

    foreach (['farm_soil_assessment_drafts', 'farm_soil_assessments', 'farm_soil_profiles'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
    foreach (['soil_assessment_types', 'soil_assessment_type_translations', 'farmer_soil_assessments', 'farmer_soil_assessment_results'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});

test('legacy cleanup archives exact source rows and preserves normalized records and files', function () {
    Storage::fake('private');
    $old = soilCleanupLegacyFarm();
    $this->seed(SoilAssessmentTypeSeeder::class);
    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $headers = DB::table('farmer_soil_assessments')->get()->all();
    $results = DB::table('farmer_soil_assessment_results')->get()->all();
    Storage::disk('private')->put('soil-assessments/keep.jpg', 'original file');

    soilCleanupMigration()->up();

    foreach (['farm_soil_assessment_drafts', 'farm_soil_assessments', 'farm_soil_profiles'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
    expect(DB::table('farmer_soil_assessments')->get()->all())->toEqual($headers);
    expect(DB::table('farmer_soil_assessment_results')->get()->all())->toEqual($results);
    $archives = Storage::disk('private')->allFiles('soil-assessment-retirement');
    expect($archives)->toHaveCount(1);
    $archive = json_decode(Storage::disk('private')->get($archives[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($archive['tables']['farm_soil_assessments']['rows'][0])->toMatchArray(['id' => $old['id'], 'notes' => 'Preserve original notes']);
    expect($archive['tables']['farm_soil_profiles']['create_sql'])->toContain('farm_soil_profiles');
    expect($archive['verification']['conflicts'])->toBe([]);
    Storage::disk('private')->assertExists('soil-assessments/keep.jpg');
});

test('unmigrated legacy data blocks cleanup before any source table is dropped', function () {
    $old = soilCleanupLegacyFarm();
    $this->seed(SoilAssessmentTypeSeeder::class);

    expect(fn () => soilCleanupMigration()->up())->toThrow(RuntimeException::class, 'verification failed');

    $this->assertDatabaseHas('farm_soil_assessments', ['id' => $old['id']]);
    expect(Schema::hasTable('farm_soil_assessment_drafts'))->toBeTrue();
    $this->assertDatabaseCount('farmer_soil_assessments', 0);
});

test('an external foreign key blocks all legacy table drops', function () {
    $old = soilCleanupLegacyFarm();
    Schema::create('soil_cleanup_reference', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('profile_id')->constrained('farm_soil_profiles')->restrictOnDelete();
    });

    expect(fn () => soilCleanupMigration()->up())->toThrow(RuntimeException::class, 'external foreign key');

    $this->assertDatabaseHas('farm_soil_profiles', ['id' => $old['profile_id']]);
    expect(Schema::hasTable('farm_soil_assessment_drafts'))->toBeTrue();
});

test('a failed private backup prevents every legacy table drop', function () {
    $old = soilCleanupLegacyFarm();
    $this->seed(SoilAssessmentTypeSeeder::class);
    $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturn(false);
    Storage::shouldReceive('disk')->with('private')->once()->andReturn($disk);

    expect(fn () => soilCleanupMigration()->up())->toThrow(RuntimeException::class, 'no tables were removed');

    $this->assertDatabaseHas('farm_soil_assessments', ['id' => $old['id']]);
    expect(Schema::hasTable('farm_soil_assessment_drafts'))->toBeTrue();
});

test('legacy cleanup refuses a misleading rollback without its data backup', function () {
    expect(fn () => soilCleanupMigration()->down())->toThrow(RuntimeException::class, 'irreversible');
});