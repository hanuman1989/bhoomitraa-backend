<?php

use App\Models\AdminUser;
use App\Models\Region;
use App\Models\SoilTestStandard;
use App\Models\User;
use Database\Seeders\SoilTestStandardSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Tests\TestCase;

require_once __DIR__.'/../SoilTestFixtures.php';

uses(LazilyRefreshDatabase::class);

const SOIL_TEST_OPTIONS_URL = '/api/account/soil-test/options';

function optionsFarmer(TestCase $test): void
{
    $test->withToken(User::factory()->create()->createToken('test', ['frontend'])->plainTextToken);
}

/** The parameters of the options endpoint by code, read as a new request. */
function soilTestOptions(TestCase $test, string $query = '', array $headers = []): Collection
{
    Once::flush();

    return collect($test->getJson(SOIL_TEST_OPTIONS_URL.$query, $headers)->assertOk()->json('data.parameters'))->keyBy('code');
}

function phosphorusStandard(array $attributes = [], bool $approved = false, ?Region $state = null): SoilTestStandard
{
    $standard = SoilTestStandard::factory()->create(['parameter_code' => 'phosphorus', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_p',
        'test_method' => 'olsen', 'region_scope' => $state === null ? 'all' : 'specific', 'is_verified' => $approved, 'is_active' => $approved, ...$attributes]);
    if ($state !== null) {
        $standard->regions()->attach($state);
    }

    return $standard;
}

function optionsState(string $name = 'Rajasthan'): Region
{
    return Region::factory()->under(Region::factory()->create())->withEnglishName($name)->create();
}

test('the options list the 12 parameters with labels, units, bases and methods in the standard envelope', function () {
    $this->seed(SoilTestStandardSeeder::class);
    optionsFarmer($this);

    $response = $this->getJson(SOIL_TEST_OPTIONS_URL)->assertOk()->assertJsonPath('status', true)->assertJsonPath('pagination', null)
        ->assertJsonPath('message', 'Soil test options retrieved successfully.');
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message'])
        ->and(array_keys($response->json('data')))->toBe(['parameters']);

    $parameters = collect($response->json('data.parameters'))->keyBy('code');
    expect($parameters->keys()->all())->toBe(['soil_ph', 'electrical_conductivity', 'organic_carbon', 'nitrogen', 'phosphorus', 'potassium',
        'sulphur', 'zinc', 'iron', 'copper', 'manganese', 'boron']);
    expect($parameters->where('group', 'primary')->count())->toBe(6);
    // pH is unitless: no unit choice.
    expect($parameters['soil_ph'])->toMatchArray(['label' => 'Soil pH', 'other_label' => 'मिट्टी का पीएच', 'short_label' => 'pH',
        'icon' => 'FlaskConicalIcon', 'symbol' => null, 'unitless' => true, 'units' => [], 'default_unit' => null, 'max' => 14]);
    expect($parameters['electrical_conductivity']['units'])->toBe([['code' => 'ds_m', 'label' => 'dS/m', 'has_standard' => true],
        ['code' => 'ms_cm', 'label' => 'mS/cm', 'has_standard' => false], ['code' => 'us_cm', 'label' => 'µS/cm', 'has_standard' => false]]);
    expect(array_column($parameters['organic_carbon']['units'], 'code'))->toBe(['percent', 'g_kg']);
    expect($parameters['potassium'])->toMatchArray(['label' => 'Potassium (K)', 'other_label' => 'पोटैशियम', 'symbol' => 'K', 'default_unit' => 'kg_ha',
        'basis_options' => [['code' => 'available_k', 'label' => 'Available K', 'has_standard' => true],
            ['code' => 'k', 'label' => 'K (elemental)', 'has_standard' => false], ['code' => 'k2o', 'label' => 'K₂O', 'has_standard' => false]],
        'method_options' => [['code' => 'neutral_ammonium_acetate', 'label' => 'Neutral ammonium acetate', 'has_standard' => true]]]);
    expect($parameters['nitrogen'])->toMatchArray(['basis_options' => [['code' => 'available_n', 'label' => 'Available N', 'has_standard' => true]],
        'method_options' => [['code' => 'alkaline_permanganate', 'label' => 'Alkaline permanganate', 'has_standard' => true]]]);
    expect($parameters['phosphorus']['other_label'])->toBe('फास्फोरस');
    // Zinc's standard is not approved yet: its unit is still the default and its method is offered.
    expect($parameters['zinc'])->toMatchArray(['group' => 'more', 'default_unit' => 'mg_kg',
        'basis_options' => [['code' => 'extractable_zn', 'label' => 'Extractable Zn', 'has_standard' => true]],
        'method_options' => [['code' => 'dtpa', 'label' => 'DTPA', 'has_standard' => true]]]);
    foreach ($parameters as $parameter) {
        expect($parameter)->not->toHaveKeys(['default_basis'])->not->toHaveKeys(['default_method']);
    }

    expect(soilTestOptions($this, headers: ['X-Locale' => 'hi'])['soil_ph'])->toMatchArray(['label' => 'मिट्टी का पीएच', 'other_label' => 'Soil pH']);
});

test('the method choices are every standard\'s method of the parameter, verified or not, active or not, each once', function () {
    phosphorusStandard();
    phosphorusStandard(['is_verified' => true]);
    phosphorusStandard(['test_method' => 'bray_1'], approved: true);
    optionsFarmer($this);

    $parameters = soilTestOptions($this);

    // The approved standard's method comes first.
    expect(array_column($parameters['phosphorus']['method_options'], 'code'))->toBe(['bray_1', 'olsen'])
        ->and($parameters['phosphorus']['method_options'][1]['label'])->toBe('Olsen (sodium bicarbonate)')
        ->and($parameters['soil_ph']['method_options'])->toBe([]);
});

test('an approved standard of the state wins over All India, only for that state', function () {
    $state = optionsState();
    phosphorusStandard(approved: true);
    phosphorusStandard(['unit_code' => 'ppm', 'reporting_basis' => 'p2o5', 'test_method' => 'bray_1'], approved: true, state: $state);
    optionsFarmer($this);

    $ofState = soilTestOptions($this, '?state_id='.$state->id)['phosphorus'];
    expect($ofState['default_unit'])->toBe('ppm')
        ->and(array_column($ofState['units'], 'has_standard', 'code'))->toBe(['ppm' => true, 'kg_ha' => true, 'mg_kg' => false])
        ->and(array_column($ofState['basis_options'], 'has_standard', 'code'))->toBe(['p2o5' => true, 'available_p' => true, 'p' => false])
        ->and(array_column($ofState['method_options'], 'has_standard', 'code'))->toBe(['bray_1' => true, 'olsen' => true]);

    foreach (['', '?state_id=', '?state_id='.optionsState('Gujarat')->id] as $query) {
        $allIndia = soilTestOptions($this, $query)['phosphorus'];
        expect($allIndia['default_unit'])->toBe('kg_ha')
            ->and(array_column($allIndia['units'], 'code'))->toBe(['kg_ha', 'ppm', 'mg_kg'])
            ->and(array_column($allIndia['basis_options'], 'code'))->toBe(['available_p', 'p2o5', 'p'])
            ->and(array_column($allIndia['method_options'], 'code'))->toBe(['olsen', 'bray_1']);
    }
});

test('the approved All India standard sets the default before an older pending one, and the lowest id wins a tie', function () {
    phosphorusStandard(['unit_code' => 'mg_kg']);
    phosphorusStandard(['unit_code' => 'ppm'], approved: true);
    phosphorusStandard(['unit_code' => 'kg_ha', 'test_method' => 'bray_1'], approved: true);
    optionsFarmer($this);

    expect(soilTestOptions($this)['phosphorus']['default_unit'])->toBe('ppm');
});

test('a pending All India standard still sets the default', function (array $flags) {
    phosphorusStandard(['unit_code' => 'ppm', ...$flags]);
    optionsFarmer($this);

    expect(soilTestOptions($this)['phosphorus']['default_unit'])->toBe('ppm');
})->with(['unverified' => [[]], 'verified but inactive' => [['is_verified' => true]]]);

test('a state standard that is not approved never sets the default', function (bool $verified) {
    $state = optionsState();
    phosphorusStandard(['unit_code' => 'ppm', 'is_verified' => $verified], state: $state);
    optionsFarmer($this);

    // Alone it only marks and lifts its unit; the default stays the first config unit.
    $alone = soilTestOptions($this, '?state_id='.$state->id)['phosphorus'];
    expect($alone['default_unit'])->toBe('kg_ha')
        ->and(array_column($alone['units'], 'has_standard', 'code'))->toBe(['ppm' => true, 'kg_ha' => false, 'mg_kg' => false]);

    phosphorusStandard(['unit_code' => 'mg_kg'], approved: true);
    expect(soilTestOptions($this, '?state_id='.$state->id)['phosphorus']['default_unit'])->toBe('mg_kg');
})->with(['unverified' => [false], 'verified but inactive' => [true]]);

test('without standards the options keep the config order and the first config unit', function () {
    optionsFarmer($this);

    foreach (soilTestOptions($this) as $code => $parameter) {
        $config = config("soil_test.parameters.$code");
        $units = $config['units'] === ['unitless'] ? [] : $config['units'];
        expect(array_column($parameter['units'], 'code'))->toBe($units)
            ->and($parameter['default_unit'])->toBe($units[0] ?? null)
            ->and(array_column($parameter['basis_options'], 'code'))->toBe([...($config['lab_bases'] ?? []), ...$config['standard_bases']])
            ->and($parameter['method_options'])->toBe([])
            ->and(array_filter([...array_column($parameter['units'], 'has_standard'), ...array_column($parameter['basis_options'], 'has_standard')]))->toBe([]);
    }
});

test('standards never add or remove a unit or basis, even one outside the config', function () {
    $this->seed(SoilTestStandardSeeder::class);
    phosphorusStandard(['unit_code' => 'meq_100g', 'reporting_basis' => 'available_k'], approved: true);
    optionsFarmer($this);

    $parameters = soilTestOptions($this);
    foreach ($parameters as $code => $parameter) {
        $config = config("soil_test.parameters.$code");
        expect(array_column($parameter['units'], 'code'))->toEqualCanonicalizing($config['units'] === ['unitless'] ? [] : $config['units'])
            ->and(array_column($parameter['basis_options'], 'code'))->toEqualCanonicalizing([...($config['lab_bases'] ?? []), ...$config['standard_bases']])
            ->and(array_column($parameter['method_options'], 'code'))
            ->toEqualCanonicalizing(SoilTestStandard::query()->where('parameter_code', $code)->distinct()->pluck('test_method')->all());
    }
    expect($parameters['phosphorus']['default_unit'])->toBe('kg_ha');
});

test('state_id must be an existing state', function () {
    $state = optionsState();
    $district = Region::factory()->under($state)->withEnglishName('Jaipur')->create();
    optionsFarmer($this);

    foreach ([$district->id, $state->parent_id, 999999, 'abc'] as $stateId) {
        $this->getJson(SOIL_TEST_OPTIONS_URL.'?state_id='.$stateId)->assertUnprocessable()->assertJsonValidationErrors('state_id');
    }
    $this->getJson(SOIL_TEST_OPTIONS_URL.'?state_id=')->assertOk();
    $this->getJson(SOIL_TEST_OPTIONS_URL.'?state_id='.$state->id)->assertOk();
});

test('guests and admin tokens are unauthenticated', function () {
    $this->getJson(SOIL_TEST_OPTIONS_URL)->assertUnauthorized();
    $this->withToken(AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken)
        ->getJson(SOIL_TEST_OPTIONS_URL)->assertUnauthorized();
});

test('the standards, their ranges and their states are each read once for all 12 parameters', function () {
    $this->seed(SoilTestStandardSeeder::class);
    $state = optionsState();
    phosphorusStandard(approved: true, state: $state);
    phosphorusStandard(['test_method' => 'bray_1'], approved: true, state: optionsState('Gujarat'));
    optionsFarmer($this);
    Once::flush();

    DB::enableQueryLog();
    $this->getJson(SOIL_TEST_OPTIONS_URL.'?state_id='.$state->id)->assertOk();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect(array_filter($queries, fn (string $query): bool => str_contains($query, 'from "soil_test_standards"')))->toHaveCount(1)
        ->and(array_filter($queries, fn (string $query): bool => str_contains($query, 'from "soil_test_standard_ranges"')))->toHaveCount(1)
        ->and(array_filter($queries, fn (string $query): bool => str_contains($query, 'inner join "soil_test_standard_regions"')))->toHaveCount(1);
});

test('a config unit and basis without a standard are still saved', function () {
    $this->travelTo('2026-11-24 06:00:00');
    $this->seed(SoilTestStandardSeeder::class);
    $setup = soilTestSetup($this);

    $saved = soilTestCreate($this, $setup['url'], ['results' => ['zinc' => ['reported_value' => '0.5', 'unit_code' => 'ppm'],
        'phosphorus' => ['reported_value' => '12', 'unit_code' => 'ppm', 'reporting_basis' => 'p2o5']]])->assertCreated();

    expect($saved->json('data.soil_test'))->not->toHaveKey('parameters');
    $this->assertDatabaseHas('soil_test_results', ['parameter_code' => 'zinc', 'unit_code' => 'ppm']);
    $this->assertDatabaseHas('soil_test_results', ['parameter_code' => 'phosphorus', 'unit_code' => 'ppm', 'reporting_basis' => 'p2o5']);
});
