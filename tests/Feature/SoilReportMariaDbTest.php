<?php

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilReport;
use App\Services\SoilReport\SoilReportBuilder;
use App\Services\SoilReport\SoilReportPresenter;
use App\Services\SoilReport\SoilReportService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('the farmer soil reports table, its versions migration and report queries work on an isolated MariaDB copy of the schema', function () {
    expect(app()->environment('testing'))->toBeTrue();
    $database = 'bhoomitraa_soil_report_test_'.bin2hex(random_bytes(6));
    $pattern = '/^bhoomitraa_soil_report_test_[a-f0-9]{12}$/D';
    expect(preg_match($pattern, $database))->toBe(1);
    $source = getenv('SOIL_REPORT_SOURCE_DATABASE') ?: 'bhoomitraa';
    expect(preg_match('/^[a-zA-Z0-9_]+$/D', $source))->toBe(1);
    $serverConfig = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.soil_report_server' => $serverConfig,
        'database.connections.soil_report_test' => [...$serverConfig, 'database' => $database]]);
    $server = DB::connection('soil_report_server');
    $original = DB::getDefaultConnection();
    $created = false;
    try {
        $server->statement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        DB::setDefaultConnection('soil_report_test');
        // Copy the source schema (no data) in foreign key order, without the table under test.
        $tables = array_diff(array_map(fn (object $row): string => $row->TABLE_NAME,
            $server->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$source, 'BASE TABLE'])), ['farmer_soil_reports']);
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
                DB::connection('soil_report_test')->unprepared(str_replace(chr(96).$source.chr(96).'.', chr(96).$database.chr(96).'.', $definition));
                $copied[] = $table;
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('The source schema has an unsupported cyclic dependency.');
            }
        }
        $migration = require database_path('migrations/2026_12_05_134907_create_farmer_soil_reports_table.php');
        $versions = require database_path('migrations/2026_12_07_043613_add_versions_to_farmer_soil_reports_table.php');
        $migration->up();
        expect(Schema::getColumnListing('farmer_soil_reports'))->toHaveCount(14);

        // A report saved before versions existed, as version 1 stored it.
        $assessment = FarmerSoilAssessment::factory()->completed()->create();
        $legacySnapshot = ['version' => 1, 'assessment' => ['id' => $assessment->id, 'area_label' => ['en' => 'Entire farm', 'hi' => 'पूरा खेत']],
            'findings' => [], 'treatments' => [['id' => 7, 'locked' => true, 'content' => ['short_description' => ['en' => 'Gypsum', 'hi' => 'जिप्सम']]]],
            'missing_categories' => [], 'treatments_available' => true];
        $legacyId = DB::table('farmer_soil_reports')->insertGetId(['farmer_soil_assessment_id' => $assessment->id, 'farm_id' => $assessment->farm_id,
            'basis' => 'assessment', 'engine_version' => '1', 'findings_count' => 0, 'treatments_count' => 1, 'locked_count' => 1,
            'problem_ids' => '[]', 'snapshot' => json_encode($legacySnapshot), 'generated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $versions->up();
        expect(Schema::getColumnListing('farmer_soil_reports'))->toHaveCount(18);
        $legacy = FarmerSoilReport::query()->findOrFail($legacyId);
        expect($legacy->only(['revision', 'current_slot', 'superseded_at', 'content_hash']))->toBe(['revision' => 1,
            'current_slot' => FarmerSoilReport::CURRENT, 'superseded_at' => null, 'content_hash' => app(SoilReportBuilder::class)->canonicalHash($legacySnapshot)]);
        $indexes = collect(Schema::getIndexes('farmer_soil_reports'))->mapWithKeys(fn (array $index): array => [$index['name'] => [$index['columns'], $index['unique']]]);
        expect($indexes->get('uq_farmer_soil_report_current'))->toBe([['farmer_soil_assessment_id', 'current_slot'], true])
            ->and($indexes->get('uq_farmer_soil_report_revision'))->toBe([['farmer_soil_assessment_id', 'revision'], true])
            ->and($indexes->has('farmer_soil_reports_farmer_soil_assessment_id_unique'))->toBeFalse();
        expect(collect(Schema::getForeignKeys('farmer_soil_reports'))->pluck('name')->all())->toContain('fk_farmer_soil_report_assessment');
        expect(collect(Schema::getColumns('farmer_soil_reports'))->firstWhere('name', 'content_hash')['nullable'])->toBeFalse();

        // Creating returns the current version; updating turns the version 1 report into version 2.
        $service = app(SoilReportService::class);
        expect($service->generateForAssessment($assessment)->id)->toBe($legacyId);
        $result = $service->regenerate($assessment->fresh());
        $report = $result['report'];
        expect($result['changed'])->toBeTrue()->and($report->revision)->toBe(2)->and($legacy->fresh()->current_slot)->toBeNull()
            ->and($legacy->fresh()->superseded_at)->not->toBeNull();
        expect($service->regenerate($assessment->fresh()))->toMatchArray(['changed' => false])
            ->and($service->generateForAssessment($assessment->fresh())->id)->toBe($report->id);
        expect($report->fresh()->snapshot['assessment']['area_label'])->toBe(['en' => 'Entire farm', 'hi' => __('soil_assessment.areas.farm', [], 'hi')]);
        DB::table('farmer_soil_reports')->where('id', $report->id)->update(['generated_at' => '2026-12-05 10:15:02.123456']);
        expect($report->fresh()->generated_at->format('u'))->toBe('123456');
        $later = FarmerSoilAssessment::factory()->completed()->create(['user_id' => $assessment->user_id, 'farm_id' => $assessment->farm_id, 'assessed_at' => now()->addDay()]);
        $laterReport = $service->generateForAssessment($later);
        // Only current versions are compared.
        expect($service->previousComparableReport($laterReport)?->id)->toBe($report->id)
            ->and($service->newerComparableAssessment($assessment)?->id)->toBe($later->id)
            ->and(app(SoilReportPresenter::class)->report($laterReport)['comparison']['report_id'])->toBe($report->id);

        $row = fn (array $state): array => ['farmer_soil_assessment_id' => $assessment->id, 'farm_id' => $assessment->farm_id, 'basis' => 'assessment',
            'engine_version' => '2', 'findings_count' => 0, 'treatments_count' => 0, 'locked_count' => 0, 'problem_ids' => '[]', 'snapshot' => '{}',
            'content_hash' => str_repeat('0', 64), 'generated_at' => now(), 'created_at' => now(), 'updated_at' => now(), ...$state];
        // One current version per assessment, one row per revision; any number of superseded versions.
        expect(fn () => DB::table('farmer_soil_reports')->insert($row(['revision' => 3, 'current_slot' => 1])))->toThrow(UniqueConstraintViolationException::class);
        expect(fn () => DB::table('farmer_soil_reports')->insert($row(['revision' => 2, 'current_slot' => null])))->toThrow(UniqueConstraintViolationException::class);
        DB::table('farmer_soil_reports')->insert([$row(['revision' => 3, 'current_slot' => null]), $row(['revision' => 4, 'current_slot' => null])]);
        expect(fn () => DB::table('farmer_soil_reports')->insert($row(['revision' => 5, 'current_slot' => 1, 'content_hash' => null])))->toThrow(QueryException::class);
        expect(fn () => DB::table('farmer_soil_reports')->where('id', $report->id)->update(['snapshot' => '{not json']))->toThrow(QueryException::class);
        expect(fn () => DB::table('farmer_soil_assessments')->where('id', $assessment->id)->delete())->toThrow(QueryException::class);

        $cycle = FarmCropCycle::factory()->create(['farm_id' => $assessment->farm_id]);
        DB::table('farmer_soil_reports')->where('id', $report->id)->update(['farm_crop_cycle_id' => $cycle->id]);
        DB::table('farm_crop_cycles')->where('id', $cycle->id)->delete();
        expect($report->fresh()->farm_crop_cycle_id)->toBeNull();

        // Rolling back needs one report per assessment again.
        expect(fn () => $versions->down())->toThrow(RuntimeException::class, 'Cannot roll back farmer_soil_reports versions');
        expect(Schema::getColumnListing('farmer_soil_reports'))->toHaveCount(18);
        DB::table('farmer_soil_reports')->whereNull('current_slot')->delete();
        $versions->down();
        expect(Schema::getColumnListing('farmer_soil_reports'))->toHaveCount(14)
            ->and(collect(Schema::getIndexes('farmer_soil_reports'))->firstWhere('name', 'farmer_soil_reports_farmer_soil_assessment_id_unique')['unique'] ?? null)->toBeTrue()
            ->and(collect(Schema::getForeignKeys('farmer_soil_reports'))->pluck('name')->all())->toContain('fk_farmer_soil_report_assessment');

        $migration->down();
        expect(Schema::hasTable('farmer_soil_reports'))->toBeFalse();
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('soil_report_test');
        if ($created && preg_match($pattern, $database) === 1) {
            $server->statement('DROP DATABASE '.$database);
        }
        DB::purge('soil_report_server');
    }
})->skip(fn (): bool => getenv('SOIL_REPORT_MARIADB') !== '1', 'Set SOIL_REPORT_MARIADB=1 to run the isolated native database check.');
