<?php

use App\Models\AdminUser;
use App\Models\Crop;
use App\Models\CropVariety;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Models\KnowledgeSource;
use App\Models\Region;
use App\Models\Season;
use App\Models\SoilTestStandard;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(LazilyRefreshDatabase::class);

/** Quantities here are test data only; not agricultural recommendations. */
const RECOMMENDATIONS_URL = '/api/admin/fertilizer-recommendations';

function recommendationAdmin(TestCase $test): void
{
    app('auth')->forgetGuards();
    $test->withToken(AdminUser::factory()->create(['is_super_user' => false])->createToken('test', ['admin'])->plainTextToken);
}

/**
 * An approved All India standard with low (< 280), medium (280–560) and high (> 560).
 *
 * @param  list<string>  $nutrientCodes
 * @param  array<string, mixed>  $attributes
 */
function recommendationStandard(array $nutrientCodes = ['N'], array $attributes = []): SoilTestStandard
{
    $standard = SoilTestStandard::factory()->approved()->create($attributes);
    $standard->ranges()->createMany([
        ['status_code' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<', 'sort_order' => 0],
        ['status_code' => 'medium', 'min_value' => 280, 'min_operator' => '>=', 'max_value' => 560, 'max_operator' => '<=', 'sort_order' => 1],
        ['status_code' => 'high', 'min_value' => 560, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null, 'sort_order' => 2],
    ]);
    $standard->syncNutrientCodes($nutrientCodes);

    return $standard;
}

function recommendationState(string $name, bool $isActive = true): Region
{
    $india = Region::query()->firstWhere('region_type', 'country') ?? Region::factory()->withEnglishName('India')->create();

    return Region::factory()->under($india)->withEnglishName($name)->create(['is_active' => $isActive]);
}

/**
 * @param  array<string, mixed>  $levels
 * @return array<string, mixed>
 */
function recommendedNutrient(string $code = 'N', string|int|float|null $general = 100, array $levels = []): array
{
    return ['nutrient_code' => $code, 'unit_code' => 'kg', 'area_unit_code' => 'ha', 'general_quantity' => $general, 'levels' => $levels];
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function recommendationPayload(Crop $crop, array $changes = []): array
{
    return ['crop_id' => $crop->id, 'variety_scope' => 'all', 'season_scope' => 'all', 'region_scope' => 'all',
        'nutrients' => [recommendedNutrient()], ...$changes];
}

/** @param array<string, mixed> $changes */
function createRecommendation(TestCase $test, Crop $crop, array $changes = []): FertilizerRecommendation
{
    $id = $test->postJson(RECOMMENDATIONS_URL, recommendationPayload($crop, $changes))->assertCreated()->json('data.id');

    return FertilizerRecommendation::query()->findOrFail($id);
}

function recommendationAction(TestCase $test, FertilizerRecommendation $recommendation, string $action): TestResponse
{
    return $test->postJson(RECOMMENDATIONS_URL."/{$recommendation->id}/$action");
}

function activateRecommendation(TestCase $test, FertilizerRecommendation $recommendation): void
{
    recommendationAction($test, $recommendation, 'verify')->assertOk();
    recommendationAction($test, $recommendation, 'activate')->assertOk();
}

/** @return array<string, mixed> the options entry of one nutrient */
function nutrientOption(TestCase $test, string $code): array
{
    return collect($test->getJson(RECOMMENDATIONS_URL.'/options')->assertOk()->json('data.nutrients'))->firstWhere('code', $code);
}

describe('authorization', function () {
    test('every endpoint refuses guests and farmers', function (string $method, string $path) {
        $url = RECOMMENDATIONS_URL.str_replace('{id}', (string) FertilizerRecommendation::factory()->create()->id, $path);
        $this->json($method, $url)->assertUnauthorized()
            ->assertExactJson(['status' => false, 'data' => null, 'pagination' => null, 'message' => 'Unauthenticated.']);
        $this->withToken(User::factory()->create()->createToken('test', ['frontend'])->plainTextToken);
        $this->json($method, $url)->assertUnauthorized();
    })->with([['GET', ''], ['GET', '/options'], ['POST', ''], ['GET', '/{id}'], ['PUT', '/{id}'], ['DELETE', '/{id}'],
        ['POST', '/{id}/verify'], ['POST', '/{id}/unverify'], ['POST', '/{id}/activate'], ['POST', '/{id}/deactivate'], ['POST', '/{id}/duplicate']]);

    test('an admin without manage-crops is forbidden', function () {
        recommendationAdmin($this);
        $recommendation = FertilizerRecommendation::factory()->create();
        Gate::define('manage-crops', fn (Authenticatable $user): bool => false);
        $this->getJson(RECOMMENDATIONS_URL)->assertForbidden();
        $this->postJson(RECOMMENDATIONS_URL, [])->assertForbidden();
        recommendationAction($this, $recommendation, 'verify')->assertForbidden();
    });
});

describe('options', function () {
    beforeEach(fn () => recommendationAdmin($this));

    test('a nutrient with an active verified standard shows its levels in range order', function () {
        recommendationStandard(attributes: ['code' => 'nitrogen_in']);
        expect(nutrientOption($this, 'N'))->toBe([
            'code' => 'N', 'label' => 'Nitrogen (N)', 'group' => 'primary', 'group_label' => 'Primary Nutrients',
            'soil_test' => [
                'available' => true,
                'standard' => ['code' => 'nitrogen_in', 'parameter_label' => 'Nitrogen (N)', 'method_label' => 'Alkaline permanganate', 'unit_label' => 'kg/ha'],
                'levels' => [
                    ['status_code' => 'low', 'label' => 'Low', 'light' => 'red', 'range_label' => '< 280'],
                    ['status_code' => 'medium', 'label' => 'Medium', 'light' => 'amber', 'range_label' => '280–560'],
                    ['status_code' => 'high', 'label' => 'High', 'light' => 'green', 'range_label' => '> 560'],
                ],
                'reason' => null,
            ],
        ]);
    });

    test('range labels keep inclusive bounds and decimals, and a light override wins', function () {
        $standard = recommendationStandard();
        $standard->ranges()->where('status_code', 'low')->update(['max_value' => 0.3, 'max_operator' => '<=', 'light_override' => 'grey']);
        $standard->ranges()->where('status_code', 'medium')->update(['min_value' => 0.3, 'min_operator' => '>', 'max_value' => 1.25, 'max_operator' => '<']);
        $standard->ranges()->where('status_code', 'high')->update(['min_value' => 1.25, 'min_operator' => '>=']);
        $levels = nutrientOption($this, 'N')['soil_test']['levels'];
        expect(array_column($levels, 'range_label'))->toBe(['≤ 0.3', '0.3–1.25', '≥ 1.25'])->and($levels[0]['light'])->toBe('grey');
    });

    test('a nutrient without a usable standard says why', function (Closure $arrange, string $reason) {
        $arrange();
        expect(nutrientOption($this, 'N')['soil_test'])->toBe(['available' => false, 'standard' => null, 'levels' => [], 'reason' => $reason]);
    })->with([
        'no link' => [fn () => recommendationStandard(['P2O5']), 'No soil test standard is linked to Nitrogen (N).'],
        'unverified' => [fn () => recommendationStandard(attributes: ['is_verified' => false]), 'No active soil test standard for Nitrogen (N). Use the General quantity only.'],
        'inactive' => [fn () => recommendationStandard(attributes: ['is_active' => false]), 'No active soil test standard for Nitrogen (N). Use the General quantity only.'],
        'state standard only' => [fn () => recommendationStandard(attributes: ['region_scope' => 'specific']), 'No active soil test standard for Nitrogen (N). Use the General quantity only.'],
        'two All India standards' => [function (): void {
            recommendationStandard();
            recommendationStandard();
        }, 'More than one All India standard is linked to Nitrogen (N). Use the General quantity only.'],
    ]);

    test('an inactive second standard does not make the nutrient ambiguous', function () {
        $standard = recommendationStandard();
        recommendationStandard(attributes: ['is_active' => false]);
        expect(nutrientOption($this, 'N')['soil_test']['standard']['code'])->toBe($standard->code);
    });

    test('nutrients follow the config order, with config groups and config lights', function () {
        recommendationStandard(['N', 'Zn']);
        $nutrients = $this->getJson(RECOMMENDATIONS_URL.'/options')->assertOk()->json('data.nutrients');
        expect(array_column($nutrients, 'code'))->toBe(['N', 'P2O5', 'K2O', 'S', 'Zn', 'Fe', 'Mn', 'Cu', 'B', 'Mo', 'Cl', 'Ni', 'Ca', 'Mg']);
        $lights = collect($nutrients)->pluck('soil_test.levels')->flatten(1)->pluck('light');
        expect(array_column($nutrients, 'group'))->each->toBeIn(config('soil_test.fertilizers.groups'))
            ->and($lights)->toHaveCount(6)->each->toBeIn(config('soil_test.lights'));
        foreach (['Mo', 'Cl', 'Ni', 'Ca', 'Mg'] as $code) {
            expect(collect($nutrients)->firstWhere('code', $code)['soil_test']['available'])->toBeFalse();
        }
    });

    test('it lists only selectable crops, seasons and states, the sources and the units', function () {
        $wheat = Crop::factory()->published()->create();
        Crop::factory()->withNames('Hidden', 'छिपी')->create();
        $rabi = Season::factory()->withNames()->create(['is_active' => true]);
        Season::factory()->withNames('Kharif', 'खरीफ')->create();
        $punjab = recommendationState('Punjab');
        recommendationState('Old state', isActive: false);
        Region::factory()->under($punjab)->withEnglishName('Ludhiana')->create();
        $source = KnowledgeSource::factory()->create(['title' => 'Manual']);
        $response = $this->getJson(RECOMMENDATIONS_URL.'/options')->assertOk()->assertJsonPath('pagination', null);
        expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message'])
            ->and(Arr::except($response->json('data'), 'nutrients'))->toBe([
                'crops' => [['id' => $wheat->id, 'name' => 'Wheat']],
                'seasons' => [['id' => $rabi->id, 'name' => 'Rabi']],
                'states' => [['id' => $punjab->id, 'name' => 'Punjab']],
                'irrigation_conditions' => [['code' => 'irrigated', 'label' => 'Irrigated'], ['code' => 'rainfed', 'label' => 'Rainfed']],
                'knowledge_sources' => [['id' => $source->id, 'title' => 'Manual']],
                'units' => [['code' => 'kg', 'label' => 'kg']],
                'area_units' => [['code' => 'ha', 'label' => 'ha']],
            ]);
    });

    test('labels and reasons follow the requested language', function () {
        $this->withHeader('X-Locale', 'hi');
        $response = $this->getJson(RECOMMENDATIONS_URL.'/options')->assertOk();
        expect($response->json('data.irrigation_conditions.0.label'))->toBe('सिंचित')
            ->and($response->json('data.nutrients.0.soil_test.reason'))->toEndWith('कोई मिट्टी जांच मानक जुड़ा नहीं है।');
    });
});

test('English and Hindi have the same texts', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/fertilizer_recommendations.php')));
    expect($keys('hi'))->toBe($keys('en'));
    foreach (['units' => 'recommendation_units', 'area_units' => 'recommendation_area_units'] as $group => $config) {
        expect(array_keys(__('fertilizer_recommendations.'.$group)))->toBe(config('soil_test.fertilizers.'.$config));
    }
});

describe('create', function () {
    beforeEach(function (): void {
        recommendationAdmin($this);
        $this->crop = Crop::factory()->published()->create();
    });

    test('it saves the applicability, one General row and one row per filled level, unverified and inactive', function () {
        $standard = recommendationStandard();
        $variety = CropVariety::factory()->for($this->crop)->withNames()->create(['is_active' => true]);
        $season = Season::factory()->withNames()->create(['is_active' => true]);
        $state = recommendationState('Rajasthan');
        $source = KnowledgeSource::factory()->create(['title' => 'Manual']);
        $response = $this->postJson(RECOMMENDATIONS_URL, recommendationPayload($this->crop, [
            'variety_scope' => 'specific', 'crop_variety_ids' => [$variety->id],
            'season_scope' => 'specific', 'season_ids' => [$season->id],
            'region_scope' => 'specific', 'region_ids' => [$state->id],
            'irrigation_condition' => 'irrigated', 'knowledge_source_id' => $source->id,
            'nutrients' => [recommendedNutrient('N', '100.5', ['low' => 120, 'medium' => null, 'high' => 0]), recommendedNutrient('Mo', 1)],
        ]))->assertCreated()->assertJsonPath('message', __('fertilizer_recommendations.created'))->assertJsonMissingPath('data.warnings');

        expect($response->json('data'))->toMatchArray([
            'crop' => ['id' => $this->crop->id, 'name' => 'Wheat'],
            'variety_scope' => 'specific', 'varieties' => [['id' => $variety->id, 'name' => 'HD 2967']],
            'season_scope' => 'specific', 'seasons' => [['id' => $season->id, 'name' => 'Rabi']],
            'region_scope' => 'specific', 'regions' => [['id' => $state->id, 'name' => 'Rajasthan']],
            'irrigation_condition' => ['code' => 'irrigated', 'label' => 'Irrigated'],
            'knowledge_source' => ['id' => $source->id, 'title' => 'Manual'],
            'is_verified' => false, 'is_active' => false,
        ]);
        $rows = FertilizerRecommendationNutrient::query()->orderBy('id')->get()
            ->map(fn (FertilizerRecommendationNutrient $row): array => array_values($row->only($row->getFillable())))->all();
        expect($rows)->toBe([
            ['N', 'general', null, '100.5000', 'kg', 'ha'],
            ['N', 'low', $standard->code, '120.0000', 'kg', 'ha'],
            ['N', 'high', $standard->code, '0.0000', 'kg', 'ha'],
            ['Mo', 'general', null, '1.0000', 'kg', 'ha'],
        ]);
    });

    test('invalid nutrients are refused', function (array $nutrients, string $field, string $message) {
        recommendationStandard();
        $this->postJson(RECOMMENDATIONS_URL, recommendationPayload($this->crop, ['nutrients' => $nutrients]))->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);
        $this->assertDatabaseCount('fertilizer_recommendations', 0);
        $this->assertDatabaseCount('fertilizer_recommendation_nutrients', 0);
    })->with([
        'no nutrient' => [fn () => [], 'nutrients', 'Add at least one nutrient.'],
        'General missing' => [fn () => [recommendedNutrient('N', null)], 'nutrients.0.general_quantity', 'Enter the General quantity.'],
        'General negative' => [fn () => [recommendedNutrient('N', -1)], 'nutrients.0.general_quantity', 'at least 0'],
        'five decimals' => [fn () => [recommendedNutrient('N', '1.00001')], 'nutrients.0.general_quantity', 'decimal'],
        'level negative' => [fn () => [recommendedNutrient('N', 1, ['low' => -1])], 'nutrients.0.levels.low', 'at least 0'],
        'duplicate nutrient' => [fn () => [recommendedNutrient(), recommendedNutrient()], 'nutrients.1.nutrient_code', 'Each nutrient can be added only once.'],
        'not a dose nutrient' => [fn () => [recommendedNutrient('OC')], 'nutrients.0.nutrient_code', 'invalid'],
        'other unit' => [fn () => [[...recommendedNutrient(), 'unit_code' => 'g']], 'nutrients.0.unit_code', 'invalid'],
        'other area unit' => [fn () => [[...recommendedNutrient(), 'area_unit_code' => 'acre']], 'nutrients.0.area_unit_code', 'invalid'],
        'level not in the standard' => [fn () => [recommendedNutrient('N', 1, ['adequate' => 5])], 'nutrients.0.levels.adequate', 'This level is not in the current soil test standard of Nitrogen (N).'],
        'General sent as a level' => [fn () => [recommendedNutrient('N', 1, ['general' => 5])], 'nutrients.0.levels.general', 'This level is not in the current soil test standard of Nitrogen (N).'],
        'level without a standard' => [fn () => [recommendedNutrient('Mo', 1, ['low' => 5])], 'nutrients.0.levels.low', 'No soil test standard is linked to Molybdenum (Mo).'],
    ]);

    test('invalid applicability is refused', function (Closure $changes, string $field, string $message) {
        $this->postJson(RECOMMENDATIONS_URL, recommendationPayload($this->crop, $changes()))->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);
    })->with([
        'unpublished crop' => [fn () => ['crop_id' => Crop::factory()->create()->id], 'crop_id', 'Choose an available crop.'],
        'variety of another crop' => [fn () => ['variety_scope' => 'specific', 'crop_variety_ids' => [CropVariety::factory()->create(['is_active' => true])->id]],
            'crop_variety_ids.0', 'Choose an active variety of the selected crop.'],
        'no variety chosen' => [fn () => ['variety_scope' => 'specific'], 'crop_variety_ids', 'Choose at least one variety, or apply to all varieties.'],
        'inactive season' => [fn () => ['season_scope' => 'specific', 'season_ids' => [Season::factory()->create()->id]], 'season_ids.0', 'Choose an active season.'],
        'seasons with scope all' => [fn () => ['season_ids' => [Season::factory()->create(['is_active' => true])->id]], 'season_ids', 'Remove the seasons, or apply to specific seasons.'],
        'a district' => [fn () => ['region_scope' => 'specific', 'region_ids' => [Region::factory()->under(recommendationState('Punjab'))->create()->id]],
            'region_ids.0', 'Choose an active state.'],
        'unknown irrigation' => [fn () => ['irrigation_condition' => 'flooded'], 'irrigation_condition', 'invalid'],
        'unknown source' => [fn () => ['knowledge_source_id' => 999], 'knowledge_source_id', 'invalid'],
        'publication flags' => [fn () => ['is_verified' => true], 'is_verified', 'This field is not accepted.'],
    ]);

    test('a failure while saving leaves no partial rows', function () {
        recommendationStandard();
        FertilizerRecommendationNutrient::creating(function (FertilizerRecommendationNutrient $row): void {
            throw_if($row->soil_status === 'low', RuntimeException::class, 'Write failed.');
        });
        $this->postJson(RECOMMENDATIONS_URL, recommendationPayload($this->crop, ['nutrients' => [recommendedNutrient('N', 1, ['low' => 2])]]))->assertServerError();
        $this->assertDatabaseCount('fertilizer_recommendations', 0);
        $this->assertDatabaseCount('fertilizer_recommendation_nutrients', 0);
    });
});

describe('update', function () {
    beforeEach(function (): void {
        recommendationAdmin($this);
        $this->crop = Crop::factory()->published()->create();
        $this->standard = recommendationStandard();
        $this->nutrients = [recommendedNutrient('N', 100, ['low' => 120, 'medium' => 80]), recommendedNutrient('Mo', 1)];
        $this->recommendation = createRecommendation($this, $this->crop, ['nutrients' => $this->nutrients]);
        activateRecommendation($this, $this->recommendation);
        $this->save = fn (array $changes = []): TestResponse => $this->putJson(RECOMMENDATIONS_URL."/{$this->recommendation->id}",
            recommendationPayload($this->crop, ['nutrients' => $this->nutrients, ...$changes]));
    });

    test('a scientific change resets verified and active', function (Closure $changes) {
        ($this->save)($changes())->assertOk()->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('fertilizer_recommendations', ['id' => $this->recommendation->id, 'is_verified' => false, 'is_active' => false]);
    })->with([
        'crop' => [fn () => ['crop_id' => Crop::factory()->published('Rice', 'धान')->create()->id]],
        'variety' => [fn () => ['variety_scope' => 'specific', 'crop_variety_ids' => [CropVariety::factory()->create(['crop_id' => Crop::query()->value('id'), 'is_active' => true])->id]]],
        'season' => [fn () => ['season_scope' => 'specific', 'season_ids' => [Season::factory()->create(['is_active' => true])->id]]],
        'state' => [fn () => ['region_scope' => 'specific', 'region_ids' => [recommendationState('Punjab')->id]]],
        'irrigation' => [fn () => ['irrigation_condition' => 'rainfed']],
        'General quantity' => [fn () => ['nutrients' => [recommendedNutrient('N', 101, ['low' => 120, 'medium' => 80]), recommendedNutrient('Mo', 1)]]],
        'level quantity' => [fn () => ['nutrients' => [recommendedNutrient('N', 100, ['low' => 121, 'medium' => 80]), recommendedNutrient('Mo', 1)]]],
        'level cleared' => [fn () => ['nutrients' => [recommendedNutrient('N', 100, ['low' => 120, 'medium' => null]), recommendedNutrient('Mo', 1)]]],
        'nutrient removed' => [fn () => ['nutrients' => [recommendedNutrient('N', 100, ['low' => 120, 'medium' => 80])]]],
    ]);

    test('an unchanged save or a source-only change keeps verified and active', function () {
        ($this->save)(['nutrients' => [recommendedNutrient('Mo', '1.0000'), recommendedNutrient('N', '100.00', ['medium' => '80.0', 'low' => '120'])]])
            ->assertOk()->assertJsonPath('data.is_active', true);
        $source = KnowledgeSource::factory()->create(['title' => 'Manual']);
        ($this->save)(['knowledge_source_id' => $source->id])->assertOk()
            ->assertJsonPath('data.knowledge_source.id', $source->id)->assertJsonPath('data.is_verified', true)->assertJsonPath('data.is_active', true);
    });

    test('removing only stale rows keeps verified and active', function () {
        $this->standard->ranges()->where('status_code', 'medium')->delete();
        ($this->save)(['nutrients' => [recommendedNutrient('N', 100, ['low' => 120]), recommendedNutrient('Mo', 1)]])->assertOk()
            ->assertJsonPath('data.is_verified', true)->assertJsonPath('data.is_active', true)->assertJsonCount(1, 'data.nutrients.0.saved_levels');
        $this->assertDatabaseMissing('fertilizer_recommendation_nutrients', ['soil_status' => 'medium']);
    });

    test('entering a level again under a new standard is a scientific change', function () {
        $this->standard->forceFill(['is_active' => false])->save();
        $new = recommendationStandard();
        ($this->save)()->assertOk()->assertJsonPath('data.is_verified', false)
            ->assertJsonPath('data.nutrients.0.saved_levels.0.standard_code', $new->code)->assertJsonPath('data.nutrients.0.saved_levels.0.stale', false);
    });

    test('a saved crop, variety or state that became inactive can be kept', function () {
        $variety = CropVariety::factory()->for($this->crop)->create(['is_active' => true]);
        $state = recommendationState('Punjab');
        $scopes = ['variety_scope' => 'specific', 'crop_variety_ids' => [$variety->id], 'region_scope' => 'specific', 'region_ids' => [$state->id]];
        ($this->save)($scopes)->assertOk();
        $variety->update(['is_active' => false]);
        $state->forceFill(['is_active' => false])->save();
        $this->crop->forceFill(['is_active' => false])->save();
        ($this->save)($scopes)->assertOk();
    });

    test('a refused level changes nothing', function () {
        ($this->save)(['irrigation_condition' => 'rainfed', 'nutrients' => [recommendedNutrient('N', 5, ['adequate' => 5])]])->assertUnprocessable();
        $this->assertDatabaseHas('fertilizer_recommendations', ['id' => $this->recommendation->id, 'irrigation_condition' => null, 'is_active' => true]);
        $this->assertDatabaseCount('fertilizer_recommendation_nutrients', 4);
    });
});

describe('read', function () {
    beforeEach(function (): void {
        recommendationAdmin($this);
        $this->crop = Crop::factory()->published()->create();
    });

    test('the detail shows every current level, flags stale rows and counts only current ones', function () {
        $standard = recommendationStandard();
        $recommendation = createRecommendation($this, $this->crop, ['nutrients' => [recommendedNutrient('N', 100, ['low' => 120, 'medium' => 0]), recommendedNutrient('Mo', 1)]]);
        $url = RECOMMENDATIONS_URL."/{$recommendation->id}";
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.nutrients.0.general_quantity', '100')
            ->assertJsonPath('data.nutrients.0.coverage', ['label' => 'General + 2/3', 'general_plus' => ['filled' => 2, 'total' => 3]])
            ->assertJsonPath('data.nutrients.1.coverage', ['label' => 'General only', 'general_plus' => null])
            ->assertJsonPath('data.nutrients.1.levels', []);
        expect(array_column($response->json('data.nutrients.0.levels'), 'quantity', 'status_code'))->toBe(['low' => '120', 'medium' => '0', 'high' => null]);

        $standard->ranges()->where('status_code', 'medium')->delete();
        $response = $this->getJson($url)->assertOk()->assertJsonPath('data.nutrients.0.coverage.general_plus', ['filled' => 1, 'total' => 2]);
        expect(array_column($response->json('data.nutrients.0.saved_levels'), 'stale', 'status_code'))->toBe(['low' => false, 'medium' => true]);

        $standard->forceFill(['is_active' => false])->save();
        recommendationStandard();
        $response = $this->getJson($url)->assertOk()->assertJsonPath('data.nutrients.0.coverage.general_plus', null);
        expect(array_column($response->json('data.nutrients.0.levels'), 'quantity'))->toBe([null, null, null])
            ->and(array_column($response->json('data.nutrients.0.saved_levels'), 'stale'))->toBe([true, true]);
    });

    test('an unknown recommendation is not found', function () {
        $this->getJson(RECOMMENDATIONS_URL.'/999')->assertNotFound()->assertJsonPath('status', false);
    });

    test('the list summarises applicability and coverage', function () {
        recommendationStandard();
        $states = array_map(fn (string $name): int => recommendationState($name)->id, ['Punjab', 'Haryana', 'Bihar', 'Assam']);
        createRecommendation($this, $this->crop, ['region_scope' => 'specific', 'region_ids' => $states, 'irrigation_condition' => 'rainfed',
            'nutrients' => [recommendedNutrient('N', 100, ['low' => 120, 'medium' => 80]), recommendedNutrient('Mo', 1)]]);
        $response = $this->getJson(RECOMMENDATIONS_URL)->assertOk()->assertJsonPath('pagination.total', 1);
        expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message'])
            ->and(Arr::except($response->json('data.0'), ['id', 'updated_at']))->toBe([
                'crop' => ['id' => $this->crop->id, 'name' => 'Wheat'],
                'applicability' => ['varieties' => 'All varieties', 'seasons' => 'All seasons', 'regions' => 'Punjab, Haryana, Bihar +1 more', 'irrigation' => 'Rainfed'],
                'nutrient_count' => 2,
                'coverage' => ['label' => '1 with soil test levels, 1 General only', 'with_levels' => 1, 'general_only' => 1],
                'is_verified' => false, 'is_active' => false,
            ]);
    });

    test('the list filters by crop, verified, active and coverage, and paginates', function () {
        $standard = recommendationStandard();
        $rice = Crop::factory()->published('Rice', 'धान')->create();
        $withLevels = createRecommendation($this, $this->crop, ['nutrients' => [recommendedNutrient('N', 1, ['low' => 2])]])->id;
        $general = createRecommendation($this, $rice);
        activateRecommendation($this, $general);
        $ids = fn (string $query): array => $this->getJson(RECOMMENDATIONS_URL.'?'.$query)->assertOk()->json('data.*.id');
        expect($ids('crop_id='.$rice->id))->toBe([$general->id])
            ->and($ids('is_verified=0'))->toBe([$withLevels])
            ->and($ids('is_active=1'))->toBe([$general->id])
            ->and($ids('coverage=with_levels'))->toBe([$withLevels])
            ->and($ids('coverage=general_only'))->toBe([$general->id]);
        $this->getJson(RECOMMENDATIONS_URL.'?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('pagination.total', 2)->assertJsonPath('pagination.last_page', 2);
        $this->getJson(RECOMMENDATIONS_URL.'?coverage=other')->assertUnprocessable();

        $standard->forceFill(['is_active' => false])->save();
        expect($ids('coverage=with_levels'))->toBe([])->and($ids('coverage=general_only'))->toHaveCount(2);
    });
});

describe('actions', function () {
    beforeEach(function (): void {
        recommendationAdmin($this);
        $this->crop = Crop::factory()->published()->create();
    });

    test('verify and activate are separate, and unverify also deactivates', function () {
        $recommendation = createRecommendation($this, $this->crop);
        recommendationAction($this, $recommendation, 'activate')->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active' => 'Verify the recommendation before activating it.']);
        recommendationAction($this, $recommendation, 'verify')->assertOk()->assertJsonPath('data.is_verified', true)->assertJsonPath('data.is_active', false);
        recommendationAction($this, $recommendation, 'activate')->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.warnings', []);
        recommendationAction($this, $recommendation, 'deactivate')->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.is_verified', true);
        recommendationAction($this, $recommendation, 'activate')->assertOk();
        recommendationAction($this, $recommendation, 'unverify')->assertOk()->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false);
    });

    test('an exact duplicate of an active recommendation cannot be activated', function () {
        $states = [recommendationState('Punjab')->id, recommendationState('Bihar')->id];
        $scope = ['region_scope' => 'specific', 'irrigation_condition' => 'irrigated'];
        $active = createRecommendation($this, $this->crop, [...$scope, 'region_ids' => $states]);
        activateRecommendation($this, $active);
        $same = createRecommendation($this, $this->crop, [...$scope, 'region_ids' => array_reverse($states), 'nutrients' => [recommendedNutrient('Zn', 5)]]);
        recommendationAction($this, $same, 'verify')->assertOk();
        recommendationAction($this, $same, 'activate')->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active' => "Active recommendation #{$active->id} already has exactly the same crop"]);
        recommendationAction($this, $active, 'deactivate')->assertOk();
        recommendationAction($this, $same, 'activate')->assertOk();
    });

    test('a partial overlap activates with warnings; no overlap and another crop give none', function () {
        [$punjab, $bihar] = [recommendationState('Punjab')->id, recommendationState('Bihar')->id];
        $inStates = fn (int ...$ids): array => ['region_scope' => 'specific', 'region_ids' => $ids];
        $active = createRecommendation($this, $this->crop, $inStates($punjab));
        activateRecommendation($this, $active);
        activateRecommendation($this, createRecommendation($this, Crop::factory()->published('Rice', 'धान')->create()));
        $separate = createRecommendation($this, $this->crop, $inStates($bihar));
        recommendationAction($this, $separate, 'verify')->assertOk();
        recommendationAction($this, $separate, 'activate')->assertOk()->assertJsonPath('data.warnings', []);
        $wider = createRecommendation($this, $this->crop, ['irrigation_condition' => 'rainfed']);
        recommendationAction($this, $wider, 'verify')->assertOk();
        recommendationAction($this, $wider, 'activate')->assertOk()->assertJsonPath('data.warnings', array_map(
            fn (int $id): string => __('fertilizer_recommendations.warnings.overlap', ['id' => $id]), [$active->id, $separate->id]));
    });

    test('a duplicate copies everything and starts unverified and inactive', function () {
        recommendationStandard();
        $original = createRecommendation($this, $this->crop, ['region_scope' => 'specific', 'region_ids' => [recommendationState('Punjab')->id],
            'knowledge_source_id' => KnowledgeSource::factory()->create()->id, 'nutrients' => [recommendedNutrient('N', 100, ['low' => 120])]]);
        activateRecommendation($this, $original);
        $copy = recommendationAction($this, $original, 'duplicate')->assertCreated()
            ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false)->json('data');
        $ignored = ['id', 'is_verified', 'is_active', 'created_at', 'updated_at'];
        $source = $this->getJson(RECOMMENDATIONS_URL."/{$original->id}")->assertJsonPath('data.is_active', true)->json('data');
        expect($copy['id'])->not->toBe($original->id)->and(Arr::except($copy, $ignored))->toBe(Arr::except($source, $ignored));
    });

    test('delete removes an unused inactive recommendation with its rows', function () {
        $recommendation = createRecommendation($this, $this->crop, ['region_scope' => 'specific', 'region_ids' => [recommendationState('Punjab')->id]]);
        activateRecommendation($this, $recommendation);
        $url = RECOMMENDATIONS_URL."/{$recommendation->id}";
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors(['is_active' => 'Deactivate the recommendation before deleting it.']);
        recommendationAction($this, $recommendation, 'deactivate')->assertOk();
        $this->deleteJson($url)->assertOk()->assertExactJson(['status' => true, 'data' => null, 'pagination' => null, 'message' => __('fertilizer_recommendations.deleted')]);
        foreach (['fertilizer_recommendations', 'fertilizer_recommendation_nutrients', 'fertilizer_recommendation_regions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    });

    test('a recommendation used by a farmer plan cannot be deleted', function () {
        $recommendation = createRecommendation($this, $this->crop);
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $planId = DB::table('farm_crop_fertilizer_plans')->insertGetId(['farm_crop_cycle_id' => 1, 'custom_name' => 'Urea',
            'fertilizer_recommendation_id' => $recommendation->id, 'quantity_unit_code' => 'kg', 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson(RECOMMENDATIONS_URL."/{$recommendation->id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['id' => 'A farmer plan uses this recommendation, so it cannot be deleted.']);
        $this->assertDatabaseHas('fertilizer_recommendations', ['id' => $recommendation->id]);
        DB::table('farm_crop_fertilizer_plans')->where('id', $planId)->delete();
    });

    test('a knowledge source in use cannot be deleted', function () {
        $source = KnowledgeSource::factory()->create(['is_active' => false]);
        createRecommendation($this, $this->crop, ['knowledge_source_id' => $source->id]);
        $this->deleteJson("/api/admin/knowledge-sources/{$source->id}")->assertConflict();
        $this->assertDatabaseHas('knowledge_sources', ['id' => $source->id]);
    });
});
