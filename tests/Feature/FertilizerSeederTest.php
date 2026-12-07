<?php

use App\Models\AdminUser;
use App\Models\Fertilizer;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerTranslation;
use App\Models\KnowledgeSource;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\FertilizerSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->fertilizerSeederDatabasePath = database_path();
    $this->fertilizerSeederTemporaryPath = null;
});

afterEach(function () {
    app()->useDatabasePath($this->fertilizerSeederDatabasePath);
    if ($this->fertilizerSeederTemporaryPath !== null) {
        $root = realpath($this->fertilizerSeederTemporaryPath);
        if ($root !== false && dirname($root) === realpath(sys_get_temp_dir()) && str_starts_with(basename($root), 'bhoomitraa-fertilizer-seeder-')) {
            File::deleteDirectory($root);
        }
    }
});

/** @return array{metadata: array<string, mixed>, fertilizers: list<array<string, mixed>>} */
function fertilizerSeederData(): array
{
    return json_decode(File::get(base_path('database/'.FertilizerSeeder::FILE)), true, 512, JSON_THROW_ON_ERROR);
}

/** Points database_path() at a private folder holding $contents (or no file); migrations run first from the real path. */
function useFertilizerSeederFile(?string $contents): void
{
    DB::select('select 1');
    $root = sys_get_temp_dir().'/bhoomitraa-fertilizer-seeder-'.bin2hex(random_bytes(12));
    File::ensureDirectoryExists(dirname($root.'/'.FertilizerSeeder::FILE));
    if ($contents !== null) {
        File::put($root.'/'.FertilizerSeeder::FILE, $contents);
    }
    test()->fertilizerSeederTemporaryPath = $root;
    app()->useDatabasePath($root);
}

/** @param list<array<string, mixed>> $fertilizers */
function writeFertilizerSeederRecords(array $fertilizers): void
{
    useFertilizerSeederFile(json_encode(['metadata' => ['note' => 'test'], 'fertilizers' => $fertilizers], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** @return array{Seeder, BufferedOutput} */
function fertilizerSeederConsole(string $class = FertilizerSeeder::class): array
{
    $output = new BufferedOutput;
    $command = new Command;
    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));

    return [app($class)->setContainer(app())->setCommand($command), $output];
}

/** @return array<string, list<array<string, mixed>>> */
function fertilizerSeederSnapshot(): array
{
    $snapshot = [];
    foreach (['fertilizers', 'fertilizer_nutrients', 'fertilizer_translations', 'fertilizer_images', 'knowledge_sources'] as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    return $snapshot;
}

function assertNoFertilizersImported(): void
{
    test()->assertDatabaseCount('fertilizers', 0);
    test()->assertDatabaseCount('fertilizer_nutrients', 0);
    test()->assertDatabaseCount('fertilizer_translations', 0);
}

test('the supplied JSON imports 61 pending drafts with mapped codes exact nutrients and both languages', function () {
    $types = ['Straight' => 'straight', 'Complex' => 'complex', 'Mixed' => 'mixed', 'Water Soluble' => 'water_soluble', 'Organic' => 'organic',
        'Biofertilizer' => 'biofertilizer', 'Micronutrient' => 'micronutrient', 'Soil Amendment' => 'soil_amendment', 'Other' => 'other'];
    $forms = ['Granular' => 'granular', 'Prilled' => 'prilled', 'Powder' => 'powder', 'Crystalline' => 'crystalline', 'Liquid' => 'liquid',
        'Suspension' => 'suspension', 'Other' => 'other'];

    $this->artisan('db:seed', ['--class' => FertilizerSeeder::class, '--no-interaction' => true])
        ->expectsOutputToContain('Fertilizer Seeder completed successfully.')
        ->expectsOutputToContain('JSON file: '.database_path(FertilizerSeeder::FILE))
        ->expectsOutputToContain('Fertilizers processed: 61')
        ->expectsOutputToContain('Fertilizers inserted: 61')
        ->expectsOutputToContain('Fertilizers reused: 0')
        ->expectsOutputToContain('Nutrients inserted: 20')
        ->expectsOutputToContain('Translations inserted: 122')
        ->expectsOutputToContain('Images inserted: 0')
        ->expectsOutputToContain('Fertilizers without nutrient composition: 49')
        ->expectsOutputToContain('Conflicts preserved for administrator review: 0')
        ->expectsOutputToContain('Total records inserted: 203')
        ->assertSuccessful();

    $this->assertDatabaseCount('fertilizers', 61);
    $this->assertDatabaseCount('fertilizer_nutrients', 20);
    $this->assertDatabaseCount('fertilizer_translations', 122);
    $this->assertDatabaseCount('fertilizer_images', 0);
    $this->assertDatabaseCount('knowledge_sources', 0);
    expect(Fertilizer::query()->has('nutrients')->count())->toBe(12);
    expect(Fertilizer::query()->doesntHave('nutrients')->count())->toBe(49);
    // Records whose type needs nutrients but which have none are completed yet stay hidden from farmers.
    expect(Fertilizer::published()->count())->toBe(50);
    $status = ['verification_status' => 'verified', 'is_active' => true, 'requested_is_active' => true, 'setup_status' => 'completed', 'completed_step' => 5];
    foreach (fertilizerSeederData()['fertilizers'] as $record) {
        $this->assertDatabaseHas('fertilizers', [...Arr::except($record, ['nutrients', 'translations']), ...$status,
            'fertilizer_type' => $types[$record['fertilizer_type']], 'form' => $forms[$record['form']]]);
        $fertilizer = Fertilizer::query()->where('slug', $record['slug'])->sole();
        expect($fertilizer->only(['source_id', ...array_keys($status)]))->toBe(['source_id' => null, ...$status]);
        expect($fertilizer->nutrients->map->only(['nutrient_code', 'content_value', 'content_unit_code'])->all())->toBe(array_map(fn (array $row): array => [
            'nutrient_code' => $row['nutrient_code'], 'content_value' => number_format($row['content_value'], 4, '.', ''), 'content_unit_code' => $row['content_unit_code'],
        ], $record['nutrients']));
        foreach ($record['translations'] as $translation) {
            $this->assertDatabaseHas('fertilizer_translations', ['fertilizer_id' => $fertilizer->id, ...$translation]);
        }
    }
    $this->assertDatabaseHas('fertilizers', ['slug' => 'npk-water-soluble-19-19-19', 'fertilizer_type' => 'water_soluble', 'grade' => '19-19-19']);
    $this->assertDatabaseHas('fertilizer_nutrients', ['nutrient_code' => 'N', 'content_value' => '20.6000']);
    $this->assertDatabaseHas('fertilizer_translations', ['locale' => 'hi', 'name' => 'यूरिया', 'description' => 'अमाइड वर्ग का नाइट्रोजन उर्वरक।']);
});

test('a second run inserts nothing and leaves every row and timestamp unchanged', function () {
    $this->freezeTime();
    $this->seed(FertilizerSeeder::class);
    $snapshot = fertilizerSeederSnapshot();
    $this->travel(1)->days();

    $this->artisan('db:seed', ['--class' => FertilizerSeeder::class, '--no-interaction' => true])
        ->expectsOutputToContain('Fertilizers inserted: 0')
        ->expectsOutputToContain('Fertilizers reused: 61')
        ->expectsOutputToContain('Nutrients inserted: 0')
        ->expectsOutputToContain('Nutrients preserved: 20')
        ->expectsOutputToContain('Translations inserted: 0')
        ->expectsOutputToContain('Translations preserved: 122')
        ->expectsOutputToContain('Conflicts preserved for administrator review: 0')
        ->expectsOutputToContain('Total records inserted: 0')
        ->assertSuccessful();

    expect(fertilizerSeederSnapshot())->toBe($snapshot);
});

test('existing fertilizers keep master data draft status nutrients and translations while only missing rows are added', function () {
    $source = KnowledgeSource::factory()->active()->create();
    $urea = Fertilizer::factory()->create(['slug' => 'urea', 'brand_name' => 'Admin brand', 'source_id' => $source->id, 'verification_status' => 'pending',
        'is_active' => false, 'requested_is_active' => false, 'setup_status' => 'draft', 'completed_step' => 3]);
    $english = FertilizerTranslation::factory()->for($urea)->create(['locale' => 'en', 'name' => 'Administrator urea', 'description' => 'Edited by an administrator.']);
    $nitrogen = FertilizerNutrient::factory()->for($urea)->create(['nutrient_code' => 'N', 'content_value' => '1.5000', 'content_unit_code' => 'g_per_l']);
    $dap = Fertilizer::factory()->create(['slug' => 'diammonium-phosphate', 'fertilizer_type' => 'complex', 'form' => 'other']);
    FertilizerNutrient::factory()->for($dap)->create(['nutrient_code' => 'N', 'content_value' => '18', 'content_unit_code' => 'percent_ww']);
    $before = [$urea->fresh()->getRawOriginal(), $english->fresh()->getRawOriginal(), $nitrogen->fresh()->getRawOriginal(), $dap->fresh()->getRawOriginal()];
    [$seeder, $output] = fertilizerSeederConsole();

    $seeder->__invoke();

    expect([$urea->fresh()->getRawOriginal(), $english->fresh()->getRawOriginal(), $nitrogen->fresh()->getRawOriginal(), $dap->fresh()->getRawOriginal()])->toBe($before);
    expect($urea->nutrients()->pluck('id')->all())->toBe([$nitrogen->id]);
    expect($urea->translations()->pluck('locale')->sort()->values()->all())->toBe(['en', 'hi']);
    $this->assertDatabaseHas('fertilizer_translations', ['fertilizer_id' => $urea->id, 'locale' => 'hi', 'name' => 'यूरिया']);
    expect($dap->nutrients()->pluck('nutrient_code')->all())->toBe(['N', 'P2O5']);
    $this->assertDatabaseCount('fertilizers', 61);
    $this->assertDatabaseCount('fertilizer_nutrients', 20);
    $this->assertDatabaseCount('fertilizer_translations', 122);
    expect($output->fetch())->toContain(
        'Fertilizers inserted: 59', 'Fertilizers reused: 2', 'Nutrients inserted: 18', 'Nutrients preserved: 2',
        'Translations inserted: 121', 'Translations preserved: 1', 'Total records inserted: 198',
        'bhoomitraa_fertilizers.json [urea] verification_status: differs from JSON; existing value preserved for administrator review.',
        '[urea] is_active:', '[urea] requested_is_active:', '[urea] setup_status:', '[urea] completed_step:', '[urea] source_id:', '[urea] brand_name:',
        '[urea] nutrients.N content_value:', '[urea] nutrients.N content_unit_code:', '[urea] translations.en name:', '[urea] translations.en description:',
    );
});

test('imported fertilizers open in the Fertilizer Manager as verified active completed records that stay editable', function () {
    $this->seed(FertilizerSeeder::class);
    $record = fertilizerSeederData()['fertilizers'][0];
    $urea = Fertilizer::query()->where('slug', 'urea')->sole();
    $admin = AdminUser::factory()->superUser()->create();
    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken);

    expect(array_column($this->getJson('/api/admin/fertilizers?keyword=urea&per_page=100')->assertOk()->json('data'), 'id'))->toContain($urea->id);
    $this->getJson('/api/admin/fertilizers/'.$urea->id)->assertOk()->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.completed_step', 5)
        ->assertJsonPath('data.next_step', null)->assertJsonPath('data.verification_status', 'verified')->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.source', null)->assertJsonPath('data.composition_notes', $record['composition_notes'])
        ->assertJsonPath('data.nutrients.0.content_value', '46.0000')->assertJsonPath('data.translations.hi.name', 'यूरिया');
    expect(Fertilizer::published()->pluck('slug')->all())->toContain('urea')->not->toContain('basic-slag');

    // requested_is_active is set too, so saving media keeps the product active.
    $this->postJson('/api/admin/fertilizers/'.$urea->id.'/step-4', ['verification_status' => 'verified'])->assertOk()->assertJsonPath('data.is_active', true);
    $this->patchJson('/api/admin/fertilizers/'.$urea->id.'/step-1', ['brand_name' => 'Reviewed brand'])->assertOk()
        ->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.is_active', false);

    $withoutComposition = Fertilizer::query()->where('slug', 'basic-slag')->sole();
    expect($withoutComposition->fertilizer_type)->toBe('straight');
    $this->getJson('/api/admin/fertilizers/'.$withoutComposition->id.'/review')->assertOk()->assertJsonPath('data.ready_to_finalize', false)
        ->assertJsonStructure(['data' => ['readiness_errors' => ['nutrients']]]);
});

test('missing unreadable malformed and wrongly shaped files abort before any write', function (?string $contents, string $reason) {
    useFertilizerSeederFile($contents);

    expect(fn () => app(FertilizerSeeder::class)->__invoke())->toThrow(RuntimeException::class, 'bhoomitraa_fertilizers.json '.$reason);

    assertNoFertilizersImported();
})->with([
    'missing file' => [null, '[file]'],
    'malformed JSON' => ['{"fertilizers": [', '[JSON]'],
    'invalid UTF-8' => ["{\"fertilizers\": [\"\xB1\"]}", '[JSON]'],
    'list root' => ['[]', '[root]'],
    'missing fertilizers' => ['{"metadata": {}}', '[root]'],
    'fertilizers object' => ['{"fertilizers": {"urea": {}}}', '[root]'],
    'scalar record' => ['{"fertilizers": [false]}', '[record 1] record'],
]);

test('invalid or unmapped values report the slug field and value without importing earlier valid records', function (string $field, mixed $value, string $reason) {
    $records = array_slice(fertilizerSeederData()['fertilizers'], 0, 2);
    data_set($records[1], $field, $value);
    writeFertilizerSeederRecords($records);

    expect(fn () => app(FertilizerSeeder::class)->__invoke())->toThrow(UnexpectedValueException::class,
        'bhoomitraa_fertilizers.json ['.$records[1]['slug'].'] '.$field.' = '.Str::limit(json_encode($value, JSON_UNESCAPED_UNICODE), 80).': '.$reason);

    assertNoFertilizersImported();
})->with([
    'type label case' => ['fertilizer_type', 'Water soluble', 'Not a configured fertilizer type. Use one of: Straight, Complex'],
    'unknown type' => ['fertilizer_type', 'Fertiliser', 'Not a configured fertilizer type.'],
    'unknown form' => ['form', 'Pellet', 'Not a configured fertilizer form. Use one of: Granular'],
    'unit' => ['default_unit_code', 'quintal', 'Not a configured unit code.'],
    'missing unit' => ['default_unit_code', null, 'The default unit code field is required.'],
    'elemental phosphorus' => ['nutrients.0.nutrient_code', 'P', 'Not a configured nutrient code'],
    'content unit' => ['nutrients.0.content_unit_code', 'ppm', 'Not a configured content unit.'],
    'negative content' => ['nutrients.0.content_value', -1, 'The nutrients.0.content_value field must be at least 0.'],
    'missing content' => ['nutrients.0.content_value', null, 'The nutrients.0.content_value field is required.'],
    'excess precision' => ['nutrients.0.content_value', 1.23456, 'The nutrients.0.content_value field must have 0-4 decimal places.'],
    'percentage range' => ['nutrients.0.content_value', 100.5, 'Percentage content must be between 0 and 100.'],
    'nutrient group' => ['nutrients.0.group', 'micronutrient', 'Does not match the configured group "primary" for N.'],
    'locale' => ['translations.1.locale', 'fr', 'Not a supported language.'],
    'missing name' => ['translations.0.name', null, 'The translations.0.name field is required.'],
    'name length' => ['translations.0.name', str_repeat('x', 201), 'The translations.0.name field must not be greater than 200 characters.'],
    'slug format' => ['slug', 'Ammonium Sulphate', 'The slug field format is invalid.'],
    'pack without unit' => ['reference_pack_quantity', 50, 'Provide both a positive pack quantity and a compatible pack unit'],
    'pack quantity' => ['reference_pack_quantity', 0, 'The reference pack quantity field must be greater than 0.'],
    'verification status' => ['verification_status', 'approved', 'The selected verification status is invalid.'],
    'active' => ['is_active', 2, 'The is_active field must be a JSON boolean or 0/1.'],
    'boolean string' => ['requested_is_active', 'false', 'The requested_is_active field must be a JSON boolean or 0/1.'],
    'setup status' => ['setup_status', 'published', 'The selected setup status is invalid.'],
    'step' => ['completed_step', 6, 'The completed step field must be between 1 and 5.'],
    'unknown source' => ['source_id', 999, 'The selected source id is invalid.'],
    'unexpected field' => ['image', 'urea.jpg', 'Unsupported field.'],
]);

test('duplicate slugs codes nutrients and locales and a missing English translation are rejected before persistence', function (Closure $mutate, string $message) {
    $records = array_slice(fertilizerSeederData()['fertilizers'], 0, 2);
    writeFertilizerSeederRecords($mutate($records));

    expect(fn () => app(FertilizerSeeder::class)->__invoke())->toThrow(UnexpectedValueException::class, $message);

    expect(Fertilizer::query()->whereIn('slug', ['urea', 'ammonium-sulphate'])->exists())->toBeFalse();
})->with([
    'slug' => [fn (array $records): array => [$records[0], $records[0]], '[urea] slug = "urea": Duplicate slug in the JSON file.'],
    'fertilizer code' => [function (array $records): array {
        $records[0]['fertilizer_code'] = 'FRT-1';
        $records[1]['fertilizer_code'] = 'FRT-1';

        return $records;
    }, '[ammonium-sulphate] fertilizer_code = "FRT-1": Duplicate fertilizer code in the JSON file (also used by urea).'],
    'nutrient code in another unit' => [function (array $records): array {
        $records[0]['nutrients'][] = ['nutrient_code' => 'N', 'content_value' => 4, 'content_unit_code' => 'g_per_l'];

        return $records;
    }, '[urea] nutrients.1.nutrient_code = "N": Duplicate nutrient code'],
    'translation locale' => [function (array $records): array {
        $records[0]['translations'][1] = $records[0]['translations'][0];

        return $records;
    }, '[urea] translations.1.locale = "en": Duplicate translation locale.'],
    'missing English' => [function (array $records): array {
        $records[0]['translations'] = [$records[0]['translations'][1]];

        return $records;
    }, '[urea] translations = '],
]);

test('a new fertilizer code already used by another existing fertilizer is reported as a conflict', function () {
    $other = Fertilizer::factory()->create(['slug' => 'admin-product', 'fertilizer_code' => 'FRT-1']);
    $records = array_slice(fertilizerSeederData()['fertilizers'], 0, 1);
    $records[0]['fertilizer_code'] = 'FRT-1';
    writeFertilizerSeederRecords($records);

    expect(fn () => app(FertilizerSeeder::class)->__invoke())->toThrow(UnexpectedValueException::class,
        '[urea] fertilizer_code = "FRT-1": already used by the existing fertilizer "admin-product".');

    $this->assertDatabaseCount('fertilizers', 1);
    expect($other->fresh()->fertilizer_code)->toBe('FRT-1');
});

test('a nutrient group matching the backend configuration is accepted but never stored', function () {
    $records = array_slice(fertilizerSeederData()['fertilizers'], 0, 1);
    $records[0]['nutrients'][0]['group'] = 'primary';
    writeFertilizerSeederRecords($records);

    $this->seed(FertilizerSeeder::class);

    $this->assertDatabaseHas('fertilizer_nutrients', ['nutrient_code' => 'N', 'content_value' => '46.0000']);
    expect(array_keys((array) DB::table('fertilizer_nutrients')->sole()))->not->toContain('group');
});

test('a persistence failure rolls back every fertilizer nutrient and translation and prints no summary', function () {
    [$seeder, $output] = fertilizerSeederConsole();
    $created = 0;
    Event::listen('eloquent.creating: '.FertilizerTranslation::class, function () use (&$created): void {
        if (++$created === 100) {
            throw new RuntimeException('Simulated translation persistence failure.');
        }
    });

    expect(fn () => $seeder->__invoke())->toThrow(RuntimeException::class, 'Simulated translation persistence failure.');

    assertNoFertilizersImported();
    expect($output->fetch())->toBe('');
});

test('a unique constraint violation during the import is reported and rolls everything back', function () {
    Event::listen('eloquent.creating: '.Fertilizer::class, function (Fertilizer $fertilizer): void {
        if ($fertilizer->slug === 'diammonium-phosphate') {
            DB::table('fertilizers')->insert([...Fertilizer::factory()->raw(['slug' => 'diammonium-phosphate']), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    expect(fn () => app(FertilizerSeeder::class)->__invoke())->toThrow(RuntimeException::class, 'created by another process during the import');

    assertNoFertilizersImported();
});

test('default database seeding runs the fertilizer import', function () {
    [$seeder] = fertilizerSeederConsole(DatabaseSeeder::class);

    $seeder->__invoke();

    $this->assertDatabaseCount('fertilizers', 61);
    $this->assertDatabaseCount('fertilizer_nutrients', 20);
    $this->assertDatabaseCount('fertilizer_translations', 122);
});
