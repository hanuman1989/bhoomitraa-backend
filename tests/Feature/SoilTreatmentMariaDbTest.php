<?php

use App\Models\SoilProblem;
use App\Models\SoilTreatment;
use App\Services\SoilTreatmentManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../SoilTreatmentFixtures.php';

test('treatment schema Unicode mappings version checks locks and media work on isolated MariaDB', function () {
    expect(app()->environment('testing'))->toBeTrue();
    $database = 'bhoomitraa_soil_treatment_test_'.bin2hex(random_bytes(6));
    expect(preg_match('/^bhoomitraa_soil_treatment_test_[a-f0-9]{12}$/D', $database))->toBe(1);
    $serverConfig = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.treatment_server' => $serverConfig,
        'database.connections.treatment_test' => [...$serverConfig, 'database' => $database],
        'database.connections.treatment_competitor' => [...$serverConfig, 'database' => $database]]);
    $server = DB::connection('treatment_server');
    $original = DB::getDefaultConnection();
    $created = false;
    try {
        $server->statement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        DB::setDefaultConnection('treatment_test');
        $source = getenv('SOIL_TREATMENT_SOURCE_DATABASE') ?: 'bhoomitraa';
        expect(preg_match('/^[a-zA-Z0-9_]+$/D', $source))->toBe(1);
        expect($source)->not->toBe($database);
        $targets = ['soil_treatments', 'soil_treatment_translations', 'soil_treatment_images', 'soil_problem_treatments', 'soil_treatment_fertilizers'];
        $tables = array_diff(array_map(fn (object $row): string => $row->TABLE_NAME,
            $server->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$source, 'BASE TABLE'])), $targets);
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
                DB::connection('treatment_test')->unprepared(str_replace(chr(96).$source.chr(96).'.', chr(96).$database.chr(96).'.', $definition));
                $copied[] = $table;
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('Unsupported schema dependency cycle.');
            }
        }
        (require database_path('migrations/2026_12_04_135013_create_soil_treatment_manager_tables.php'))->up();
        expect(array_map(fn (string $table): int => count(Schema::getColumnListing($table)), $targets))->toBe([15, 12, 6, 11, 4]);
        Storage::fake('public');
        $manager = app(SoilTreatmentManager::class);
        $treatment = $manager->saveBasic(null, treatmentBasicPayload());
        $treatment = $manager->saveImages($treatment, treatmentWritePayload($treatment), []);
        $treatment = $manager->saveTranslations($treatment, treatmentWritePayload($treatment, ['translations' => treatmentTranslations()]));
        $problem = SoilProblem::factory()->withTranslations()->create();
        $fertilizer = treatmentEligibleFertilizer();
        $treatment = $manager->saveRelations($treatment, treatmentWritePayload($treatment, [
            'problem_mappings' => [['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected']]],
            'fertilizer_ids' => [$fertilizer->id],
        ]));
        expect($treatment->fresh()->completed_step)->toBe(4);
        expect($treatment->translations()->where('locale', 'hi')->firstOrFail()->name)->toBe('उदाहरण उपचार');
        expect(fn () => SoilTreatment::factory()->create(['slug' => $treatment->slug]))->toThrow(QueryException::class);
        expect(fn () => $treatment->translations()->create(['locale' => 'hi', 'name' => 'Duplicate', 'description' => 'Duplicate']))->toThrow(QueryException::class);
        expect(fn () => $problem->delete())->toThrow(QueryException::class);
        expect(fn () => $fertilizer->delete())->toThrow(QueryException::class);
        $stamp = treatmentWritePayload($treatment);
        $manager->saveBasic($treatment, treatmentWritePayload($treatment, ['sort_order' => 8]));
        expect(fn () => $manager->saveBasic($treatment, [...$stamp, 'sort_order' => 1]))->toThrow(HttpException::class);

        $competitor = DB::connection('treatment_competitor');
        $competitor->statement('SET innodb_lock_wait_timeout = 1');
        DB::beginTransaction();
        try {
            $manager->saveBasic($treatment, treatmentWritePayload($treatment, ['sort_order' => 3]));
            expect(fn () => $competitor->table('soil_treatments')->where('id', $treatment->id)->update(['sort_order' => 9]))
                ->toThrow(QueryException::class);
        } finally {
            DB::rollBack();
        }
        expect($treatment->fresh()->sort_order)->toBe(8);

        DB::beginTransaction();
        try {
            $changed = $manager->saveImages($treatment, treatmentWritePayload($treatment), ['new' => UploadedFile::fake()->image('test.jpg')]);
            $path = $changed->images()->sole()->image;
            Storage::disk('public')->assertExists($path);
        } finally {
            DB::rollBack();
        }
        Storage::disk('public')->assertMissing($path);
        expect($treatment->images()->count())->toBe(0);
        expect($manager->delete($treatment, treatmentWritePayload($treatment)))->toBeTrue();
        $this->assertDatabaseCount('soil_treatment_translations', 0);
        $this->assertDatabaseCount('soil_problem_treatments', 0);
        $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
        $this->assertModelExists($problem);
        $this->assertModelExists($fertilizer);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('treatment_test');
        DB::purge('treatment_competitor');
        if ($created && preg_match('/^bhoomitraa_soil_treatment_test_[a-f0-9]{12}$/D', $database) === 1) {
            $server->statement('DROP DATABASE '.$database);
        }
        DB::purge('treatment_server');
    }
})->skip(fn (): bool => getenv('SOIL_TREATMENT_MARIADB') !== '1', 'Set SOIL_TREATMENT_MARIADB=1 for the isolated native database check.');
