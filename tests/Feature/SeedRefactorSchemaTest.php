<?php

use App\Models\Crop;
use App\Models\FarmCropCycle;
use App\Models\Seed;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    expect(app()->environment('testing'))->toBeTrue();
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

/** @return list<string> */
function seedCalculatorCleanupMigrations(): array
{
    return [
        '2026_12_20_100000_drop_seed_columns_from_farm_crop_cycles.php',
        '2026_12_20_100001_drop_slug_and_soft_delete_from_seeds.php',
        '2026_12_20_100002_drop_alt_text_from_seed_images.php',
    ];
}

/** Roll the 20 Dec cleanup back so the 2 Dec refactor migrations run against the schema they were written for. */
function rollBackSeedCalculatorCleanup(): void
{
    foreach (array_reverse(seedCalculatorCleanupMigrations()) as $file) {
        (require database_path('migrations/'.$file))->down();
    }
}

/** @return list<string> */
function seedRefactorMigrations(): array
{
    return [
        '2026_12_02_075828_add_weight_and_sort_order_to_seeds.php',
        '2026_12_02_075831_normalize_seed_registry_codes.php',
        '2026_12_02_075833_drop_seed_lot_from_farm_crop_cycles.php',
        '2026_12_02_075834_drop_seed_rate_price_lot_tables.php',
        '2026_12_02_075836_simplify_seeds_columns.php',
        '2026_12_02_075838_add_final_seed_indexes_and_checks.php',
    ];
}

test('final schema has exactly three seed tables and no seed columns on farmer crops', function () {
    expect(Schema::getColumnListing('seeds'))->toEqualCanonicalizing(['id', 'crop_id', 'crop_variety_id', 'producer_name', 'brand_name',
        'material_type', 'treatment_status', 'default_unit_code', 'thousand_unit_weight_g', 'germination_reference_pct',
        'sort_order', 'is_active', 'created_at', 'updated_at']);
    expect(Schema::getColumnListing('seed_translations'))->toEqualCanonicalizing(['id', 'seed_id', 'locale', 'name', 'description', 'created_at', 'updated_at']);
    expect(Schema::getColumnListing('seed_images'))->toEqualCanonicalizing(['id', 'seed_id', 'image_path', 'sort_order', 'created_at', 'updated_at']);
    foreach (['crop_seed_rate_regions', 'seed_price_regions', 'crop_seed_rates', 'seed_prices', 'seed_lots'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
    foreach (['seed_lot_id', 'seed_id', 'seed_source', 'seed_quantity', 'seed_quantity_unit', 'seed_notes'] as $column) {
        expect(Schema::hasColumn('farm_crop_cycles', $column))->toBeFalse();
    }
    expect(collect(Schema::getForeignKeys('farm_crop_cycles'))->pluck('foreign_table'))->not->toContain('seeds');
    expect(Schema::hasIndex('seeds', ['crop_id', 'crop_variety_id', 'is_active']))->toBeTrue();
    expect(Schema::hasIndex('seeds', ['material_type']))->toBeTrue();
    expect(collect(Schema::getIndexes('seeds'))->pluck('columns')->flatten())->not->toContain('slug');
    expect(Schema::hasIndex('seed_translations', ['seed_id', 'locale'], 'unique'))->toBeTrue();
    expect(Schema::hasIndex('seed_images', ['seed_id', 'sort_order', 'id']))->toBeTrue();
    $seed = Seed::factory()->withTranslations()->create();
    $seed->images()->create(['image_path' => 'seeds/test.jpg', 'sort_order' => 1]);
    DB::table('seeds')->where('id', $seed->id)->delete();
    $this->assertDatabaseCount('seed_translations', 0);
    $this->assertDatabaseCount('seed_images', 0);
});

test('incremental migrations convert old weights and codes and preserve lot notes cycle fields and JSON history', function () {
    rollBackSeedCalculatorCleanup();
    foreach (array_reverse(seedRefactorMigrations()) as $file) {
        (require database_path('migrations/'.$file))->down();
    }
    $crop = Crop::factory()->published()->create();
    $time = now()->format('Y-m-d H:i:s.u');
    $base = ['crop_id' => $crop->id, 'material_type' => 'seed', 'treatment_status' => 'unknown', 'default_unit_code' => 'kg', 'created_at' => $time, 'updated_at' => $time];
    $first = DB::table('seeds')->insertGetId([...$base, 'slug' => 'old-25', 'seeds_per_gram' => 25]);
    $second = DB::table('seeds')->insertGetId([...$base, 'slug' => 'old-300', 'seeds_per_gram' => 300]);
    $third = DB::table('seeds')->insertGetId([...$base, 'slug' => 'old-grafted', 'material_type' => 'grafted_plant', 'default_unit_code' => 'plant']);
    $lot = DB::table('seed_lots')->insertGetId(['seed_id' => $first, 'lot_number' => 'LEGACY-001', 'created_at' => $time, 'updated_at' => $time]);
    $snapshot = ['seed' => ['seed_lot_id' => $lot, 'rate' => 25, 'price' => 100]];
    $cycle = FarmCropCycle::factory()->create(['crop_id' => $crop->id, 'seed_id' => $first, 'seed_lot_id' => $lot,
        'seed_source' => 'catalogue', 'seed_quantity' => '12.5000', 'seed_quantity_unit' => 'kg', 'seed_notes' => 'Original notes', 'planning_snapshot' => $snapshot]);
    $draft = ['attributes' => ['seed_lot_id' => $lot], 'planning_snapshot' => $snapshot];
    $cycle->editDraft()->create(['draft_data' => $draft, 'wizard_progress' => [], 'base_revision' => 1, 'revision' => 1]);
    $before = DB::table('farm_crop_cycles')->where('id', $cycle->id)->first();
    foreach (seedRefactorMigrations() as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    expect((float) DB::table('seeds')->where('id', $first)->value('thousand_unit_weight_g'))->toBe(40.0);
    expect((float) DB::table('seeds')->where('id', $second)->value('thousand_unit_weight_g'))->toBe(3.333);
    expect(DB::table('seeds')->where('id', $third)->first())->toMatchObject(['material_type' => 'grafted_sapling', 'default_unit_code' => 'count']);
    $after = (array) DB::table('farm_crop_cycles')->where('id', $cycle->id)->first();
    expect($after['seed_notes'])->toBe("Original notes\nLot: LEGACY-001");
    expect(Arr::except($after, 'seed_notes'))->toBe(Arr::except((array) $before, ['seed_lot_id', 'seed_notes']));
    expect($cycle->fresh()->planning_snapshot)->toBe($snapshot);
    expect($cycle->editDraft()->sole()->draft_data)->toBe($draft);
});

test('database constraints reject invalid seed property writes independently of request validation', function (string $field, float $value) {
    $seed = Seed::factory()->create();
    expect(fn () => DB::table('seeds')->where('id', $seed->id)->update([$field => $value]))->toThrow(QueryException::class);
})->with([['thousand_unit_weight_g', 0.0], ['thousand_unit_weight_g', -1.0], ['germination_reference_pct', 0.0], ['germination_reference_pct', 101.0]]);

test('ambiguous legacy codes stop normalization without partially changing other rows', function () {
    rollBackSeedCalculatorCleanup();
    $first = Seed::factory()->create(['slug' => 'grafted', 'material_type' => 'grafted_plant', 'default_unit_code' => 'plant']);
    Seed::factory()->create(['slug' => 'other', 'material_type' => 'other', 'default_unit_code' => 'kg']);
    $migration = require database_path('migrations/2026_12_02_075831_normalize_seed_registry_codes.php');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class);
    expect($first->fresh()->material_type)->toBe('grafted_plant');
    expect($first->fresh()->default_unit_code)->toBe('plant');
});

test('the cleanup migrations drop the seed columns and keep seeds translations images and CHECKs', function () {
    rollBackSeedCalculatorCleanup();
    expect(Schema::hasColumns('seeds', ['slug', 'deleted_at']))->toBeTrue();
    expect(Schema::hasColumn('seed_images', 'alt_text'))->toBeTrue();
    $seed = Seed::factory()->withTranslations()->create(['slug' => 'kept-seed']);
    $seed->images()->create(['image_path' => 'seeds/'.$seed->id.'/a.jpg', 'sort_order' => 1]);
    $cycle = FarmCropCycle::factory()->create();
    DB::table('farm_crop_cycles')->where('id', $cycle->id)->update(['seed_id' => $seed->id, 'seed_source' => 'catalogue',
        'seed_quantity' => 12.5, 'seed_quantity_unit' => 'kg', 'seed_notes' => 'Old']);
    $before = Arr::except((array) DB::table('farm_crop_cycles')->where('id', $cycle->id)->first(),
        ['seed_id', 'seed_source', 'seed_quantity', 'seed_quantity_unit', 'seed_notes']);
    foreach (seedCalculatorCleanupMigrations() as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    expect((array) DB::table('farm_crop_cycles')->where('id', $cycle->id)->first())->toBe($before);
    $this->assertDatabaseHas('seed_translations', ['seed_id' => $seed->id, 'locale' => 'en']);
    $this->assertDatabaseHas('seed_images', ['seed_id' => $seed->id, 'image_path' => 'seeds/'.$seed->id.'/a.jpg']);
    expect(fn () => DB::table('seeds')->where('id', $seed->id)->update(['germination_reference_pct' => 0]))->toThrow(QueryException::class);
    // Farmer crops no longer block a seed delete.
    DB::table('seeds')->where('id', $seed->id)->delete();
    $this->assertDatabaseCount('seed_images', 0);
});

test('the slug migration refuses to run while soft-deleted seeds exist', function () {
    rollBackSeedCalculatorCleanup();
    $seed = Seed::factory()->create(['slug' => 'trashed']);
    DB::table('seeds')->where('id', $seed->id)->update(['deleted_at' => now()->format('Y-m-d H:i:s.u')]);
    $migration = require database_path('migrations/2026_12_20_100001_drop_slug_and_soft_delete_from_seeds.php');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, '1 soft-deleted seed(s) exist');
    expect(Schema::hasColumn('seeds', 'slug'))->toBeTrue();
});
