<?php

use App\Models\KnowledgeSource;
use App\Models\Region;
use App\Models\SoilTestStandard;
use Database\Seeders\SoilTestStandardSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

uses(LazilyRefreshDatabase::class);

test('the seeder adds the 12 All India standards with only nitrogen and potassium active', function () {
    $this->seed(SoilTestStandardSeeder::class);
    $standards = SoilTestStandard::query()->with('ranges')->orderBy('code')->get()->keyBy('code');
    expect($standards->keys()->all())->toBe(['boron_in', 'copper_in', 'electrical_conductivity_in', 'iron_in', 'manganese_in', 'nitrogen_in',
        'organic_carbon_in', 'phosphorus_olsen_in', 'potassium_in', 'soil_ph_in', 'sulphur_in', 'zinc_in'])
        ->and($standards->where('is_active', true)->keys()->all())->toBe(['nitrogen_in', 'potassium_in'])
        ->and($standards->where('is_verified', true)->keys()->all())->toBe(['nitrogen_in', 'potassium_in'])
        ->and($standards->every(fn (SoilTestStandard $standard): bool => $standard->region_scope === 'all'
            && $standard->knowledge_source_id === null && $standard->review_notes !== null && $standard->ranges->isNotEmpty()))->toBeTrue()
        ->and($standards['nitrogen_in']->nutrientCodes())->toBe(['N'])
        ->and($standards['potassium_in']->nutrientCodes())->toBe(['K2O'])
        ->and($standards['organic_carbon_in']->nutrientCodes())->toBe([])
        ->and($standards['nitrogen_in']->ranges->map->definition()->all())->toBe([
            ['status' => 'low', 'min_value' => '0', 'min_operator' => '>=', 'max_value' => '280', 'max_operator' => '<', 'light' => 'red'],
            ['status' => 'medium', 'min_value' => '280', 'min_operator' => '>=', 'max_value' => '560', 'max_operator' => '<=', 'light' => 'amber'],
            ['status' => 'high', 'min_value' => '560', 'min_operator' => '>', 'max_value' => null, 'max_operator' => null, 'light' => 'green'],
        ])
        ->and($standards['soil_ph_in']->ranges->map->definition()->pluck('light', 'status')->all())->toBe(['extremely_acidic' => 'red',
            'strongly_acidic' => 'red', 'moderately_acidic' => 'amber', 'slightly_acidic' => 'green', 'neutral' => 'green',
            'moderately_alkaline' => 'amber', 'strongly_alkaline' => 'red'])
        ->and($standards['electrical_conductivity_in']->ranges->map->definition()->pluck('light', 'status')->all())->toBe(['non_saline' => 'green',
            'very_slightly_saline' => 'green', 'slightly_saline' => 'amber', 'moderately_saline' => 'red', 'strongly_saline' => 'red']);
});

test('seeding again keeps every admin edit and only creates a missing code', function () {
    $this->seed(SoilTestStandardSeeder::class);
    $nitrogen = SoilTestStandard::query()->where('code', 'nitrogen_in')->firstOrFail();
    $nitrogen->forceFill(['is_verified' => false, 'is_active' => false])->fill(['review_notes' => 'Edited by an expert.',
        'region_scope' => 'specific', 'knowledge_source_id' => KnowledgeSource::factory()->create()->id])->save();
    $nitrogen->regions()->sync([Region::factory()->create()->id]);
    $nitrogen->ranges()->where('status_code', 'low')->update(['max_value' => 250]);
    $nitrogen->ranges()->where('status_code', 'high')->delete();
    $nitrogen->syncNutrientCodes([]);
    SoilTestStandard::query()->where('code', 'zinc_in')->firstOrFail()->delete();
    // The edited standard's own row and its ranges, regions and nutrient links, as stored.
    $stored = fn (): array => [
        (array) DB::table('soil_test_standards')->where('id', $nitrogen->id)->first(),
        ...array_map(fn (string $table): array => DB::table($table)->where('soil_test_standard_id', $nitrogen->id)->get()->map(fn (object $row): array => (array) $row)->all(),
            ['soil_test_standard_ranges', 'soil_test_standard_regions', 'soil_test_standard_nutrients']),
    ];
    $edited = $stored();

    $this->seed(SoilTestStandardSeeder::class);

    $zinc = SoilTestStandard::query()->where('code', 'zinc_in')->with('ranges')->firstOrFail();
    expect($stored())->toBe($edited)
        ->and($edited[1])->toHaveCount(2)->and($edited[2])->toHaveCount(1)->and($edited[3])->toBe([])
        ->and(SoilTestStandard::query()->count())->toBe(12)
        ->and($zinc->only(['parameter_code', 'region_scope', 'is_verified', 'is_active']))
        ->toBe(['parameter_code' => 'zinc', 'region_scope' => 'all', 'is_verified' => false, 'is_active' => false])
        ->and($zinc->ranges)->not->toBeEmpty()->and($zinc->nutrientCodes())->toBe(['Zn']);
});

test('no code, migration or test still reads the old standards config files', function () {
    $files = collect(['app', 'config', 'database', 'routes', 'tests'])
        ->flatMap(fn (string $folder) => File::allFiles(base_path($folder)))
        ->reject(fn (SplFileInfo $file): bool => str_ends_with($file->getPathname(), 'SoilTestStandardSeederTest.php'));
    $readers = $files->filter(fn (SplFileInfo $file): bool => preg_match("/config(_path)?\\(['\"]soil_test_standards/", $file->getContents()) === 1)
        ->map->getRelativePathname()->values()->all();
    expect($readers)->toBe([]);
});
