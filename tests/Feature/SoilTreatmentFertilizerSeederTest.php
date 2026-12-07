<?php

use App\Models\Fertilizer;
use App\Models\SoilTreatment;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SoilTreatmentFertilizerSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->treatmentFertilizerDatabasePath = database_path();
    $this->treatmentFertilizerTemporaryPath = null;
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
});

afterEach(function () {
    app()->useDatabasePath($this->treatmentFertilizerDatabasePath);
    if ($this->treatmentFertilizerTemporaryPath !== null) {
        $root = realpath($this->treatmentFertilizerTemporaryPath);
        if ($root !== false && dirname($root) === realpath(sys_get_temp_dir()) && str_starts_with(basename($root), 'bhoomitraa-treatment-fertilizer-')) {
            File::deleteDirectory($root);
        }
    }
});

function useTreatmentFertilizerFile(?string $contents): void
{
    DB::select('select 1');
    $root = sys_get_temp_dir().'/bhoomitraa-treatment-fertilizer-'.bin2hex(random_bytes(12));
    File::ensureDirectoryExists(dirname($root.'/'.SoilTreatmentFertilizerSeeder::FILE));
    if ($contents !== null) {
        File::put($root.'/'.SoilTreatmentFertilizerSeeder::FILE, $contents);
    }
    test()->treatmentFertilizerTemporaryPath = $root;
    app()->useDatabasePath($root);
}

/** @param list<array<string, mixed>> $records */
function writeTreatmentFertilizerRecords(array $records): void
{
    useTreatmentFertilizerFile(json_encode($records, JSON_THROW_ON_ERROR));
}

/** @return list<array{treatment_id: int, fertilizer_id: int}> */
function treatmentFertilizerRecords(): array
{
    return json_decode(File::get(base_path('database/'.SoilTreatmentFertilizerSeeder::FILE)), true, 512, JSON_THROW_ON_ERROR);
}

/** @param list<array{treatment_id: int, fertilizer_id: int}> $records */
function createTreatmentFertilizerReferences(array $records): void
{
    foreach (array_unique(array_column($records, 'treatment_id')) as $id) {
        SoilTreatment::factory()->create(['id' => $id]);
    }
    foreach (array_unique(array_column($records, 'fertilizer_id')) as $id) {
        Fertilizer::factory()->create(['id' => $id]);
    }
}

/** @return list<array<string, mixed>> */
function treatmentFertilizerPivotSnapshot(): array
{
    return DB::table('soil_treatment_fertilizers')->orderBy('soil_treatment_id')->orderBy('fertilizer_id')
        ->get()->map(fn (object $row): array => (array) $row)->all();
}

/** @return array{SoilTreatmentFertilizerSeeder, BufferedOutput} */
function treatmentFertilizerConsole(): array
{
    $output = new BufferedOutput;
    $command = new Command;
    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));

    return [app(SoilTreatmentFertilizerSeeder::class)->setContainer(app())->setCommand($command), $output];
}

test('the original JSON imports every relationship with timestamps using bulk reference lookups', function () {
    $records = treatmentFertilizerRecords();
    createTreatmentFertilizerReferences($records);
    $treatmentsBefore = SoilTreatment::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $fertilizersBefore = Fertilizer::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    DB::enableQueryLog();
    DB::flushQueryLog();

    app(SoilTreatmentFertilizerSeeder::class)->__invoke();

    $referenceQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "soil_treatments"') || str_contains($query['query'], 'from "fertilizers"'));
    DB::disableQueryLog();
    expect($referenceQueries)->toHaveCount(2);
    $this->assertDatabaseCount('soil_treatment_fertilizers', count($records));
    foreach ($records as $record) {
        $this->assertDatabaseHas('soil_treatment_fertilizers', ['soil_treatment_id' => $record['treatment_id'], 'fertilizer_id' => $record['fertilizer_id']]);
    }
    foreach (treatmentFertilizerPivotSnapshot() as $row) {
        expect($row['created_at'])->not->toBeNull();
        expect($row['updated_at'])->not->toBeNull();
    }
    expect(SoilTreatment::query()->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($treatmentsBefore);
    expect(Fertilizer::query()->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($fertilizersBefore);
});

test('repeating the seeder preserves pivot timestamps and manually assigned fertilizers outside the JSON', function () {
    $this->freezeTime();
    $records = treatmentFertilizerRecords();
    createTreatmentFertilizerReferences($records);
    $manual = Fertilizer::factory()->create();
    $first = $records[0];
    SoilTreatment::findOrFail($first['treatment_id'])->fertilizers()->syncWithoutDetaching([$first['fertilizer_id'], $manual->id]);
    $manualBefore = treatmentFertilizerPivotSnapshot();
    [$seeder, $firstOutput] = treatmentFertilizerConsole();

    $seeder->__invoke();

    $this->assertDatabaseCount('soil_treatment_fertilizers', count($records) + 1);
    foreach ($manualBefore as $row) {
        $this->assertDatabaseHas('soil_treatment_fertilizers', $row);
    }
    expect($firstOutput->fetch())->toContain('New relationships inserted: '.(count($records) - 1), 'Existing relationships preserved: 2');
    $snapshot = treatmentFertilizerPivotSnapshot();
    $this->travel(1)->days();
    $this->artisan('db:seed', ['--class' => SoilTreatmentFertilizerSeeder::class, '--no-interaction' => true])
        ->expectsOutputToContain('New relationships inserted: 0')
        ->expectsOutputToContain('Existing relationships preserved: '.(count($records) + 1))
        ->assertSuccessful();

    expect(treatmentFertilizerPivotSnapshot())->toBe($snapshot);
});

test('multiple fertilizers per treatment and the same fertilizer on multiple treatments are retained', function () {
    $treatments = SoilTreatment::factory()->count(2)->create();
    $fertilizers = Fertilizer::factory()->count(2)->create();
    writeTreatmentFertilizerRecords([
        ['treatment_id' => $treatments[0]->id, 'fertilizer_id' => $fertilizers[0]->id],
        ['treatment_id' => $treatments[0]->id, 'fertilizer_id' => $fertilizers[1]->id],
        ['treatment_id' => $treatments[1]->id, 'fertilizer_id' => $fertilizers[0]->id],
    ]);

    $this->seed(SoilTreatmentFertilizerSeeder::class);

    expect($treatments[0]->fertilizers()->orderBy('fertilizers.id')->pluck('fertilizers.id')->all())->toBe($fertilizers->modelKeys());
    expect($fertilizers[0]->soilTreatments()->orderBy('soil_treatments.id')->pluck('soil_treatments.id')->all())->toBe($treatments->modelKeys());
});

test('missing and malformed files fail without changing relationships', function (?string $contents, string $reason) {
    useTreatmentFertilizerFile($contents);

    expect(fn () => app(SoilTreatmentFertilizerSeeder::class)->__invoke())->toThrow(RuntimeException::class, $reason);

    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
})->with([
    'missing file' => [null, 'problem_treatments_fertilizers.json [file]'],
    'invalid JSON' => ['[{', 'problem_treatments_fertilizers.json [JSON]'],
    'object root' => ['{}', 'problem_treatments_fertilizers.json [root]'],
    'numeric object root' => ['{"0":{"treatment_id":1,"fertilizer_id":1}}', '[root]'],
    'null root' => ['null', '[root]'],
    'scalar record' => ['[false]', 'record 1 (index 0)'],
    'list record' => ['[[1,2]]', 'record: expected a JSON object'],
]);

test('invalid ID fields identify the record and both IDs before any inserts', function (string $field, mixed $value) {
    $treatment = SoilTreatment::factory()->create();
    $fertilizer = Fertilizer::factory()->create();
    $valid = ['treatment_id' => $treatment->id, 'fertilizer_id' => $fertilizer->id];
    writeTreatmentFertilizerRecords([$valid, array_replace($valid, [$field => $value])]);

    expect(fn () => app(SoilTreatmentFertilizerSeeder::class)->__invoke())->toThrow(function (UnexpectedValueException $exception) use ($field) {
        expect($exception->getMessage())->toContain('problem_treatments_fertilizers.json [record 2 (index 1)', 'treatment_id=', 'fertilizer_id=', $field.':');
    });

    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
})->with([
    'zero treatment' => ['treatment_id', 0], 'negative treatment' => ['treatment_id', -1],
    'string treatment' => ['treatment_id', '1'], 'fractional treatment' => ['treatment_id', 1.5],
    'boolean treatment' => ['treatment_id', true], 'null treatment' => ['treatment_id', null],
    'array treatment' => ['treatment_id', [1]],
    'zero fertilizer' => ['fertilizer_id', 0], 'negative fertilizer' => ['fertilizer_id', -1],
    'string fertilizer' => ['fertilizer_id', '1'], 'fractional fertilizer' => ['fertilizer_id', 1.5],
    'boolean fertilizer' => ['fertilizer_id', false], 'null fertilizer' => ['fertilizer_id', null],
    'unexpected field' => ['unapproved', 1],
]);

test('missing required IDs are rejected', function (string $field) {
    $record = ['treatment_id' => 1, 'fertilizer_id' => 1];
    unset($record[$field]);
    writeTreatmentFertilizerRecords([$record]);

    expect(fn () => app(SoilTreatmentFertilizerSeeder::class)->__invoke())->toThrow(UnexpectedValueException::class, $field.':');

    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
})->with(['treatment_id', 'fertilizer_id']);

test('missing database references identify their source pair and stop all inserts', function (string $field) {
    $treatment = SoilTreatment::factory()->create();
    $fertilizer = Fertilizer::factory()->create();
    $valid = ['treatment_id' => $treatment->id, 'fertilizer_id' => $fertilizer->id];
    writeTreatmentFertilizerRecords([$valid, array_replace($valid, [$field => 999999])]);
    [$seeder, $output] = treatmentFertilizerConsole();

    expect(fn () => $seeder->__invoke())->toThrow(UnexpectedValueException::class, $field.':');

    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
    expect($output->fetch())->toContain('999999', 'Import status: failed.');
})->with(['treatment_id', 'fertilizer_id']);

test('duplicate input pairs report their source records and count without being silently deduplicated', function () {
    writeTreatmentFertilizerRecords(array_fill(0, 3, ['treatment_id' => 19, 'fertilizer_id' => 22]));
    [$seeder, $output] = treatmentFertilizerConsole();

    expect(fn () => $seeder->__invoke())->toThrow(UnexpectedValueException::class, 'relationship: duplicate pair; first appears at record 1 (index 0)');

    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
    expect($output->fetch())->toContain('Duplicate input records: 2', 'Import status: failed.');
});

test('the complete import rolls back when a later treatment group fails and preserves prior manual links', function () {
    $treatments = SoilTreatment::factory()->count(2)->create();
    $fertilizer = Fertilizer::factory()->create();
    $manual = Fertilizer::factory()->create();
    $treatments[0]->fertilizers()->syncWithoutDetaching([$manual->id]);
    $before = treatmentFertilizerPivotSnapshot();
    writeTreatmentFertilizerRecords([
        ['treatment_id' => $treatments[0]->id, 'fertilizer_id' => $fertilizer->id],
        ['treatment_id' => $treatments[1]->id, 'fertilizer_id' => $fertilizer->id],
    ]);
    $attempts = 0;
    DB::connection()->beforeExecuting(function (string $query, array $bindings, Connection $connection) use (&$attempts): void {
        if (str_starts_with($query, 'insert into "soil_treatment_fertilizers"') && ++$attempts === 2) {
            throw new RuntimeException('Simulated pivot persistence failure.');
        }
    });
    [$seeder, $output] = treatmentFertilizerConsole();

    expect(fn () => $seeder->__invoke())->toThrow(RuntimeException::class, 'import: unable to save this treatment group');

    expect($attempts)->toBe(2);
    expect(treatmentFertilizerPivotSnapshot())->toBe($before);
    expect($output->fetch())->toContain('Import status: failed.')->not->toContain('New relationships inserted:');
});

test('a missing composite uniqueness constraint stops the import without changing the schema', function () {
    writeTreatmentFertilizerRecords([]);
    Schema::partialMock()->shouldReceive('getIndexes')->once()->with('soil_treatment_fertilizers')->andReturn([]);

    expect(fn () => app(SoilTreatmentFertilizerSeeder::class)->__invoke())->toThrow(RuntimeException::class, 'requires a unique constraint on (soil_treatment_id, fertilizer_id)');

    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
});

test('successful import statistics are emitted only after the outer transaction commits', function () {
    $treatment = SoilTreatment::factory()->create();
    $fertilizer = Fertilizer::factory()->create();
    writeTreatmentFertilizerRecords([['treatment_id' => $treatment->id, 'fertilizer_id' => $fertilizer->id]]);
    [$seeder, $output] = treatmentFertilizerConsole();

    DB::transaction(function () use ($seeder, $output): void {
        $seeder->__invoke();
        expect($output->fetch())->toContain('JSON file:')->not->toContain('New relationships inserted:');
    });

    expect($output->fetch())->toContain('Total relationship records found: 1', 'Total unique soil treatments: 1', 'Total unique fertilizers: 1',
        'New relationships inserted: 1', 'Existing relationships preserved: 0', 'Duplicate input records: 0',
        'Missing treatment IDs: none', 'Missing fertilizer IDs: none', 'Import status: completed successfully.');
});

test('the default seeder imports treatment fertilizer relationships after both catalogs', function () {
    $this->seed(DatabaseSeeder::class);

    $this->assertDatabaseCount('soil_treatments', 61);
    $this->assertDatabaseCount('fertilizers', 61);
    $this->assertDatabaseCount('soil_treatment_fertilizers', count(treatmentFertilizerRecords()));
});

test('an empty relationship list leaves all existing assignments intact', function () {
    $treatment = SoilTreatment::factory()->create();
    $fertilizer = Fertilizer::factory()->create();
    $treatment->fertilizers()->syncWithoutDetaching([$fertilizer->id]);
    $before = treatmentFertilizerPivotSnapshot();
    writeTreatmentFertilizerRecords([]);
    [$seeder, $output] = treatmentFertilizerConsole();

    $seeder->__invoke();

    expect(treatmentFertilizerPivotSnapshot())->toBe($before);
    expect($output->fetch())->toContain('Total relationship records found: 0', 'New relationships inserted: 0', 'Existing relationships preserved: 1');
});
