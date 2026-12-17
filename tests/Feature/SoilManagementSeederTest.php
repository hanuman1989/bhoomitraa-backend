<?php

use App\Models\SoilProblem;
use App\Models\SoilProblemTranslation;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use App\Models\SoilTreatmentTranslation;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SoilManagementSeeder;
use Database\Seeders\SoilProblemSeeder;
use Database\Seeders\SoilProblemTreatmentSeeder;
use Database\Seeders\SoilTreatmentSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->soilSeederOriginalDatabasePath = database_path();
    $this->soilSeederTemporaryPath = null;

    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
});

afterEach(function () {
    app()->useDatabasePath($this->soilSeederOriginalDatabasePath);
    if ($this->soilSeederTemporaryPath !== null) {
        $temporaryRoot = realpath(sys_get_temp_dir());
        $fixtureRoot = realpath($this->soilSeederTemporaryPath);
        if ($fixtureRoot !== false && dirname($fixtureRoot) === $temporaryRoot
            && str_starts_with(basename($fixtureRoot), 'bhoomitraa-soil-seeders-')) {
            File::deleteDirectory($fixtureRoot);
        }
    }
});

/** @return list<array<string, mixed>> */
function soilSeederRecords(string $filename): array
{
    return json_decode(File::get(database_path('data/soil/'.$filename)), true, 512, JSON_THROW_ON_ERROR);
}

function prepareSoilSeederFiles(): void
{
    DB::select('select 1');
    $temporaryPath = sys_get_temp_dir().'/bhoomitraa-soil-seeders-'.bin2hex(random_bytes(12));
    File::ensureDirectoryExists($temporaryPath.'/data/soil');
    foreach (['soil_problems.json', 'soil_treatments.json', 'soil_problem_treatment_mappings.json'] as $filename) {
        File::copy(database_path('data/soil/'.$filename), $temporaryPath.'/data/soil/'.$filename);
    }
    test()->soilSeederTemporaryPath = $temporaryPath;
    app()->useDatabasePath($temporaryPath);
}

/** @param list<array<string, mixed>> $records */
function writeSoilSeederRecords(string $filename, array $records): void
{
    File::put(database_path('data/soil/'.$filename), json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** @param list<array<string, mixed>> $records */
function createSoilMappingReferences(array $records): void
{
    foreach (array_unique(array_column($records, 'soil_problem_slug')) as $slug) {
        SoilProblem::factory()->create(['slug' => $slug]);
    }
    foreach (array_unique(array_column($records, 'soil_treatment_slug')) as $slug) {
        SoilTreatment::factory()->create(['slug' => $slug]);
    }
}

/**
 * @param  class-string<Seeder>  $class
 * @return array{Seeder, BufferedOutput}
 */
function soilSeederConsole(string $class): array
{
    $output = new BufferedOutput;
    $command = new Command;
    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));

    return [app($class)->setContainer(app())->setCommand($command), $output];
}

/** @return array<string, list<array<string, mixed>>> */
function soilSeederSnapshot(): array
{
    $snapshot = [];
    foreach (['soil_problems', 'soil_problem_translations', 'soil_treatments', 'soil_treatment_translations', 'soil_problem_treatments'] as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    return $snapshot;
}

test('the supplied catalogs import verified active problems and draft treatments with both languages', function () {
    prepareSoilSeederFiles();

    $this->seed([SoilProblemSeeder::class, SoilTreatmentSeeder::class]);

    $this->assertDatabaseCount('soil_problems', 50);
    expect(SoilProblem::query()->where('verification_status', 'verified')->where('is_active', true)->count())->toBe(50);
    $this->assertDatabaseCount('soil_problem_translations', 100);
    $this->assertDatabaseCount('soil_treatments', 61);
    $this->assertDatabaseCount('soil_treatment_translations', 122);
    $this->assertDatabaseCount('soil_problem_treatments', 0);
    foreach (soilSeederRecords('soil_problems.json') as $record) {
        $this->assertDatabaseHas('soil_problems', Arr::except($record, 'soil_problem_translations'));
        $problem = SoilProblem::query()->where('slug', $record['slug'])->firstOrFail();
        foreach ($record['soil_problem_translations'] as $translation) {
            $this->assertDatabaseHas('soil_problem_translations', ['soil_problem_id' => $problem->id, ...$translation]);
        }
    }
    foreach (soilSeederRecords('soil_treatments.json') as $record) {
        $this->assertDatabaseHas('soil_treatments', Arr::except($record, 'soil_treatment_translations'));
        $treatment = SoilTreatment::query()->where('slug', $record['slug'])->firstOrFail();
        foreach ($record['soil_treatment_translations'] as $translation) {
            $this->assertDatabaseHas('soil_treatment_translations', ['soil_treatment_id' => $treatment->id, ...$translation]);
        }
    }
});

test('repeating catalog seeders preserves all IDs timestamps and content and reports unchanged counts', function () {
    prepareSoilSeederFiles();
    $this->freezeTime();
    $this->seed([SoilProblemSeeder::class, SoilTreatmentSeeder::class]);
    $snapshot = soilSeederSnapshot();
    $this->travel(1)->days();

    $this->artisan('db:seed', ['--class' => SoilProblemSeeder::class, '--no-interaction' => true])
        ->expectsOutputToContain('Soil problems: 0 created, 0 updated, 50 unchanged.')
        ->expectsOutputToContain('Soil problem translations: 0 created, 0 updated, 100 unchanged.')
        ->assertSuccessful();
    $this->artisan('db:seed', ['--class' => SoilTreatmentSeeder::class, '--no-interaction' => true])
        ->expectsOutputToContain('Soil treatments: 0 created, 0 updated, 61 unchanged.')
        ->expectsOutputToContain('Soil treatment translations: 0 created, 0 updated, 122 unchanged.')
        ->assertSuccessful();

    expect(soilSeederSnapshot())->toBe($snapshot);
});

test('existing administrator content activation verification and setup progress are preserved with conflict warnings', function () {
    prepareSoilSeederFiles();
    $problem = SoilProblem::factory()->create(['slug' => 'soil-compaction', 'sort_order' => 42, 'image' => 'admin/problem.jpg']);
    $english = SoilProblemTranslation::factory()->for($problem)->create(['locale' => 'en', 'name' => 'Administrator problem name']);
    $treatment = SoilTreatment::factory()->published()->create(['slug' => 'controlled-traffic-farming', 'application_days' => 7, 'sort_order' => 23]);
    $problemBefore = $problem->fresh()->getRawOriginal();
    $englishBefore = $english->fresh()->getRawOriginal();
    $treatmentBefore = $treatment->fresh()->getRawOriginal();
    $treatmentTranslationsBefore = $treatment->translations->map->getRawOriginal()->all();
    [$problemSeeder, $problemOutput] = soilSeederConsole(SoilProblemSeeder::class);
    [$treatmentSeeder, $treatmentOutput] = soilSeederConsole(SoilTreatmentSeeder::class);

    $problemSeeder->__invoke();
    $treatmentSeeder->__invoke();

    expect($problem->fresh()->getRawOriginal())->toBe($problemBefore);
    expect($english->fresh()->getRawOriginal())->toBe($englishBefore);
    expect($treatment->fresh()->getRawOriginal())->toBe($treatmentBefore);
    expect($treatment->fresh()->translations->map->getRawOriginal()->all())->toBe($treatmentTranslationsBefore);
    $this->assertDatabaseHas('soil_problem_translations', ['soil_problem_id' => $problem->id, 'locale' => 'hi', 'name' => 'मिट्टी का संघनन']);
    expect($problemOutput->fetch())->toContain('49 created, 0 updated, 1 unchanged.', 'soil_problems.json [soil-compaction] verification_status:', 'soil_problem_translations.en name:', 'preserved for administrator review');
    expect($treatmentOutput->fetch())->toContain('60 created, 0 updated, 1 unchanged.', 'setup_status:', 'completed_step:', 'is_active:', 'requested_is_active:');
});

test('nullable values and empty optional strings are preserved without normalization', function () {
    prepareSoilSeederFiles();
    $problem = soilSeederRecords('soil_problems.json')[0];
    $problem['soil_problem_translations']['en']['short_description'] = '';
    $problem['soil_problem_translations']['hi']['possible_causes'] = null;
    $treatment = soilSeederRecords('soil_treatments.json')[0];
    $treatment['soil_treatment_translations']['en']['benefits'] = '';
    $treatment['soil_treatment_translations']['hi']['precautions'] = null;
    $scheduledTreatment = $treatment;
    $scheduledTreatment['slug'] = 'scheduled-treatment';
    $scheduledTreatment['application_timing'] = 'before_sowing';
    $scheduledTreatment['application_days'] = 15;
    writeSoilSeederRecords('soil_problems.json', [$problem]);
    writeSoilSeederRecords('soil_treatments.json', [$treatment, $scheduledTreatment]);

    $this->seed([SoilProblemSeeder::class, SoilTreatmentSeeder::class]);

    $this->assertDatabaseHas('soil_problems', ['slug' => 'soil-compaction', 'image' => null]);
    $this->assertDatabaseHas('soil_problem_translations', ['locale' => 'en', 'short_description' => '']);
    $this->assertDatabaseHas('soil_problem_translations', ['locale' => 'hi', 'possible_causes' => null]);
    $this->assertDatabaseHas('soil_treatments', ['slug' => 'controlled-traffic-farming', 'application_days' => null]);
    $this->assertDatabaseHas('soil_treatments', ['slug' => 'scheduled-treatment', 'application_days' => 15]);
    $this->assertDatabaseHas('soil_treatment_translations', ['locale' => 'en', 'benefits' => '']);
    $this->assertDatabaseHas('soil_treatment_translations', ['locale' => 'hi', 'precautions' => null]);
});

test('catalog imports never read the knowledge source file', function (bool $malformedSource) {
    prepareSoilSeederFiles();
    if ($malformedSource) {
        File::put(database_path('data/soil/soil_problem_sources.json'), '{invalid source data');
    }

    $this->seed([SoilProblemSeeder::class, SoilTreatmentSeeder::class]);

    $this->assertDatabaseCount('soil_problems', 50);
    $this->assertDatabaseCount('soil_treatments', 61);
    $this->assertDatabaseCount('knowledge_sources', 0);
})->with(['missing source' => false, 'invalid source' => true]);

test('all required files are validated before the parent begins creating records', function (string $filename, ?string $contents, string $reason) {
    prepareSoilSeederFiles();
    if ($contents === null) {
        File::delete(database_path('data/soil/'.$filename));
    } else {
        File::put(database_path('data/soil/'.$filename), $contents);
    }
    $created = 0;
    Event::listen('eloquent.created: '.SoilProblem::class, function () use (&$created): void {
        $created++;
    });

    expect(fn () => app(SoilManagementSeeder::class)->__invoke())
        ->toThrow(RuntimeException::class, $filename.' '.$reason);

    expect($created)->toBe(0);
    $this->assertDatabaseCount('soil_problems', 0);
    $this->assertDatabaseCount('soil_treatments', 0);
})->with([
    'missing problems' => ['soil_problems.json', null, '[file]'],
    'missing treatments' => ['soil_treatments.json', null, '[file]'],
    'missing mappings' => ['soil_problem_treatment_mappings.json', null, '[file]'],
    'malformed problems' => ['soil_problems.json', '[{', '[JSON]'],
    'malformed treatments' => ['soil_treatments.json', '[{', '[JSON]'],
    'malformed mappings' => ['soil_problem_treatment_mappings.json', '[{', '[JSON]'],
    'object root' => ['soil_problems.json', '{}', '[root]'],
    'numeric object root' => ['soil_problems.json', '{"0":{}}', '[root]'],
    'null root' => ['soil_problems.json', 'null', '[root]'],
    'scalar record' => ['soil_problems.json', '[false]', '[record 1] record'],
]);

test('invalid catalog fields report the file slug and field without importing earlier valid rows', function (string $class, string $filename, string $field, mixed $value) {
    prepareSoilSeederFiles();
    $records = array_slice(soilSeederRecords($filename), 0, 2);
    data_set($records[1], $field, $value);
    writeSoilSeederRecords($filename, $records);

    expect(fn () => app($class)->__invoke())
        ->toThrow(UnexpectedValueException::class, $filename.' ['.$records[1]['slug'].'] '.$field.':');

    $this->assertDatabaseCount('soil_problems', 0);
    $this->assertDatabaseCount('soil_problem_translations', 0);
    $this->assertDatabaseCount('soil_treatments', 0);
    $this->assertDatabaseCount('soil_treatment_translations', 0);
})->with([
    'problem type' => [SoilProblemSeeder::class, 'soil_problems.json', 'problem_type', 'invalid'],
    'priority' => [SoilProblemSeeder::class, 'soil_problems.json', 'default_priority', 'urgent'],
    'problem verification' => [SoilProblemSeeder::class, 'soil_problems.json', 'verification_status', 'approved'],
    'image length' => [SoilProblemSeeder::class, 'soil_problems.json', 'image', str_repeat('x', 501)],
    'unsigned sort order' => [SoilProblemSeeder::class, 'soil_problems.json', 'sort_order', -1],
    'sort order overflow' => [SoilProblemSeeder::class, 'soil_problems.json', 'sort_order', 65536],
    'integer string' => [SoilProblemSeeder::class, 'soil_problems.json', 'sort_order', '2'],
    'boolean string' => [SoilProblemSeeder::class, 'soil_problems.json', 'is_active', 'false'],
    'missing Hindi' => [SoilProblemSeeder::class, 'soil_problems.json', 'soil_problem_translations.hi', null],
    'locale mismatch' => [SoilProblemSeeder::class, 'soil_problems.json', 'soil_problem_translations.en.locale', 'hi'],
    'translation name length' => [SoilProblemSeeder::class, 'soil_problems.json', 'soil_problem_translations.en.name', str_repeat('x', 256)],
    'short description length' => [SoilProblemSeeder::class, 'soil_problems.json', 'soil_problem_translations.en.short_description', str_repeat('x', 501)],
    'required description' => [SoilProblemSeeder::class, 'soil_problems.json', 'soil_problem_translations.hi.description', null],
    'treatment type' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'treatment_type', 'invalid'],
    'timing' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'application_timing', 'invalid'],
    'negative days' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'application_days', -1],
    'days overflow' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'application_days', 65536],
    'invalid boolean' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'requires_soil_test', 2],
    'setup status' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'setup_status', 'published'],
    'setup step' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'completed_step', 6],
    'unexpected field' => [SoilTreatmentSeeder::class, 'soil_treatments.json', 'unapproved_field', 'value'],
]);

test('duplicate catalog slugs and duplicate mappings are rejected before persistence', function (string $class, string $filename) {
    prepareSoilSeederFiles();
    $record = soilSeederRecords($filename)[0];
    writeSoilSeederRecords($filename, [$record, $record]);

    expect(fn () => app($class)->__invoke())->toThrow(UnexpectedValueException::class, 'duplicate entry');

    $this->assertDatabaseCount('soil_problems', 0);
    $this->assertDatabaseCount('soil_treatments', 0);
    $this->assertDatabaseCount('soil_problem_treatments', 0);
})->with([
    'problem' => [SoilProblemSeeder::class, 'soil_problems.json'],
    'treatment' => [SoilTreatmentSeeder::class, 'soil_treatments.json'],
    'mapping' => [SoilProblemTreatmentSeeder::class, 'soil_problem_treatment_mappings.json'],
]);

test('individual catalog imports roll back master and translation writes on a persistence failure', function (string $seeder, string $translationClass, string $masterTable, string $translationTable) {
    prepareSoilSeederFiles();
    Event::listen('eloquent.creating: '.$translationClass, function (object $translation): void {
        if ($translation->locale === 'hi') {
            throw new RuntimeException('Simulated translation persistence failure.');
        }
    });

    expect(fn () => app($seeder)->__invoke())->toThrow(RuntimeException::class, 'Simulated translation persistence failure');

    $this->assertDatabaseCount($masterTable, 0);
    $this->assertDatabaseCount($translationTable, 0);
})->with([
    'problem' => [SoilProblemSeeder::class, SoilProblemTranslation::class, 'soil_problems', 'soil_problem_translations'],
    'treatment' => [SoilTreatmentSeeder::class, SoilTreatmentTranslation::class, 'soil_treatments', 'soil_treatment_translations'],
]);

test('missing relationship references report the filename both slugs and unresolved field', function (string $field) {
    prepareSoilSeederFiles();
    $record = soilSeederRecords('soil_problem_treatment_mappings.json')[0];
    SoilProblem::factory()->create(['slug' => $record['soil_problem_slug']]);
    SoilTreatment::factory()->create(['slug' => $record['soil_treatment_slug']]);
    $record[$field] = 'missing-record';
    writeSoilSeederRecords('soil_problem_treatment_mappings.json', [$record]);

    expect(fn () => app(SoilProblemTreatmentSeeder::class)->__invoke())
        ->toThrow(UnexpectedValueException::class, 'soil_problem_treatment_mappings.json ['.$record['soil_problem_slug'].' => '.$record['soil_treatment_slug'].'] '.$field.': unresolved');

    $this->assertDatabaseCount('soil_problem_treatments', 0);
})->with(['missing problem' => 'soil_problem_slug', 'missing treatment' => 'soil_treatment_slug']);

test('mapping import preserves administrator edits verified activation and relationships absent from JSON', function () {
    prepareSoilSeederFiles();
    $this->seed([SoilProblemSeeder::class, SoilTreatmentSeeder::class]);
    $problem = SoilProblem::query()->where('slug', 'soil-compaction')->firstOrFail();
    $treatment = SoilTreatment::query()->where('slug', 'controlled-traffic-farming')->firstOrFail();
    $mapping = $treatment->problemTreatments()->create(['soil_problem_id' => $problem->id, 'recommendation_type' => 'primary', 'allowed_evidence' => ['lab_supported'], 'sort_order' => 42]);
    $mapping->forceFill(['verification_status' => 'verified', 'is_active' => true])->save();
    $unmappedProblem = SoilProblem::query()->where('slug', 'chlorine-deficiency')->firstOrFail();
    $unrelated = $treatment->problemTreatments()->create(['soil_problem_id' => $unmappedProblem->id, 'allowed_evidence' => ['reported']]);
    $mappingBefore = $mapping->fresh()->getRawOriginal();
    $unrelatedBefore = $unrelated->fresh()->getRawOriginal();
    [$seeder, $output] = soilSeederConsole(SoilProblemTreatmentSeeder::class);

    $seeder->__invoke();

    expect($mapping->fresh()->getRawOriginal())->toBe($mappingBefore);
    expect($unrelated->fresh()->getRawOriginal())->toBe($unrelatedBefore);
    $this->assertDatabaseCount('soil_problem_treatments', 160);
    expect($output->fetch())->toContain(
        '158 created, 0 updated, 1 unchanged.',
        'soil_problem_treatment_mappings.json [soil-compaction => controlled-traffic-farming]',
        'recommendation_type:', 'allowed_evidence:', 'sort_order:', 'verification_status:', 'is_active:',
        'preserved for administrator review',
    );
});

test('the parent rolls back every catalog table and suppresses successful summaries when mappings fail', function () {
    prepareSoilSeederFiles();
    [$seeder, $output] = soilSeederConsole(SoilManagementSeeder::class);
    $attempts = 0;
    Event::listen('eloquent.creating: '.SoilProblemTreatment::class, function () use (&$attempts): void {
        if (++$attempts === 2) {
            throw new RuntimeException('Simulated mapping persistence failure.');
        }
    });

    expect(fn () => $seeder->__invoke())->toThrow(RuntimeException::class, 'Simulated mapping persistence failure.');

    foreach (['soil_problems', 'soil_problem_translations', 'soil_treatments', 'soil_treatment_translations', 'soil_problem_treatments'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect($output->fetch())->toBe('');
});

test('default database seeding imports the soil catalog and preserves existing users on rerun', function () {
    [$seeder] = soilSeederConsole(DatabaseSeeder::class);
    $user = User::factory()->create(['email' => 'test@example.com']);
    $originalUser = $user->refresh()->getRawOriginal();

    $seeder->__invoke();
    $seeder->__invoke();

    $this->assertDatabaseCount('users', 1);
    expect($user->refresh()->getRawOriginal())->toBe($originalUser);
    $this->assertDatabaseCount('soil_problems', 50);
    $this->assertDatabaseCount('soil_treatments', 61);
    $this->assertDatabaseCount('soil_problem_treatments', 159);
});

test('the parent imports all 492 records from the original JSON and reruns without changing existing data', function () {
    $this->freezeTime();
    $this->seed(SoilManagementSeeder::class);
    $snapshot = soilSeederSnapshot();

    $this->assertDatabaseCount('soil_problems', 50);
    $this->assertDatabaseCount('soil_problem_translations', 100);
    $this->assertDatabaseCount('soil_treatments', 61);
    $this->assertDatabaseCount('soil_treatment_translations', 122);
    $this->assertDatabaseCount('soil_problem_treatments', 159);
    $this->assertDatabaseCount('knowledge_sources', 0);
    $this->travel(1)->days();

    $this->seed(SoilManagementSeeder::class);

    expect(soilSeederSnapshot())->toBe($snapshot);
});

test('successful summaries wait for the outer import commit', function () {
    [$seeder, $output] = soilSeederConsole(SoilProblemSeeder::class);

    DB::transaction(function () use ($seeder, $output): void {
        $seeder->__invoke();
        expect($output->fetch())->toBe('');
    });

    expect($output->fetch())->toContain('Soil problems: 50 created, 0 updated, 0 unchanged.', 'Soil problem translations: 100 created, 0 updated, 0 unchanged.');
});

test('all 159 revised mappings preserve resolved IDs JSON arrays SQL nulls sort order and inactive defaults', function () {
    $records = soilSeederRecords('soil_problem_treatment_mappings.json');
    createSoilMappingReferences($records);
    $unmappedSlugs = ['chlorine-deficiency', 'degraded-alkali-soil', 'shallow-stony-soil'];
    foreach ($unmappedSlugs as $slug) {
        SoilProblem::factory()->create(['slug' => $slug]);
    }
    $problemIds = SoilProblem::query()->pluck('id', 'slug');
    $treatmentIds = SoilTreatment::query()->pluck('id', 'slug');
    [$seeder, $output] = soilSeederConsole(SoilProblemTreatmentSeeder::class);

    DB::transaction(function () use ($seeder, $output): void {
        $seeder->__invoke();
        expect($output->fetch())->toBe('');
    });

    $this->assertDatabaseCount('soil_problem_treatments', 159);
    foreach ($records as $record) {
        $identity = ['soil_problem_id' => $problemIds[$record['soil_problem_slug']], 'soil_treatment_id' => $treatmentIds[$record['soil_treatment_slug']]];
        $mapping = SoilProblemTreatment::query()->where($identity)->firstOrFail();
        $this->assertDatabaseHas('soil_problem_treatments', [
            ...$identity,
            'recommendation_type' => $record['recommendation_type'],
            'applicability_conditions' => null,
            'sort_order' => $record['sort_order'],
            'verification_status' => 'pending',
            'is_active' => false,
        ]);
        expect($mapping->allowed_evidence)->toBe($record['allowed_evidence']);
        expect(json_decode($mapping->getRawOriginal('allowed_evidence'), true, 512, JSON_THROW_ON_ERROR))->toBe($record['allowed_evidence']);
        expect($mapping->applicability_conditions)->toBeNull();
    }
    expect(SoilProblemTreatment::query()->whereIn('soil_problem_id', $problemIds->only($unmappedSlugs)->values())->count())->toBe(0);
    expect($output->fetch())->toContain('Problem-treatment relationships: 159 created, 0 updated, 0 unchanged.');
});

test('repeating the revised mapping import preserves all IDs creation times update times and values', function () {
    $this->freezeTime();
    createSoilMappingReferences(soilSeederRecords('soil_problem_treatment_mappings.json'));
    $this->seed(SoilProblemTreatmentSeeder::class);
    $snapshot = soilSeederSnapshot();
    $this->travel(1)->days();

    $this->artisan('db:seed', ['--class' => SoilProblemTreatmentSeeder::class, '--no-interaction' => true])
        ->expectsOutputToContain('Problem-treatment relationships: 0 created, 0 updated, 159 unchanged.')
        ->doesntExpectOutputToContain('preserved for administrator review')
        ->assertSuccessful();

    expect(soilSeederSnapshot())->toBe($snapshot);
});

test('each supported recommendation type can be imported with the maximum valid sort order', function (string $recommendationType) {
    prepareSoilSeederFiles();
    $record = soilSeederRecords('soil_problem_treatment_mappings.json')[0];
    createSoilMappingReferences([$record]);
    $record['recommendation_type'] = $recommendationType;
    $record['sort_order'] = 65535;
    writeSoilSeederRecords('soil_problem_treatment_mappings.json', [$record]);

    $this->seed(SoilProblemTreatmentSeeder::class);

    $this->assertDatabaseCount('soil_problem_treatments', 1);
    $this->assertDatabaseHas('soil_problem_treatments', ['recommendation_type' => $recommendationType, 'sort_order' => 65535, 'verification_status' => 'pending', 'is_active' => false]);
})->with(['primary', 'supportive', 'alternative', 'preventive', 'confirmation']);

test('a mapping that repeats an evidence type is imported', function () {
    prepareSoilSeederFiles();
    $record = soilSeederRecords('soil_problem_treatment_mappings.json')[0];
    createSoilMappingReferences([$record]);
    $record['allowed_evidence'] = ['reported', 'reported'];
    writeSoilSeederRecords('soil_problem_treatment_mappings.json', [$record]);

    $this->seed(SoilProblemTreatmentSeeder::class);

    $this->assertDatabaseCount('soil_problem_treatments', 1);
    expect(SoilProblemTreatment::query()->sole()->allowed_evidence)->toBe(['reported', 'reported']);
});

test('invalid mapping fields report the source pair and field without importing preceding valid rows', function (string $field, mixed $value, string $errorField) {
    prepareSoilSeederFiles();
    $records = array_slice(soilSeederRecords('soil_problem_treatment_mappings.json'), 0, 2);
    createSoilMappingReferences($records);
    data_set($records[1], $field, $value);
    writeSoilSeederRecords('soil_problem_treatment_mappings.json', $records);

    expect(fn () => app(SoilProblemTreatmentSeeder::class)->__invoke())
        ->toThrow(UnexpectedValueException::class, 'soil_problem_treatment_mappings.json ['.$records[1]['soil_problem_slug'].' => '.$records[1]['soil_treatment_slug'].'] '.$errorField.':');

    $this->assertDatabaseCount('soil_problem_treatments', 0);
})->with([
    'unsupported recommendation' => ['recommendation_type', 'unknown', 'recommendation_type'],
    'empty evidence' => ['allowed_evidence', [], 'allowed_evidence'],
    'unsupported evidence' => ['allowed_evidence', ['unknown'], 'allowed_evidence.0'],
    'evidence object' => ['allowed_evidence', ['lab' => 'lab_supported'], 'allowed_evidence'],
    'encoded evidence string' => ['allowed_evidence', '["lab_supported"]', 'allowed_evidence'],
    'unsupported conditions' => ['applicability_conditions', ['field' => 'ph', 'operator' => 'lt', 'value' => 5.5], 'applicability_conditions'],
    'empty conditions array' => ['applicability_conditions', [], 'applicability_conditions'],
    'encoded conditions string' => ['applicability_conditions', '{}', 'applicability_conditions'],
    'negative sort order' => ['sort_order', -1, 'sort_order'],
    'sort order overflow' => ['sort_order', 65536, 'sort_order'],
    'sort order string' => ['sort_order', '1', 'sort_order'],
    'unsupported verification' => ['verification_status', 'approved', 'verification_status'],
    'invalid activation' => ['is_active', 'false', 'is_active'],
    'client supplied database ID' => ['soil_problem_id', 7, 'soil_problem_id'],
]);

test('mapping records require every supplied import field including nullable conditions', function (string $field) {
    prepareSoilSeederFiles();
    $record = soilSeederRecords('soil_problem_treatment_mappings.json')[0];
    unset($record[$field]);
    writeSoilSeederRecords('soil_problem_treatment_mappings.json', [$record]);

    expect(fn () => app(SoilProblemTreatmentSeeder::class)->__invoke())
        ->toThrow(UnexpectedValueException::class, $field.':');

    $this->assertDatabaseCount('soil_problem_treatments', 0);
})->with(['soil_problem_slug', 'soil_treatment_slug', 'recommendation_type', 'allowed_evidence', 'applicability_conditions', 'sort_order', 'verification_status', 'is_active']);

test('a trailing unresolved relationship leaves previously imported administrator data intact', function () {
    prepareSoilSeederFiles();
    $records = soilSeederRecords('soil_problem_treatment_mappings.json');
    createSoilMappingReferences($records);
    $existing = new SoilProblemTreatment;
    $existing->forceFill([
        'soil_problem_id' => SoilProblem::query()->where('slug', $records[0]['soil_problem_slug'])->value('id'),
        'soil_treatment_id' => SoilTreatment::query()->where('slug', $records[0]['soil_treatment_slug'])->value('id'),
        'recommendation_type' => 'alternative', 'allowed_evidence' => ['lab_supported'],
        'verification_status' => 'verified', 'is_active' => true,
    ])->save();
    $snapshot = soilSeederSnapshot();
    $records[array_key_last($records)]['soil_treatment_slug'] = 'missing-treatment';
    writeSoilSeederRecords('soil_problem_treatment_mappings.json', $records);

    expect(fn () => app(SoilProblemTreatmentSeeder::class)->__invoke())
        ->toThrow(UnexpectedValueException::class, 'soil_treatment_slug: unresolved soil treatment reference.');

    expect(soilSeederSnapshot())->toBe($snapshot);
});
