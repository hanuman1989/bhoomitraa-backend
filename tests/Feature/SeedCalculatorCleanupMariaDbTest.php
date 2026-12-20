<?php

use App\Models\Crop;
use App\Models\FarmCropCycle;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copies the structure (no rows) of the live database into a new disposable database, then runs the
 * 20 Dec seed cleanup migrations up and down there. The live database is only read.
 */
test('seed cleanup migrations run up and down on a schema-only MariaDB copy', function () {
    expect(app()->environment('testing'))->toBeTrue();
    $database = 'bhoomitraa_seed_cleanup_test_'.bin2hex(random_bytes(6));
    expect(preg_match('/^bhoomitraa_seed_cleanup_test_[a-f0-9]{12}$/D', $database))->toBe(1);
    $serverConfig = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.seed_cleanup_server' => $serverConfig,
        'database.connections.seed_cleanup_test' => [...$serverConfig, 'database' => $database]]);
    $server = DB::connection('seed_cleanup_server');
    expect($server->selectOne('SELECT COUNT(*) AS total FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$database])->total)->toBe(0);
    $original = DB::getDefaultConnection();
    $created = false;
    try {
        $server->statement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        DB::setDefaultConnection('seed_cleanup_test');
        $source = getenv('SEED_CLEANUP_SOURCE_DATABASE') ?: 'bhoomitraa';
        expect(preg_match('/^[a-zA-Z0-9_]+$/D', $source))->toBe(1);
        expect($source)->not->toBe($database);
        $tables = array_map(fn (object $row): string => $row->TABLE_NAME, $server->select(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$source, 'BASE TABLE']));
        $foreignKeys = $server->select('SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL', [$source]);
        $createdTables = [];
        while (count($createdTables) < count($tables)) {
            $progress = false;
            foreach (array_diff($tables, $createdTables) as $table) {
                expect(preg_match('/^[a-zA-Z0-9_]+$/D', $table))->toBe(1);
                $dependencies = array_map(fn (object $row): string => $row->REFERENCED_TABLE_NAME,
                    array_filter($foreignKeys, fn (object $row): bool => $row->TABLE_NAME === $table && $row->REFERENCED_TABLE_NAME !== $table));
                if (array_diff($dependencies, $createdTables) !== []) {
                    continue;
                }
                $definition = array_values((array) $server->selectOne("SHOW CREATE TABLE $source.$table"))[1];
                DB::connection('seed_cleanup_test')->unprepared(str_replace(chr(96).$source.chr(96).'.', chr(96).$database.chr(96).'.', $definition));
                $createdTables[] = $table;
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('The schema has an unsupported cyclic dependency; no foreign-key checks were disabled.');
            }
        }
        // The copy starts from the live schema before this cleanup.
        expect(Schema::getColumnListing('seeds'))->toHaveCount(16);
        expect(Schema::getColumnListing('seed_images'))->toHaveCount(7);
        expect(Schema::hasColumn('farm_crop_cycles', 'seed_id'))->toBeTrue();
        $files = glob(database_path('migrations/2026_12_20_10000*.php'));
        expect($files)->toHaveCount(3);
        $crop = Crop::factory()->published()->create();
        $time = now()->format('Y-m-d H:i:s.u');
        $seed = DB::table('seeds')->insertGetId(['crop_id' => $crop->id, 'slug' => 'cleanup-mariadb', 'material_type' => 'seed',
            'default_unit_code' => 'kg', 'treatment_status' => 'unknown', 'thousand_unit_weight_g' => 40, 'created_at' => $time, 'updated_at' => $time]);
        DB::table('seed_images')->insert(['seed_id' => $seed, 'image_path' => 'seeds/'.$seed.'/a.jpg', 'alt_text' => 'Front',
            'sort_order' => 1, 'created_at' => $time, 'updated_at' => $time]);
        $cycle = FarmCropCycle::factory()->create(['crop_id' => $crop->id]);
        DB::table('farm_crop_cycles')->where('id', $cycle->id)->update(['seed_id' => $seed, 'seed_source' => 'catalogue',
            'seed_quantity' => 12.5, 'seed_quantity_unit' => 'kg', 'seed_notes' => 'Old']);

        foreach ($files as $file) {
            (require $file)->up();
        }
        expect(Schema::getColumnListing('seeds'))->toEqualCanonicalizing(['id', 'crop_id', 'crop_variety_id', 'producer_name', 'brand_name',
            'material_type', 'treatment_status', 'default_unit_code', 'thousand_unit_weight_g', 'germination_reference_pct',
            'sort_order', 'is_active', 'created_at', 'updated_at']);
        expect(Schema::getColumnListing('seed_translations'))->toHaveCount(7);
        expect(Schema::getColumnListing('seed_images'))->toEqualCanonicalizing(['id', 'seed_id', 'image_path', 'sort_order', 'created_at', 'updated_at']);
        foreach (['seed_id', 'seed_source', 'seed_quantity', 'seed_quantity_unit', 'seed_notes'] as $column) {
            expect(Schema::hasColumn('farm_crop_cycles', $column))->toBeFalse();
        }
        expect(collect(Schema::getForeignKeys('farm_crop_cycles'))->pluck('foreign_table'))->not->toContain('seeds');
        expect(collect(Schema::getIndexes('farm_crop_cycles'))->pluck('name'))->not->toContain('farm_crop_cycles_seed_id_foreign');
        foreach ([['crop_id', 'crop_variety_id', 'is_active'], ['crop_variety_id'], ['material_type']] as $columns) {
            expect(Schema::hasIndex('seeds', $columns))->toBeTrue();
        }
        expect(collect(Schema::getIndexes('seeds'))->pluck('name'))->not->toContain('seeds_slug_unique');
        $checks = array_column($server->select('SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_TYPE = ?', [$database, 'seeds', 'CHECK']), 'CONSTRAINT_NAME');
        expect($checks)->toContain('chk_seeds_thousand_unit_weight', 'chk_seeds_germination_pct');
        expect(fn () => DB::table('seeds')->where('id', $seed)->update(['germination_reference_pct' => 0]))->toThrow(QueryException::class);
        expect(DB::table('seed_images')->where('seed_id', $seed)->count())->toBe(1);
        // Farmer crops no longer block a seed delete; images cascade.
        DB::table('seeds')->where('id', $seed)->delete();
        expect(DB::table('seed_images')->count())->toBe(0);

        foreach (array_reverse($files) as $file) {
            (require $file)->down();
        }
        expect(Schema::getColumnListing('seeds'))->toHaveCount(16);
        expect(Schema::getColumnListing('seed_images'))->toHaveCount(7);
        expect(Schema::hasColumns('farm_crop_cycles', ['seed_id', 'seed_source', 'seed_quantity', 'seed_quantity_unit', 'seed_notes']))->toBeTrue();
        expect(collect(Schema::getForeignKeys('farm_crop_cycles'))->pluck('foreign_table'))->toContain('seeds');
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('seed_cleanup_test');
        /** Only the uniquely named database created by this test is eligible for cleanup. */
        if ($created && preg_match('/^bhoomitraa_seed_cleanup_test_[a-f0-9]{12}$/D', $database) === 1) {
            $server->statement('DROP DATABASE '.$database);
        }
        DB::purge('seed_cleanup_server');
    }
})->skip(fn (): bool => getenv('SEED_CLEANUP_MARIADB') !== '1', 'Set SEED_CLEANUP_MARIADB=1 to use a newly created disposable database.');
