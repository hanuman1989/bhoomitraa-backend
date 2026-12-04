<?php

use App\Models\Farm;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilAssessmentType;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../SoilAssessmentFixtures.php';

test('soil assessment schema import constraints and timestamp versions work on an isolated MariaDB database', function () {
    expect(app()->environment('testing'))->toBeTrue();
    $database = 'bhoomitraa_soil_refactor_test_'.bin2hex(random_bytes(6));
    expect(preg_match('/^bhoomitraa_soil_refactor_test_[a-f0-9]{12}$/D', $database))->toBe(1);
    $serverConfig = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.soil_refactor_server' => $serverConfig,
        'database.connections.soil_refactor_test' => [...$serverConfig, 'database' => $database]]);
    $server = DB::connection('soil_refactor_server');
    $original = DB::getDefaultConnection();
    $created = false;
    try {
        $server->statement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        DB::setDefaultConnection('soil_refactor_test');
        $source = getenv('SOIL_ASSESSMENT_SOURCE_DATABASE') ?: 'bhoomitraa';
        expect(preg_match('/^[a-zA-Z0-9_]+$/D', $source))->toBe(1);
        expect($source)->not->toBe($database);
        $targetTables = ['soil_assessment_types', 'soil_assessment_type_translations', 'farmer_soil_assessments', 'farmer_soil_assessment_results'];
        $tables = array_diff(array_map(fn (object $row): string => $row->TABLE_NAME,
            $server->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$source, 'BASE TABLE'])), $targetTables);
        $foreignKeys = $server->select('SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL', [$source]);
        $copied = [];
        while (count($copied) < count($tables)) {
            $progress = false;
            foreach (array_diff($tables, $copied) as $table) {
                expect(preg_match('/^[a-zA-Z0-9_]+$/D', $table))->toBe(1);
                $dependencies = array_map(fn (object $row): string => $row->REFERENCED_TABLE_NAME,
                    array_filter($foreignKeys, fn (object $row): bool => $row->TABLE_NAME === $table && $row->REFERENCED_TABLE_NAME !== $table));
                if (array_diff($dependencies, $copied) !== []) {
                    continue;
                }
                $definition = array_values((array) $server->selectOne("SHOW CREATE TABLE $source.$table"))[1];
                DB::connection('soil_refactor_test')->unprepared(str_replace(chr(96).$source.chr(96).'.', chr(96).$database.chr(96).'.', $definition));
                $copied[] = $table;
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('The source schema has an unsupported cyclic dependency.');
            }
        }
        (require database_path('migrations/2026_12_03_162021_create_soil_assessment_types_tables.php'))->up();
        (require database_path('migrations/2026_12_03_162432_create_farmer_soil_assessment_tables.php'))->up();
        soilAssessmentLegacySchema();
        $this->seed(SoilAssessmentTypeSeeder::class);
        expect(SoilAssessmentType::count())->toBe(64);
        expect(Schema::getColumnListing('farmer_soil_assessments'))->not->toContain('farm_crop_activity_id', 'revision', 'crop_performance');

        $farm = Farm::factory()->create();
        $context = app(SoilAssessmentContextResolver::class)->forFarm($farm->user_id, (string) $farm->id);
        $date = now()->subDay()->format('Y-m-d H:i:s.u');
        $snapshot = json_encode($context->areaSnapshot, JSON_THROW_ON_ERROR);
        $profileId = DB::table('farm_soil_profiles')->insertGetId(['farm_id' => $farm->id, 'area_scope' => 'farm', 'area_snapshot' => $snapshot,
            'soil_texture' => 'loamy', 'soil_color' => 'black', 'water_behavior' => 'retains_moisture', 'source' => 'farmer',
            'recorded_at' => $date, 'created_at' => $date, 'updated_at' => $date]);
        $oldId = DB::table('farm_soil_assessments')->insertGetId(['farm_id' => $farm->id, 'farm_crop_cycle_id' => null,
            'farm_soil_profile_id' => $profileId, 'area_scope' => 'farm', 'area_snapshot' => $snapshot, 'soil_moisture' => 'unknown',
            'soil_problems' => '[]', 'source' => 'farmer', 'assessed_at' => $date, 'created_at' => $date, 'updated_at' => $date]);
        $this->artisan('soil-assessments:migrate', ['--apply' => true])->assertSuccessful();
        $this->artisan('soil-assessments:migrate', ['--verify' => true])->assertSuccessful();
        $assessment = FarmerSoilAssessment::with('results.option')->findOrFail($oldId);
        expect($assessment->answers()['soil_texture'])->toBe('loamy');
        expect($assessment->answers()['soil_problems'])->toBe([]);
        expect($assessment->assessed_at->format('Y-m-d H:i:s.u'))->toBe($date);
        expect(fn () => $assessment->results()->create(['assessment_type' => 'soil_texture', 'soil_assessment_type_id' => null, 'other_type' => null]))->toThrow(QueryException::class);
        expect(fn () => $assessment->results()->create(['assessment_type' => 'invalid_category', 'other_type' => 'unknown']))->toThrow(QueryException::class);

        $this->freezeTime();
        $draft = FarmerSoilAssessment::factory()->create();
        $version = $draft->version();
        $draft->notes = 'First';
        $draft->saveVersion();
        $next = $draft->fresh()->version();
        $draft->notes = 'Second';
        $draft->saveVersion();
        expect($next)->toBeGreaterThan($version);
        expect($draft->fresh()->version())->toBeGreaterThan($next);
        $this->assertDatabaseCount('farm_soil_assessments', 1);
        Storage::fake('private');
        $headerCount = FarmerSoilAssessment::count();
        $resultCount = DB::table('farmer_soil_assessment_results')->count();
        (require database_path('migrations/2026_12_03_183635_drop_legacy_soil_assessment_tables.php'))->up();
        $oldCropSoil = require database_path('migrations/2026_12_04_043211_drop_obsolete_farm_crop_soil_assessments_table.php');
        $oldCropSoil->down();
        $oldCropSoil->up();
        expect(Schema::hasTable('farm_crop_soil_assessments'))->toBeFalse();
        foreach (['farm_soil_assessment_drafts', 'farm_soil_assessments', 'farm_soil_profiles'] as $table) {
            expect(Schema::hasTable($table))->toBeFalse();
        }
        expect(FarmerSoilAssessment::count())->toBe($headerCount);
        expect(DB::table('farmer_soil_assessment_results')->count())->toBe($resultCount);
        expect(Storage::disk('private')->allFiles('soil-assessment-retirement'))->toHaveCount(1);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('soil_refactor_test');
        if ($created && preg_match('/^bhoomitraa_soil_refactor_test_[a-f0-9]{12}$/D', $database) === 1) {
            $server->statement('DROP DATABASE '.$database);
        }
        DB::purge('soil_refactor_server');
    }
})->skip(fn (): bool => getenv('SOIL_ASSESSMENT_MARIADB') !== '1', 'Set SOIL_ASSESSMENT_MARIADB=1 to use a new disposable MariaDB database.');
