<?php

use App\Models\AdminUser;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Models\KnowledgeSource;
use App\Models\Region;
use App\Models\SoilTestStandard;
use App\Models\User;
use App\Services\SoilTest\SoilTestClassifier;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilTestFixtures.php';

function standardsAdmin(TestCase $test): AdminUser
{
    $admin = AdminUser::factory()->create();
    app('auth')->forgetGuards();
    $test->withToken($admin->createToken('test', ['admin'])->plainTextToken);

    return $admin;
}

function standardState(string $name): Region
{
    $india = Region::query()->firstWhere('region_type', 'country') ?? Region::factory()->withEnglishName('India')->create();

    return Region::factory()->under($india)->withEnglishName($name)->create();
}

/**
 * A valid nitrogen standard for All India with low, medium and high ranges.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function standardPayload(array $changes = []): array
{
    return [
        'parameter_code' => 'nitrogen',
        'unit_code' => 'kg_ha',
        'reporting_basis' => 'available_n',
        'test_method' => 'alkaline_permanganate',
        'region_scope' => 'all',
        'region_ids' => [],
        'nutrient_codes' => ['N'],
        'review_notes' => 'Reviewed against the manual.',
        'ranges' => [
            ['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '280', 'max_operator' => '<'],
            ['status_code' => 'medium', 'min_value' => '280', 'min_operator' => '>=', 'max_value' => '560', 'max_operator' => '<='],
            ['status_code' => 'high', 'min_value' => '560', 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
        ],
        ...$changes,
    ];
}

/** @param array<string, mixed> $changes */
function createStandard(TestCase $test, array $changes = []): SoilTestStandard
{
    $id = $test->postJson('/api/admin/soil-test-standards', standardPayload($changes))->assertCreated()->json('data.id');

    return SoilTestStandard::query()->findOrFail($id);
}

function approveStandard(TestCase $test, SoilTestStandard $standard): void
{
    $test->postJson("/api/admin/soil-test-standards/{$standard->id}/verify")->assertOk();
    $test->postJson("/api/admin/soil-test-standards/{$standard->id}/activate")->assertOk();
}

test('every endpoint requires an admin token', function (string $method, string $path) {
    $standard = SoilTestStandard::factory()->create();
    $this->json($method, '/api/admin/soil-test-standards'.str_replace('{id}', (string) $standard->id, $path))->assertUnauthorized()
        ->assertExactJson(['status' => false, 'data' => null, 'pagination' => null, 'message' => 'Unauthenticated.']);
})->with([['GET', ''], ['GET', '/options'], ['POST', ''], ['GET', '/{id}'], ['PUT', '/{id}'], ['DELETE', '/{id}'],
    ['POST', '/{id}/verify'], ['POST', '/{id}/unverify'], ['POST', '/{id}/activate'], ['POST', '/{id}/deactivate']]);

test('farmer tokens are unauthenticated and admins without manage-crops are forbidden', function () {
    $this->withToken(User::factory()->create()->createToken('test', ['frontend'])->plainTextToken);
    $this->getJson('/api/admin/soil-test-standards')->assertUnauthorized();
    standardsAdmin($this);
    Gate::define('manage-crops', fn (Authenticatable $user): bool => false);
    $this->getJson('/api/admin/soil-test-standards')->assertForbidden();
    $this->postJson('/api/admin/soil-test-standards', standardPayload())->assertForbidden();
});

test('creating a standard saves its ranges and nutrients, unverified and inactive', function () {
    standardsAdmin($this);
    $source = KnowledgeSource::factory()->create(['title' => 'Soil manual']);
    $response = $this->postJson('/api/admin/soil-test-standards', standardPayload(['knowledge_source_id' => $source->id]))->assertCreated()
        ->assertJsonPath('status', true)->assertJsonPath('pagination', null)
        ->assertJsonPath('message', __('soil_test_standards.created'))
        ->assertJsonPath('data.code', 'nitrogen_in')
        ->assertJsonPath('data.parameter_label', __('soil_test.parameters.nitrogen.label'))
        ->assertJsonPath('data.nutrient_codes', ['N'])
        ->assertJsonPath('data.knowledge_source', ['id' => $source->id, 'title' => 'Soil manual'])
        ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.warnings', [])
        ->assertJsonCount(3, 'data.ranges')
        ->assertJsonPath('data.ranges.0.status_code', 'low')->assertJsonPath('data.ranges.0.light', 'red')
        ->assertJsonPath('data.ranges.1.min_value', '280')->assertJsonPath('data.ranges.1.max_value', '560')
        ->assertJsonPath('data.ranges.2.sort_order', 2);
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
    $this->assertDatabaseHas('soil_test_standard_nutrients', ['soil_test_standard_id' => $response->json('data.id'), 'nutrient_code' => 'N']);
});

test('the code names the parameter, the method when there are several, and the states', function () {
    standardsAdmin($this);
    $rajasthan = standardState('Rajasthan');
    $gujarat = standardState('Gujarat');
    $punjab = standardState('Punjab');
    expect(createStandard($this)->code)->toBe('nitrogen_in')
        ->and(createStandard($this)->code)->toBe('nitrogen_in_2')
        ->and(createStandard($this, ['region_scope' => 'specific', 'region_ids' => [$rajasthan->id]])->code)->toBe('nitrogen_rajasthan')
        ->and(createStandard($this, ['region_scope' => 'specific', 'region_ids' => [$rajasthan->id, $punjab->id, $gujarat->id]])->code)->toBe('nitrogen_gujarat_plus2')
        ->and(createStandard($this, ['parameter_code' => 'phosphorus', 'reporting_basis' => 'available_p', 'test_method' => 'bray_1',
            'nutrient_codes' => ['P2O5']])->code)->toBe('phosphorus_bray_1_in');
});

test('the list filters by parameter, state, status and code, and paginates', function () {
    standardsAdmin($this);
    $rajasthan = standardState('Rajasthan');
    approveStandard($this, createStandard($this));
    createStandard($this, ['region_scope' => 'specific', 'region_ids' => [$rajasthan->id]]);
    createStandard($this, ['parameter_code' => 'phosphorus', 'reporting_basis' => 'available_p', 'test_method' => 'olsen', 'nutrient_codes' => ['P2O5']]);
    $codes = fn (string $query): array => array_column($this->getJson('/api/admin/soil-test-standards'.$query)->assertOk()->json('data'), 'code');
    expect($codes(''))->toBe(['nitrogen_in', 'nitrogen_rajasthan', 'phosphorus_olsen_in'])
        ->and($codes('?parameter_code=phosphorus'))->toBe(['phosphorus_olsen_in'])
        ->and($codes('?region_id='.$rajasthan->id))->toBe(['nitrogen_rajasthan'])
        ->and($codes('?status=active'))->toBe(['nitrogen_in'])
        ->and($codes('?status=unverified'))->toBe(['nitrogen_rajasthan', 'phosphorus_olsen_in'])
        ->and($codes('?search=rajas'))->toBe(['nitrogen_rajasthan'])
        ->and($codes('?search=_'))->toBe(['nitrogen_in', 'nitrogen_rajasthan', 'phosphorus_olsen_in']);
    $this->getJson('/api/admin/soil-test-standards?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('pagination.total', 3)->assertJsonPath('pagination.last_page', 2)->assertJsonPath('pagination.current_page', 2);
    $this->getJson('/api/admin/soil-test-standards?per_page=101&status=retired')->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'status']);
});

test('the options list parameters with their allowed values, statuses, lights, states and nutrients', function () {
    standardsAdmin($this);
    standardState('Rajasthan');
    $response = $this->getJson('/api/admin/soil-test-standards/options')->assertOk()
        ->assertJsonPath('data.lights', ['red', 'amber', 'green', 'grey'])
        ->assertJsonPath('data.region_scopes', ['all', 'specific'])
        ->assertJsonPath('data.states.0.name', 'Rajasthan');
    $parameters = array_column($response->json('data.parameters'), null, 'code');
    expect($parameters['phosphorus']['methods'])->toBe(['olsen', 'bray_1'])
        ->and($parameters['soil_ph']['nutrient_code'])->toBeNull()
        ->and(array_column($response->json('data.statuses'), 'light', 'code'))->toMatchArray(['low' => 'red', 'adequate' => 'green', 'neutral' => 'green', 'moderately_alkaline' => 'amber', 'strongly_saline' => 'red'])
        ->and(array_column($response->json('data.nutrients'), 'code'))->toContain('N', 'P2O5', 'K2O');
});

test('a saved standard is shown by id and an unknown id is not found', function () {
    standardsAdmin($this);
    $standard = createStandard($this);
    $this->getJson("/api/admin/soil-test-standards/{$standard->id}")->assertOk()->assertJsonPath('data.code', 'nitrogen_in')
        ->assertJsonMissingPath('data.warnings');
    $this->getJson('/api/admin/soil-test-standards/999999')->assertNotFound();
});

test('the request rejects values the parameter does not allow', function (array $changes, string $field) {
    standardsAdmin($this);
    $this->postJson('/api/admin/soil-test-standards', standardPayload($changes))->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('soil_test_standards', 0);
})->with([
    'unknown parameter' => [['parameter_code' => 'calcium'], 'parameter_code'],
    'unit of another parameter' => [['unit_code' => 'ds_m'], 'unit_code'],
    'basis of another parameter' => [['reporting_basis' => 'available_p'], 'reporting_basis'],
    'method of another parameter' => [['test_method' => 'olsen'], 'test_method'],
    'status of another parameter' => [['ranges' => [['status_code' => 'adequate', 'min_value' => '1', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null]]], 'ranges.0.status_code'],
    'repeated status' => [['ranges' => [
        ['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '1', 'max_operator' => '<'],
        ['status_code' => 'low', 'min_value' => '2', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]], 'ranges.1.status_code'],
    'states for All India' => [['region_ids' => [1]], 'region_ids'],
    'no state for a specific standard' => [['region_scope' => 'specific'], 'region_ids'],
    'unknown nutrient' => [['nutrient_codes' => ['OC']], 'nutrient_codes.0'],
    'no ranges' => [['ranges' => []], 'ranges'],
    'value without operator' => [['ranges' => [['status_code' => 'low', 'min_value' => '1', 'min_operator' => null, 'max_value' => null, 'max_operator' => null]]], 'ranges.0.min_operator'],
    'operator without value' => [['ranges' => [['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => null, 'max_operator' => '<']]], 'ranges.0.max_value'],
    'wrong operator side' => [['ranges' => [['status_code' => 'low', 'min_value' => '1', 'min_operator' => '<', 'max_value' => null, 'max_operator' => null]]], 'ranges.0.min_operator'],
    'five decimals' => [['ranges' => [['status_code' => 'low', 'min_value' => '1.12345', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null]]], 'ranges.0.min_value'],
    'negative value' => [['ranges' => [['status_code' => 'low', 'min_value' => '-1', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null]]], 'ranges.0.min_value'],
    'unknown light' => [['ranges' => [['status_code' => 'low', 'min_value' => '1', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null, 'light_override' => 'gray']]], 'ranges.0.light_override'],
    'no bound' => [['ranges' => [['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => null, 'max_operator' => null]]], 'ranges.0.min_value'],
    'minimum above maximum' => [['ranges' => [['status_code' => 'low', 'min_value' => '5', 'min_operator' => '>=', 'max_value' => '4', 'max_operator' => '<=']]], 'ranges.0.max_value'],
    'equal bounds not both inclusive' => [['ranges' => [['status_code' => 'low', 'min_value' => '5', 'min_operator' => '>=', 'max_value' => '5', 'max_operator' => '<']]], 'ranges.0.max_value'],
    'overlap' => [['ranges' => [
        ['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '280', 'max_operator' => '<='],
        ['status_code' => 'medium', 'min_value' => '280', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]], 'ranges.1.min_value'],
    'unexpected field' => [['is_active' => true], 'is_active'],
    'unexpected range field' => [['ranges' => [['status_code' => 'low', 'min_value' => '1', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null, 'light' => 'red']]], 'ranges.0'],
]);

test('only states can be chosen and a soil property takes no nutrients', function () {
    standardsAdmin($this);
    $state = standardState('Rajasthan');
    $district = Region::factory()->under($state)->withEnglishName('Jaipur')->create();
    $this->postJson('/api/admin/soil-test-standards', standardPayload(['region_scope' => 'specific', 'region_ids' => [$district->id]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['region_ids.0' => __('soil_test_standards.validation.state_required')]);
    $this->postJson('/api/admin/soil-test-standards', standardPayload(['parameter_code' => 'soil_ph', 'unit_code' => 'unitless',
        'reporting_basis' => 'water_suspension', 'test_method' => 'ph_water_1_2', 'nutrient_codes' => ['N'],
        'ranges' => [['status_code' => 'neutral', 'min_value' => '6.5', 'min_operator' => '>=', 'max_value' => '7.5', 'max_operator' => '<=']]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['nutrient_codes' => __('soil_test_standards.validation.nutrients_not_allowed')]);
});

test('organic carbon and EC take no nutrients either, and are saved without one', function (array $property) {
    standardsAdmin($this);
    $this->postJson('/api/admin/soil-test-standards', standardPayload([...$property, 'nutrient_codes' => ['N']]))
        ->assertUnprocessable()->assertJsonValidationErrors(['nutrient_codes' => __('soil_test_standards.validation.nutrients_not_allowed')]);
    $this->postJson('/api/admin/soil-test-standards', standardPayload([...$property, 'nutrient_codes' => []]))->assertCreated()->assertJsonPath('data.nutrient_codes', []);
})->with([
    'organic carbon' => [['parameter_code' => 'organic_carbon', 'unit_code' => 'percent', 'reporting_basis' => 'organic_carbon', 'test_method' => 'walkley_black',
        'ranges' => [['status_code' => 'low', 'min_value' => '0', 'min_operator' => '>=', 'max_value' => '0.5', 'max_operator' => '<']]]],
    'EC' => [['parameter_code' => 'electrical_conductivity', 'unit_code' => 'ds_m', 'reporting_basis' => 'water_extract_25c', 'test_method' => 'ec_saturated_paste',
        'ranges' => [['status_code' => 'non_saline', 'min_value' => '0', 'min_operator' => '>=', 'max_value' => '2', 'max_operator' => '<']]]],
]);

test('a gap and a nutrient of another parameter are saved with warnings', function () {
    standardsAdmin($this);
    $this->postJson('/api/admin/soil-test-standards', standardPayload(['nutrient_codes' => ['N', 'K2O'], 'ranges' => [
        ['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '280', 'max_operator' => '<'],
        ['status_code' => 'medium', 'min_value' => '300', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]]))->assertCreated()->assertJsonPath('data.warnings', [
        __('soil_test_standards.warnings.gap', ['from' => '280', 'to' => '300']),
        __('soil_test_standards.warnings.nutrient_mismatch', ['code' => 'K2O', 'expected' => 'N']),
    ]);
});

test('the parameter cannot change on update', function () {
    standardsAdmin($this);
    $standard = createStandard($this);
    $this->putJson("/api/admin/soil-test-standards/{$standard->id}", standardPayload(['parameter_code' => 'phosphorus']))
        ->assertUnprocessable()->assertJsonValidationErrors('parameter_code');
    $payload = standardPayload();
    unset($payload['parameter_code']);
    $this->putJson("/api/admin/soil-test-standards/{$standard->id}", $payload)->assertOk()->assertJsonPath('data.parameter_code', 'nitrogen');
});

test('a scientific change makes an approved standard unverified and inactive, a note change does not', function (array $changes, bool $resets) {
    standardsAdmin($this);
    $standard = createStandard($this);
    approveStandard($this, $standard);
    $this->putJson("/api/admin/soil-test-standards/{$standard->id}", standardPayload($changes))->assertOk()
        ->assertJsonPath('data.code', 'nitrogen_in')
        ->assertJsonPath('data.is_verified', ! $resets)->assertJsonPath('data.is_active', ! $resets);
})->with([
    'notes' => [['review_notes' => 'Checked again.'], false],
    'knowledge source' => [fn (): array => ['knowledge_source_id' => KnowledgeSource::factory()->create()->id], false],
    'same values' => [[], false],
    'unit' => [['unit_code' => 'mg_kg'], true],
    'nutrients' => [['nutrient_codes' => []], true],
    'states' => [fn (): array => ['region_scope' => 'specific', 'region_ids' => [standardState('Rajasthan')->id]], true],
    'range value' => [['ranges' => [['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '250', 'max_operator' => '<']]], true],
    'light override' => [['ranges' => [['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '280', 'max_operator' => '<', 'light_override' => 'grey'],
        ['status_code' => 'medium', 'min_value' => '280', 'min_operator' => '>=', 'max_value' => '560', 'max_operator' => '<='],
        ['status_code' => 'high', 'min_value' => '560', 'min_operator' => '>', 'max_value' => null, 'max_operator' => null]]], true],
]);

test('verifying needs a method and activating needs verification', function () {
    standardsAdmin($this);
    $standard = createStandard($this, ['test_method' => null]);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/verify")->assertUnprocessable()->assertJsonValidationErrors('test_method');
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/activate")->assertUnprocessable()
        ->assertJsonValidationErrors(['is_active' => __('soil_test_standards.validation.verification_required')]);
    $standard = createStandard($this);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/verify")->assertOk()->assertJsonPath('data.is_verified', true)
        ->assertJsonPath('message', __('soil_test_standards.verified'));
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/activate")->assertOk();
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/unverify")->assertOk()
        ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false);
});

test('only one standard may be active for the same parameter, method and region', function () {
    standardsAdmin($this);
    $rajasthan = standardState('Rajasthan');
    $punjab = standardState('Punjab');
    approveStandard($this, createStandard($this));
    $second = createStandard($this);
    $this->postJson("/api/admin/soil-test-standards/{$second->id}/verify")->assertOk();
    $this->postJson("/api/admin/soil-test-standards/{$second->id}/activate")->assertUnprocessable()
        ->assertJsonValidationErrors(['is_active' => __('soil_test_standards.validation.active_conflict', ['code' => 'nitrogen_in'])]);
    approveStandard($this, createStandard($this, ['region_scope' => 'specific', 'region_ids' => [$rajasthan->id]]));
    $shared = createStandard($this, ['region_scope' => 'specific', 'region_ids' => [$punjab->id, $rajasthan->id]]);
    $this->getJson("/api/admin/soil-test-standards/{$shared->id}")->assertOk();
    $this->putJson("/api/admin/soil-test-standards/{$shared->id}", standardPayload(['region_scope' => 'specific', 'region_ids' => [$punjab->id, $rajasthan->id]]))
        ->assertOk()->assertJsonPath('data.warnings', [__('soil_test_standards.warnings.active_scope', ['code' => 'nitrogen_rajasthan'])]);
    $this->postJson("/api/admin/soil-test-standards/{$shared->id}/verify")->assertOk();
    $this->postJson("/api/admin/soil-test-standards/{$shared->id}/activate")->assertUnprocessable()->assertJsonValidationErrors('is_active');
    $other = createStandard($this, ['region_scope' => 'specific', 'region_ids' => [$punjab->id]]);
    approveStandard($this, $other);
});

test('an approved standard is used by the classifier right after it is activated', function () {
    standardsAdmin($this);
    $standard = createStandard($this);
    $result = ['parameter_code' => 'nitrogen', 'reported_value' => '300', 'numeric_value' => '300', 'qualifier' => 'eq',
        'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'alkaline_permanganate'];
    expect(SoilTestClassifier::classify($result))->toMatchArray(['state' => 'unclassified', 'reason' => 'not_verified']);
    approveStandard($this, $standard);
    expect(SoilTestClassifier::classify($result))->toMatchArray(['state' => 'classified', 'status' => 'medium', 'standard_code' => 'nitrogen_in']);
});

test('a standard is deleted only when inactive and not named by a recommendation', function () {
    standardsAdmin($this);
    $standard = createStandard($this);
    approveStandard($this, $standard);
    $this->deleteJson("/api/admin/soil-test-standards/{$standard->id}")->assertUnprocessable()
        ->assertJsonValidationErrors(['is_active' => __('soil_test_standards.validation.delete_active')]);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/deactivate")->assertOk();
    FertilizerRecommendationNutrient::factory()->for(FertilizerRecommendation::factory())
        ->create(['nutrient_code' => 'N', 'soil_status' => 'low', 'soil_test_standard_code' => 'nitrogen_in']);
    $this->deleteJson("/api/admin/soil-test-standards/{$standard->id}")->assertUnprocessable()
        ->assertJsonValidationErrors(['code' => __('soil_test_standards.validation.delete_referenced')]);
    $unused = createStandard($this);
    $this->deleteJson("/api/admin/soil-test-standards/{$unused->id}")->assertOk()
        ->assertExactJson(['status' => true, 'data' => ['impact' => ['recommendations' => 0, 'active_recommendations' => 0, 'items' => [], 'levels_in_use' => []]],
            'pagination' => null, 'message' => __('soil_test_standards.deleted')]);
    $this->assertDatabaseMissing('soil_test_standards', ['id' => $unused->id]);
    $this->assertDatabaseMissing('soil_test_standard_ranges', ['soil_test_standard_id' => $unused->id]);
    $this->assertDatabaseMissing('soil_test_standard_nutrients', ['soil_test_standard_id' => $unused->id]);
});

/**
 * A recommendation with a soil-test row on each given level of a standard.
 *
 * @param  list<string>  $levels
 */
function standardRecommendation(string $standardCode, array $levels, bool $active = false, string $nutrientCode = 'N'): FertilizerRecommendation
{
    $recommendation = ($active ? FertilizerRecommendation::factory()->active() : FertilizerRecommendation::factory())->create();
    foreach ($levels as $level) {
        FertilizerRecommendationNutrient::factory()->for($recommendation)
            ->create(['nutrient_code' => $nutrientCode, 'soil_status' => $level, 'soil_test_standard_code' => $standardCode]);
    }

    return $recommendation;
}

test('the impact counts the recommendations whose soil-test rows use the standard, lists at most 20 and the levels they use', function () {
    standardsAdmin($this);
    $standard = createStandard($this);
    $first = standardRecommendation('nitrogen_in', ['medium', 'low'], active: true);
    standardRecommendation('nitrogen_in', ['high'], active: true);
    foreach (range(1, 20) as $ignored) {
        standardRecommendation('nitrogen_in', ['low']);
    }
    // Not counted: a General row only, and a row of another standard.
    FertilizerRecommendationNutrient::factory()->create();
    standardRecommendation('nitrogen_rajasthan', ['low'], active: true);

    $impact = $this->getJson("/api/admin/soil-test-standards/{$standard->id}/impact")->assertOk()
        ->assertJsonPath('message', __('soil_test_standards.impact'))->assertJsonPath('pagination', null)->json('data');
    expect($impact)->toMatchArray(['recommendations' => 22, 'active_recommendations' => 2, 'levels_in_use' => ['low', 'medium', 'high']])
        ->and($impact['items'])->toHaveCount(20)
        ->and($impact['items'][0])->toBe(['id' => $first->id, 'crop' => $first->crop->load('translations')->translatedName(), 'nutrients' => ['N'], 'is_active' => true])
        ->and($impact['items'][2]['is_active'])->toBeFalse();
});

test('an update that removes levels recommendations use is saved with a warning and the impact', function () {
    standardsAdmin($this);
    $standard = createStandard($this);
    standardRecommendation('nitrogen_in', ['low', 'medium']);
    standardRecommendation('nitrogen_in', ['medium']);
    standardRecommendation('nitrogen_in', ['high']);
    $payload = standardPayload(['ranges' => [
        ['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '280', 'max_operator' => '<'],
        ['status_code' => 'medium', 'min_value' => '280', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]]);
    $this->putJson("/api/admin/soil-test-standards/{$standard->id}", standardPayload())->assertOk()
        ->assertJsonPath('data.warnings', [])->assertJsonPath('data.impact.recommendations', 3);
    $this->putJson("/api/admin/soil-test-standards/{$standard->id}", $payload)->assertOk()
        ->assertJsonPath('data.warnings', ['Levels removed that recommendations still use: high (1 recommendation). Their rows will show as stale.'])
        ->assertJsonPath('data.impact.levels_in_use', ['low', 'medium', 'high']);
    // A level removed by an earlier update (high) is not named again.
    $payload['ranges'] = [['status_code' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => '280', 'max_operator' => '<']];
    $this->putJson("/api/admin/soil-test-standards/{$standard->id}", $payload)->assertOk()
        ->assertJsonPath('data.warnings', ['Levels removed that recommendations still use: medium (2 recommendations). Their rows will show as stale.']);
    $this->assertDatabaseCount('fertilizer_recommendation_nutrients', 4);
});

test('unverify and deactivate include the impact; delete of a standard in use is still refused', function () {
    standardsAdmin($this);
    $standard = createStandard($this);
    approveStandard($this, $standard);
    standardRecommendation('nitrogen_in', ['low'], active: true);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/deactivate")->assertOk()
        ->assertJsonPath('data.impact', ['recommendations' => 1, 'active_recommendations' => 1,
            'items' => [['id' => FertilizerRecommendation::query()->sole()->id, 'crop' => FertilizerRecommendation::query()->sole()->crop->load('translations')->translatedName(),
                'nutrients' => ['N'], 'is_active' => true]], 'levels_in_use' => ['low']]);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/unverify")->assertOk()->assertJsonPath('data.impact.recommendations', 1);
    $this->postJson("/api/admin/soil-test-standards/{$standard->id}/verify")->assertOk()->assertJsonMissingPath('data.impact');
    $this->deleteJson("/api/admin/soil-test-standards/{$standard->id}")->assertUnprocessable()
        ->assertJsonValidationErrors(['code' => __('soil_test_standards.validation.delete_referenced')]);
    $this->assertDatabaseHas('soil_test_standards', ['id' => $standard->id]);
});
