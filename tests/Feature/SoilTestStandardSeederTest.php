<?php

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

test('seeding again changes nothing', function () {
    $rows = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(),
        ['soil_test_standards', 'soil_test_standard_ranges', 'soil_test_standard_regions', 'soil_test_standard_nutrients']);
    $this->seed(SoilTestStandardSeeder::class);
    $once = $rows();
    $this->seed(SoilTestStandardSeeder::class);
    expect($rows())->toBe($once)->and($once[0])->toBe(12);
});

test('no code or test still reads the old standards config files', function () {
    $files = collect(['app', 'config', 'database', 'routes', 'tests'])
        ->flatMap(fn (string $folder) => File::allFiles(base_path($folder)))
        ->reject(fn (SplFileInfo $file): bool => str_ends_with($file->getPathname(), 'SoilTestStandardSeederTest.php')
            || str_contains($file->getPathname(), 'migrations'.DIRECTORY_SEPARATOR.'2026_')
            || str_ends_with($file->getPathname(), 'FertilizerRecommendationMigrationTest.php'));
    $readers = $files->filter(fn (SplFileInfo $file): bool => preg_match("/config(_path)?\\(['\"]soil_test_standards/", $file->getContents()) === 1)
        ->map->getRelativePathname()->values()->all();
    expect($readers)->toBe([]);
});
