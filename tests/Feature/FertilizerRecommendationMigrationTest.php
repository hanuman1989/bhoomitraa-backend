<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** @param Closure(): void $test */
function withLegacyFertilizerSchema(Closure $test, bool $mysql = false): void
{
    $original = DB::getDefaultConnection();
    $name = 'fertilizer_legacy_test';
    $server = null;
    $database = null;
    if ($mysql) {
        $connection = config('database.connections.mysql');
        $database = 'bhoomitraa_fert_migration_'.bin2hex(random_bytes(6));
        $server = new PDO('mysql:host='.$connection['host'].';port='.$connection['port'].';charset=utf8mb4', $connection['username'], $connection['password'], $connection['options']);
        $server->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $connection['database'] = $database;
        $connection['url'] = null;
    } else {
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        $connection['url'] = null;
    }
    config()->set('database.connections.'.$name, $connection);
    DB::purge($name);
    DB::setDefaultConnection($name);
    try {
        foreach (['crops', 'crop_varieties', 'seasons', 'regions', 'knowledge_sources'] as $master) {
            Schema::create($master, function (Blueprint $table) use ($master): void {
                $table->engine = 'InnoDB';
                $table->id();
                if ($master === 'crop_varieties') {
                    $table->unsignedBigInteger('crop_id');
                }
                if ($master === 'regions') {
                    $table->string('region_type');
                }
            });
            DB::table($master)->insert(['id' => 1, ...match ($master) {
                'crop_varieties' => ['crop_id' => 1], 'regions' => ['region_type' => 'district'], default => [],
            }]);
        }
        foreach (['2026_11_08_080036_create_fertilizer_recommendations_table.php', '2026_11_08_080037_create_fertilizer_recommendation_nutrients_table.php', '2026_11_08_080038_create_fertilizer_recommendation_regions_table.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::create('farm_crop_fertilizer_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('fertilizer_recommendation_id')->nullable()->constrained()->nullOnDelete();
        });
        $test();
    } finally {
        DB::purge($name);
        DB::setDefaultConnection($original);
        if ($server !== null && preg_match('/\Abhoomitraa_fert_migration_[a-f0-9]{12}\z/', $database) === 1) {
            $server->exec('DROP DATABASE `'.$database.'`');
        }
    }
}

/** @param array<string, mixed> $overrides */
function insertLegacyFertilizerRecommendation(array $overrides = []): void
{
    DB::table('fertilizer_recommendations')->insert(array_replace(['id' => 5, 'crop_id' => 1, 'crop_variety_id' => 1, 'season_id' => 1,
        'recommendation_type' => 'general', 'region_scope' => 'specific', 'source_id' => 1, 'is_active' => true,
        'created_at' => '2026-11-08 10:00:00.123456', 'updated_at' => '2026-11-08 10:00:00.123456'], $overrides));
    DB::table('fertilizer_recommendation_nutrients')->insert(['id' => 7, 'fertilizer_recommendation_id' => 5,
        'nutrient_code' => 'N', 'recommended_quantity' => '80.0000', 'unit_code' => 'kg', 'area_unit_code' => 'ha',
        'created_at' => '2026-11-08 10:00:00.123456', 'updated_at' => '2026-11-08 10:00:00.123456']);
    DB::table('fertilizer_recommendation_regions')->insert(['fertilizer_recommendation_id' => 5, 'region_id' => 1]);
}

test('upgrades legacy mappings without changing IDs quantities regions or timestamps on each supported engine', function (bool $mysql) {
    if ($mysql && getenv('FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY') !== '1') {
        $this->markTestSkipped('Set FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY=1 for isolated MariaDB/MySQL migration checks.');
    }
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        $regionDefinition = Schema::getColumns('fertilizer_recommendation_regions');
        $migration = require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php');
        $migration->up();
        expect(Schema::getColumnListing('fertilizer_recommendations'))->toHaveCount(11);
        expect(Schema::getColumnListing('fertilizer_recommendation_nutrients'))->toHaveCount(10);
        foreach (['varieties', 'seasons', 'regions'] as $suffix) {
            expect(Schema::getColumnListing('fertilizer_recommendation_'.$suffix))->toHaveCount(2);
        }
        expect(Schema::getColumns('fertilizer_recommendation_regions'))->toBe($regionDefinition);
        $parent = DB::table('fertilizer_recommendations')->where('id', 5)->first();
        expect($parent->variety_scope)->toBe('specific')->and($parent->season_scope)->toBe('specific')
            ->and((bool) $parent->is_verified)->toBeFalse()->and((bool) $parent->is_active)->toBeFalse()
            ->and($parent->created_at)->toBe('2026-11-08 10:00:00.123456');
        expect(DB::table('fertilizer_recommendation_varieties')->where('fertilizer_recommendation_id', 5)->value('crop_variety_id'))->toBe(1);
        expect(DB::table('fertilizer_recommendation_seasons')->where('fertilizer_recommendation_id', 5)->value('season_id'))->toBe(1);
        expect(DB::table('fertilizer_recommendation_regions')->where('fertilizer_recommendation_id', 5)->value('region_id'))->toBe(1);
        expect(DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->value('soil_status'))->toBe('general');
        DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['recommended_quantity' => 0]);
        expect(fn () => DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['recommended_quantity' => -1]))->toThrow(QueryException::class);
        $row = (array) DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first();
        unset($row['id']);
        expect(fn () => DB::table('fertilizer_recommendation_nutrients')->insert($row))->toThrow(QueryException::class);
        DB::table('fertilizer_recommendation_nutrients')->insert([...$row, 'soil_status' => 'low']);
        DB::table('farm_crop_fertilizer_plans')->insert(['fertilizer_recommendation_id' => 5]);
        expect(fn () => DB::table('crop_varieties')->where('id', 1)->delete())->toThrow(QueryException::class);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'forward recovery');
        expect(DB::table('farm_crop_fertilizer_plans')->value('fertilizer_recommendation_id'))->toBe(5);
        DB::table('farm_crop_fertilizer_plans')->delete();
        DB::table('fertilizer_recommendations')->where('id', 5)->delete();
        foreach (['varieties', 'seasons', 'regions', 'nutrients'] as $suffix) {
            expect(DB::table('fertilizer_recommendation_'.$suffix)->count())->toBe(0);
        }
    }, $mysql);
})->with(['SQLite' => false, 'MariaDB' => true]);

test('refuses unsafe legacy conversions before creating tables or changing records', function (string $problem) {
    withLegacyFertilizerSchema(function () use ($problem): void {
        insertLegacyFertilizerRecommendation(match ($problem) {
            'unknown variety' => ['crop_variety_id' => null], 'unknown season' => ['season_id' => null],
            'notes' => ['notes' => 'Keep this historical text'], 'soil condition' => ['soil_condition' => 'loamy'], default => [],
        });
        if ($problem === 'farmer reference') {
            DB::table('farm_crop_fertilizer_plans')->insert(['fertilizer_recommendation_id' => 5]);
        }
        if ($problem === 'missing districts') {
            DB::table('fertilizer_recommendation_regions')->delete();
        }
        $migration = require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php');
        expect(fn () => $migration->up())->toThrow(RuntimeException::class);
        expect(Schema::hasTable('fertilizer_recommendation_varieties'))->toBeFalse();
        expect(Schema::hasColumn('fertilizer_recommendations', 'is_verified'))->toBeFalse();
        expect(DB::table('fertilizer_recommendations')->where('id', 5)->value('is_active'))->toBe(1);
        expect(DB::table('fertilizer_recommendation_nutrients')->count())->toBe(1);
    });
})->with(['unknown variety', 'unknown season', 'notes', 'soil condition', 'farmer reference', 'missing districts']);

test('standard code migration preserves recommendation history constraints and the five table structure', function (bool $mysql) {
    if ($mysql && getenv('FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY') !== '1') {
        $this->markTestSkipped('Set FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY=1 for isolated MariaDB migration checks.');
    }
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        DB::table('farm_crop_fertilizer_plans')->insert(['fertilizer_recommendation_id' => 5]);
        DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['recommended_quantity' => 0]);
        $parent = (array) DB::table('fertilizer_recommendations')->where('id', 5)->first();
        $indexes = Schema::getIndexes('fertilizer_recommendation_nutrients');
        $migration = require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php');
        $migration->up();
        expect(Schema::hasColumn('fertilizer_recommendation_nutrients', 'soil_test_standard_id'))->toBeFalse();
        expect(Schema::getColumnListing('fertilizer_recommendation_nutrients'))->toHaveCount(10);
        expect(Schema::getColumnListing('fertilizer_recommendations'))->toHaveCount(11);
        foreach (['varieties', 'seasons', 'regions'] as $suffix) {
            expect(Schema::getColumnListing('fertilizer_recommendation_'.$suffix))->toHaveCount(2);
            expect(DB::table('fertilizer_recommendation_'.$suffix)->where('fertilizer_recommendation_id', 5)->count())->toBe(1);
        }
        expect((array) DB::table('fertilizer_recommendations')->where('id', 5)->first())->toBe($parent);
        expect(Schema::getIndexes('fertilizer_recommendation_nutrients'))->toBe($indexes);
        $row = DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first();
        expect($row->soil_test_standard_code)->toBeNull()->and($row->created_at)->toBe('2026-11-08 10:00:00.123456');
        expect(DB::table('farm_crop_fertilizer_plans')->value('fertilizer_recommendation_id'))->toBe(5);
        expect(fn () => DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['recommended_quantity' => -1]))->toThrow(QueryException::class);
        $copy = (array) $row;
        unset($copy['id']);
        expect(fn () => DB::table('fertilizer_recommendation_nutrients')->insert($copy))->toThrow(QueryException::class);
        DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['soil_test_standard_code' => 'nitrogen_fixture_n_v1']);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'verified mapping');
        expect(DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->value('soil_test_standard_code'))->toBe('nitrogen_fixture_n_v1');
        DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['soil_test_standard_code' => null]);
        $migration->down();
        expect(DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->value('soil_test_standard_id'))->toBeNull();
        expect(Schema::getColumnListing('fertilizer_recommendation_nutrients'))->toHaveCount(10);
    }, $mysql);
})->with(['SQLite' => false, 'MariaDB' => true]);

test('standard code migration refuses unmapped legacy IDs before altering the schema', function () {
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['soil_test_standard_id' => 123]);
        $migration = require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php');
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'verified mapping');
        expect(DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->value('soil_test_standard_id'))->toBe(123);
        expect(Schema::hasColumn('fertilizer_recommendation_nutrients', 'soil_test_standard_code'))->toBeFalse();
    });
});

test('standard code migration removes an existing nullable legacy standard foreign key before dropping its column', function () {
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        Schema::create('test_legacy_identifiers', function (Blueprint $table): void {
            $table->id();
        });
        Schema::table('fertilizer_recommendation_nutrients', function (Blueprint $table): void {
            $table->foreign('soil_test_standard_id', 'test_legacy_identifier_foreign')->references('id')->on('test_legacy_identifiers');
        });
        (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        expect(collect(Schema::getForeignKeys('fertilizer_recommendation_nutrients'))->pluck('columns')->all())->toBe([['fertilizer_recommendation_id']]);
        expect(DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->exists())->toBeTrue();
        expect(fn () => DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->update(['recommended_quantity' => -1]))->toThrow(QueryException::class);
    });
});

test('unified guidance migration consolidates compatible unreferenced plans without changing nutrient identities or constraints', function (bool $mysql) {
    if ($mysql && getenv('FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY') !== '1') {
        $this->markTestSkipped('Set FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY=1 for isolated MariaDB migration checks.');
    }
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        DB::table('crop_varieties')->insert(['id' => 2, 'crop_id' => 1]);
        DB::table('seasons')->insert(['id' => 2]);
        DB::table('regions')->insert(['id' => 2, 'region_type' => 'district']);
        $original = (array) DB::table('fertilizer_recommendations')->where('id', 5)->first();
        DB::table('fertilizer_recommendations')->where('id', 5)->update(['is_verified' => true, 'is_active' => true]);
        DB::table('fertilizer_recommendations')->insert([...$original, 'id' => 6, 'recommendation_type' => 'soil_test_based', 'is_verified' => true, 'is_active' => true]);
        foreach (['varieties' => 'crop_variety_id', 'seasons' => 'season_id', 'regions' => 'region_id'] as $suffix => $field) {
            DB::table('fertilizer_recommendation_'.$suffix)->insert(['fertilizer_recommendation_id' => 5, $field => 2]);
            DB::table('fertilizer_recommendation_'.$suffix)->insert([
                ['fertilizer_recommendation_id' => 6, $field => 2], ['fertilizer_recommendation_id' => 6, $field => 1],
            ]);
        }
        $general = (array) DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first();
        DB::table('fertilizer_recommendation_nutrients')->insert([...$general, 'id' => 8, 'fertilizer_recommendation_id' => 6,
            'soil_status' => 'low', 'soil_test_standard_code' => 'n_v1', 'recommended_quantity' => 0]);
        $soil = (array) DB::table('fertilizer_recommendation_nutrients')->where('id', 8)->first();
        $migration = require database_path('migrations/2026_12_08_092029_merge_fertilizer_recommendation_guidance.php');
        $migration->up();
        expect(Schema::hasColumn('fertilizer_recommendations', 'recommendation_type'))->toBeFalse();
        $migration->up();
        expect(Schema::getColumnListing('fertilizer_recommendations'))->toHaveCount(10);
        expect(Schema::getColumnListing('fertilizer_recommendation_nutrients'))->toHaveCount(10);
        foreach (['varieties', 'seasons', 'regions'] as $suffix) {
            expect(Schema::getColumnListing('fertilizer_recommendation_'.$suffix))->toHaveCount(2);
            expect(DB::table('fertilizer_recommendation_'.$suffix)->where('fertilizer_recommendation_id', 5)->count())->toBe(2);
        }
        expect(DB::table('fertilizer_recommendations')->count())->toBe(1);
        $parent = DB::table('fertilizer_recommendations')->where('id', 5)->first();
        expect((bool) $parent->is_verified)->toBeFalse();
        expect((bool) $parent->is_active)->toBeFalse();
        expect($parent->created_at)->toBe($original['created_at']);
        expect((array) DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first())->toBe($general);
        expect((array) DB::table('fertilizer_recommendation_nutrients')->where('id', 8)->first())->toBe([...$soil, 'fertilizer_recommendation_id' => 5]);
        $index = collect(Schema::getIndexes('fertilizer_recommendations'))->firstWhere('name', 'idx_fert_rec_crop_active');
        expect($index['columns'])->toBe(['crop_id', 'is_active']);
        expect(fn () => DB::table('fertilizer_recommendation_nutrients')->where('id', 8)->update(['recommended_quantity' => -1]))->toThrow(QueryException::class);
        expect(fn () => DB::table('fertilizer_recommendation_nutrients')->insert([...$general, 'id' => 9]))->toThrow(QueryException::class);
        expect(fn () => DB::table('crops')->where('id', 1)->delete())->toThrow(QueryException::class);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'forward recovery');
        expect(Schema::hasColumn('fertilizer_recommendations', 'recommendation_type'))->toBeFalse();
    }, $mysql);
})->with(['SQLite' => false, 'MariaDB' => true]);

test('unified guidance migration stops before mutation when consolidation has scientific conflicts or historical references', function (string $problem) {
    withLegacyFertilizerSchema(function () use ($problem): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        $parent = (array) DB::table('fertilizer_recommendations')->where('id', 5)->first();
        DB::table('fertilizer_recommendations')->insert([...$parent, 'id' => 6, 'recommendation_type' => $problem === 'same kind duplicate' ? 'general' : 'soil_test_based']);
        foreach (['varieties' => 'crop_variety_id', 'seasons' => 'season_id', 'regions' => 'region_id'] as $suffix => $field) {
            DB::table('fertilizer_recommendation_'.$suffix)->insert(['fertilizer_recommendation_id' => 6, $field => 1]);
        }
        $general = (array) DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first();
        $soil = [...$general, 'id' => 8, 'fertilizer_recommendation_id' => 6, 'soil_status' => 'low', 'soil_test_standard_code' => 'n_v1'];
        if ($problem === 'same kind duplicate') {
            $soil = [...$general, 'id' => 8, 'fertilizer_recommendation_id' => 6];
        } elseif ($problem === 'incompatible units') {
            $soil['area_unit_code'] = 'acre';
        } elseif ($problem === 'incompatible standard') {
            $soil['soil_test_standard_code'] = 'k_v1';
        } elseif ($problem === 'unknown standard') {
            $soil['soil_test_standard_code'] = 'unknown_v9';
        }
        DB::table('fertilizer_recommendation_nutrients')->insert($soil);
        if ($problem === 'parent history') {
            DB::table('farm_crop_fertilizer_plans')->insert(['fertilizer_recommendation_id' => 5]);
        } elseif ($problem === 'child history') {
            Schema::create('test_nutrient_history', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('nutrient_id')->constrained('fertilizer_recommendation_nutrients')->cascadeOnDelete();
            });
            DB::table('test_nutrient_history')->insert(['nutrient_id' => 8]);
        } elseif ($problem === 'snapshot history') {
            Schema::create('test_fertilizer_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->json('snapshot');
            });
            DB::table('test_fertilizer_snapshots')->insert(['snapshot' => json_encode(['fertilizer_recommendation_id' => 5], JSON_THROW_ON_ERROR)]);
        } elseif ($problem === 'mixed standards') {
            DB::table('fertilizer_recommendation_nutrients')->insert([...$soil, 'id' => 9, 'soil_status' => 'high', 'soil_test_standard_code' => 'n_v2']);
        }
        $beforeParents = DB::table('fertilizer_recommendations')->orderBy('id')->get()->toJson();
        $beforeNutrients = DB::table('fertilizer_recommendation_nutrients')->orderBy('id')->get()->toJson();
        expect(fn () => (require database_path('migrations/2026_12_08_092029_merge_fertilizer_recommendation_guidance.php'))->up())->toThrow(RuntimeException::class);
        expect(Schema::hasColumn('fertilizer_recommendations', 'recommendation_type'))->toBeTrue();
        expect(DB::table('fertilizer_recommendations')->orderBy('id')->get()->toJson())->toBe($beforeParents);
        expect(DB::table('fertilizer_recommendation_nutrients')->orderBy('id')->get()->toJson())->toBe($beforeNutrients);
        if ($problem === 'parent history') {
            expect(DB::table('farm_crop_fertilizer_plans')->value('fertilizer_recommendation_id'))->toBe(5);
        } elseif ($problem === 'child history') {
            expect(DB::table('test_nutrient_history')->value('nutrient_id'))->toBe(8);
        } elseif ($problem === 'snapshot history') {
            expect(json_decode(DB::table('test_fertilizer_snapshots')->value('snapshot'), true))->toBe(['fertilizer_recommendation_id' => 5]);
        }
    });
})->with(['parent history', 'child history', 'snapshot history', 'incompatible units', 'incompatible standard', 'unknown standard', 'mixed standards', 'same kind duplicate']);

test('unified guidance migration preserves referenced single plans and can restore their inferred legacy kind', function (bool $mysql) {
    if ($mysql && getenv('FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY') !== '1') {
        $this->markTestSkipped('Set FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY=1 for isolated MariaDB migration checks.');
    }
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        DB::table('farm_crop_fertilizer_plans')->insert(['fertilizer_recommendation_id' => 5]);
        $before = (array) DB::table('fertilizer_recommendations')->where('id', 5)->first();
        $migration = require database_path('migrations/2026_12_08_092029_merge_fertilizer_recommendation_guidance.php');
        $migration->up();
        $expected = $before;
        unset($expected['recommendation_type']);
        expect((array) DB::table('fertilizer_recommendations')->where('id', 5)->first())->toBe($expected);
        expect(DB::table('farm_crop_fertilizer_plans')->value('fertilizer_recommendation_id'))->toBe(5);
        expect(DB::table('fertilizer_recommendation_nutrients')->value('id'))->toBe(7);
        $migration->down();
        expect(DB::table('fertilizer_recommendations')->where('id', 5)->value('recommendation_type'))->toBe('general');
        expect(DB::table('farm_crop_fertilizer_plans')->value('fertilizer_recommendation_id'))->toBe(5);
    }, $mysql);
})->with(['SQLite' => false, 'MariaDB' => true]);

test('unified guidance migration retains strict active exceptions and blocks newly ambiguous applicability', function (bool $ambiguous) {
    withLegacyFertilizerSchema(function () use ($ambiguous): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        DB::table('fertilizer_recommendations')->where('id', 5)->update(['variety_scope' => $ambiguous ? 'specific' : 'all',
            'season_scope' => 'all', 'region_scope' => 'all', 'is_verified' => true, 'is_active' => true]);
        foreach (['varieties', 'seasons', 'regions'] as $suffix) {
            DB::table('fertilizer_recommendation_'.$suffix)->delete();
        }
        if ($ambiguous) {
            DB::table('fertilizer_recommendation_varieties')->insert(['fertilizer_recommendation_id' => 5, 'crop_variety_id' => 1]);
        }
        $parent = (array) DB::table('fertilizer_recommendations')->where('id', 5)->first();
        DB::table('fertilizer_recommendations')->insert([...$parent, 'id' => 6, 'recommendation_type' => 'soil_test_based',
            'variety_scope' => $ambiguous ? 'all' : 'specific', 'region_scope' => $ambiguous ? 'specific' : 'all']);
        DB::table('fertilizer_recommendation_'.($ambiguous ? 'regions' : 'varieties'))->insert([
            'fertilizer_recommendation_id' => 6, ($ambiguous ? 'region_id' : 'crop_variety_id') => 1,
        ]);
        $row = (array) DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first();
        DB::table('fertilizer_recommendation_nutrients')->insert([...$row, 'id' => 8, 'fertilizer_recommendation_id' => 6,
            'soil_status' => 'low', 'soil_test_standard_code' => 'n_v1', 'recommended_quantity' => 0]);
        DB::table('farm_crop_fertilizer_plans')->insert(['fertilizer_recommendation_id' => 5]);
        $migration = require database_path('migrations/2026_12_08_092029_merge_fertilizer_recommendation_guidance.php');
        if ($ambiguous) {
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Ambiguous active');
            expect(Schema::hasColumn('fertilizer_recommendations', 'recommendation_type'))->toBeTrue();
        } else {
            $migration->up();
            expect(Schema::hasColumn('fertilizer_recommendations', 'recommendation_type'))->toBeFalse();
            $migration->down();
            expect(DB::table('fertilizer_recommendations')->where('id', 6)->value('recommendation_type'))->toBe('soil_test_based');
        }
        expect(DB::table('fertilizer_recommendations')->count())->toBe(2);
        expect(DB::table('fertilizer_recommendations')->where('is_active', true)->count())->toBe(2);
        expect(DB::table('fertilizer_recommendation_nutrients')->count())->toBe(2);
        expect(DB::table('farm_crop_fertilizer_plans')->value('fertilizer_recommendation_id'))->toBe(5);
    });
})->with([false, true]);

test('unified guidance migration can resume after consolidation and index creation without losing guidance', function () {
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        $row = (array) DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first();
        DB::table('fertilizer_recommendation_nutrients')->insert([...$row, 'id' => 8, 'soil_status' => 'low', 'soil_test_standard_code' => 'n_v1', 'recommended_quantity' => 0]);
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->index(['crop_id', 'is_active'], 'idx_fert_rec_crop_active');
        });
        (require database_path('migrations/2026_12_08_092029_merge_fertilizer_recommendation_guidance.php'))->up();
        expect(Schema::hasColumn('fertilizer_recommendations', 'recommendation_type'))->toBeFalse();
        expect(DB::table('fertilizer_recommendation_nutrients')->orderBy('id')->pluck('id')->all())->toBe([7, 8]);
        expect(DB::table('fertilizer_recommendation_nutrients')->where('id', 8)->value('soil_test_standard_code'))->toBe('n_v1');
        expect(DB::table('fertilizer_recommendation_nutrients')->where('id', 8)->value('recommended_quantity'))->toBe(0);
    });
});

test('historical snapshots referring to another recommendation do not block an unrelated consolidation', function (bool $mysql) {
    if ($mysql && getenv('FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY') !== '1') {
        $this->markTestSkipped('Set FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY=1 for isolated MariaDB snapshot checks.');
    }
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        $parent = (array) DB::table('fertilizer_recommendations')->where('id', 5)->first();
        DB::table('fertilizer_recommendations')->insert([...$parent, 'id' => 6, 'recommendation_type' => 'soil_test_based']);
        foreach (['varieties' => 'crop_variety_id', 'seasons' => 'season_id', 'regions' => 'region_id'] as $suffix => $field) {
            DB::table('fertilizer_recommendation_'.$suffix)->insert(['fertilizer_recommendation_id' => 6, $field => 1]);
        }
        $row = (array) DB::table('fertilizer_recommendation_nutrients')->where('id', 7)->first();
        DB::table('fertilizer_recommendation_nutrients')->insert([...$row, 'id' => 8, 'fertilizer_recommendation_id' => 6, 'soil_status' => 'low', 'soil_test_standard_code' => 'n_v1']);
        Schema::create('test_other_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->json('snapshot');
        });
        DB::table('test_other_snapshots')->insert(['snapshot' => json_encode(['historical' => ['fertilizer_recommendation_id' => 99]], JSON_THROW_ON_ERROR)]);
        DB::table('test_other_snapshots')->insert(['snapshot' => json_encode(['advice' => 'General fertilizer recommendation text'], JSON_THROW_ON_ERROR)]);
        (require database_path('migrations/2026_12_08_092029_merge_fertilizer_recommendation_guidance.php'))->up();
        expect(DB::table('fertilizer_recommendations')->count())->toBe(1);
        expect(DB::table('test_other_snapshots')->count())->toBe(2);
        expect(json_decode(DB::table('test_other_snapshots')->value('snapshot'), true))->toBe(['historical' => ['fertilizer_recommendation_id' => 99]]);
    }, $mysql);
})->with(['SQLite' => false, 'MariaDB' => true]);

test('knowledge source migration adds a nullable protected source and rolls back without losing records', function () {
    withLegacyFertilizerSchema(function (): void {
        insertLegacyFertilizerRecommendation();
        foreach (['2026_12_07_103556_upgrade_fertilizer_recommendations_manager', '2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code',
            '2026_12_08_092029_merge_fertilizer_recommendation_guidance'] as $file) {
            (require database_path('migrations/'.$file.'.php'))->up();
        }
        $columns = Schema::getColumnListing('fertilizer_recommendations');
        $parent = (array) DB::table('fertilizer_recommendations')->where('id', 5)->first();
        $migration = require database_path('migrations/2026_12_16_124452_add_knowledge_source_id_to_fertilizer_recommendations_table.php');
        $migration->up();
        expect(DB::table('fertilizer_recommendations')->where('id', 5)->value('knowledge_source_id'))->toBeNull();
        DB::table('fertilizer_recommendations')->where('id', 5)->update(['knowledge_source_id' => 1]);
        expect(fn () => DB::table('knowledge_sources')->where('id', 1)->delete())->toThrow(QueryException::class);
        $migration->down();
        expect(Schema::getColumnListing('fertilizer_recommendations'))->toBe($columns)
            ->and((array) DB::table('fertilizer_recommendations')->where('id', 5)->first())->toEqual($parent)
            ->and(DB::table('fertilizer_recommendation_nutrients')->where('fertilizer_recommendation_id', 5)->count())->toBe(1)
            ->and(DB::table('knowledge_sources')->where('id', 1)->delete())->toBe(1);
    }, getenv('FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY') === '1');
});
