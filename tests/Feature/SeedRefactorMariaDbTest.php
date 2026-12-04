<?php

use App\Models\Crop;
use App\Models\FarmCropCycle;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('seed migrations upgrade and enforce constraints on an isolated MariaDB database', function () {
    expect(app()->environment('testing'))->toBeTrue();
    $database = 'bhoomitraa_seed_refactor_test_'.bin2hex(random_bytes(6));
    expect(preg_match('/^bhoomitraa_seed_refactor_test_[a-f0-9]{12}$/D', $database))->toBe(1);
    $serverConfig = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.seed_refactor_server' => $serverConfig,
        'database.connections.seed_refactor_test' => [...$serverConfig, 'database' => $database]]);
    $server = DB::connection('seed_refactor_server');
    expect($server->selectOne('SELECT COUNT(*) AS total FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$database])->total)->toBe(0);
    $original = DB::getDefaultConnection();
    $created = false;
    try {
        $server->statement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        DB::setDefaultConnection('seed_refactor_test');
        $source = getenv('SEED_REFACTOR_SOURCE_DATABASE') ?: 'bhoomitraa';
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
                DB::connection('seed_refactor_test')->unprepared(str_replace(chr(96).$source.chr(96).'.', chr(96).$database.chr(96).'.', $definition));
                $createdTables[] = $table;
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('The schema has an unsupported cyclic dependency; no foreign-key checks were disabled.');
            }
        }
        expect(Schema::getColumnListing('seeds'))->toHaveCount(30);
        $files = glob(database_path('migrations/2026_12_02_*seed*.php'));
        expect($files)->toHaveCount(6);
        $crop = Crop::factory()->published()->create();
        $time = now()->format('Y-m-d H:i:s.u');
        $seed = DB::table('seeds')->insertGetId(['crop_id' => $crop->id, 'slug' => 'legacy-mariadb', 'material_type' => 'seed',
            'default_unit_code' => 'kg', 'treatment_status' => 'unknown', 'seeds_per_gram' => 25, 'created_at' => $time, 'updated_at' => $time]);
        $lot = DB::table('seed_lots')->insertGetId(['seed_id' => $seed, 'lot_number' => 'MARIA-001', 'created_at' => $time, 'updated_at' => $time]);
        $cycle = FarmCropCycle::factory()->create(['crop_id' => $crop->id, 'seed_id' => $seed, 'seed_lot_id' => $lot,
            'seed_notes' => 'Keep notes', 'seed_source' => 'catalogue', 'seed_quantity' => 12.5, 'seed_quantity_unit' => 'kg']);
        foreach ($files as $file) {
            (require $file)->up();
        }
        expect(Schema::getColumnListing('seeds'))->toHaveCount(16);
        expect(Schema::getColumnListing('seed_translations'))->toHaveCount(7);
        expect(Schema::getColumnListing('seed_images'))->toHaveCount(7);
        expect(DB::table('seeds')->where('id', $seed)->value('thousand_unit_weight_g'))->toBe('40.000');
        expect(DB::table('farm_crop_cycles')->where('id', $cycle->id)->value('seed_notes'))->toBe("Keep notes\nLot: MARIA-001");
        expect(fn () => DB::table('seeds')->where('id', $seed)->update(['germination_reference_pct' => 0]))->toThrow(QueryException::class);
        expect(fn () => DB::table('seeds')->where('id', $seed)->update(['thousand_unit_weight_g' => 0]))->toThrow(QueryException::class);
        foreach (['crop_seed_rate_regions', 'seed_price_regions', 'crop_seed_rates', 'seed_prices', 'seed_lots'] as $table) {
            expect(Schema::hasTable($table))->toBeFalse();
        }
        foreach (array_reverse($files) as $file) {
            (require $file)->down();
        }
        expect(Schema::getColumnListing('seeds'))->toHaveCount(30);
        expect(Schema::getColumnListing('seed_translations'))->toHaveCount(8);
        expect(Schema::hasColumn('farm_crop_cycles', 'seed_lot_id'))->toBeTrue();
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('seed_refactor_test');
        /** Only the uniquely named database created by this test is eligible for cleanup. */
        if ($created && preg_match('/^bhoomitraa_seed_refactor_test_[a-f0-9]{12}$/D', $database) === 1) {
            $server->statement('DROP DATABASE '.$database);
        }
        DB::purge('seed_refactor_server');
    }
})->skip(fn (): bool => getenv('SEED_REFACTOR_MARIADB') !== '1', 'Set SEED_REFACTOR_MARIADB=1 to use a newly created disposable database.');
