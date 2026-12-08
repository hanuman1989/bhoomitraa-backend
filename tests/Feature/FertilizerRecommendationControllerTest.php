<?php

use App\Models\AdminUser;
use App\Models\Crop;
use App\Models\CropVariety;
use App\Models\Farm;
use App\Models\FarmCropCycle;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Models\Region;
use App\Models\Season;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config()->set('soil_test_standards.standards', []);
    config()->set('soil_test_standards.sources.fixture', ['title' => 'Synthetic test fixture', 'url' => 'https://example.test/classification-fixture']);
});

function recommendationAdmin(TestCase $test, bool $reviewer = false): AdminUser
{
    $admin = AdminUser::factory()->create(['is_super_user' => $reviewer]);
    app('auth')->forgetGuards();
    $test->withToken($admin->createToken('test', ['admin'])->plainTextToken);

    return $admin;
}

/** @return array<string, mixed> */
function recommendationNutrient(string $code = 'N', string $quantity = '80.0000'): array
{
    return ['nutrient_code' => $code, 'soil_status' => 'general', 'soil_test_standard_code' => null,
        'recommended_quantity' => $quantity, 'unit_code' => 'kg', 'area_unit_code' => 'ha'];
}

/** @param array<string, mixed> $overrides @return array<string, mixed> */
function recommendationPayload(Crop $crop, array $overrides = []): array
{
    return array_replace(['crop_id' => $crop->id, 'variety_scope' => 'all', 'season_scope' => 'all', 'region_scope' => 'all',
        'irrigation_condition' => null, 'nutrients' => [recommendationNutrient()]], $overrides);
}

function recommendationDistrict(string $name = 'Jaipur', ?Region $state = null): Region
{
    $state ??= Region::factory()->under(Region::factory()->withEnglishName('India')->create())->withEnglishName('Rajasthan')->create();

    return Region::factory()->under($state)->withEnglishName($name)->create();
}

test('creates and retrieves general recommendations preserving zero and missing nutrient semantics', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published('Mustard', 'HindiMustard')->create();
    $response = $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, ['nutrients' => [recommendationNutrient('N', '0')]]))
        ->assertCreated()->assertJsonPath('data.crop_name', 'Mustard')->assertJsonPath('data.is_verified', false)
        ->assertJsonPath('data.is_active', false)->assertJsonPath('data.nutrients.0.recommended_quantity', '0.0000')
        ->assertJsonPath('data.nutrients.0.soil_test_standard_code', null)->assertJsonCount(1, 'data.nutrients')->assertJsonPath('pagination', null);
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
    $this->assertDatabaseCount('fertilizer_recommendation_nutrients', 1);
    $this->assertDatabaseMissing('fertilizer_recommendation_nutrients', ['nutrient_code' => 'P2O5']);
    $this->getJson('/api/admin/fertilizer-recommendations/'.$response->json('data.id'))->assertOk()->assertJsonPath('data.crop_variety_ids', []);
});

test('saves multiple selections and returns names counts state and season metadata then clears specific mappings', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $varieties = CropVariety::factory()->for($crop)->withNames()->count(2)->create(['is_active' => true]);
    $seasons = Season::factory()->withNames()->withPresentation()->count(2)->create(['is_active' => true]);
    $district = recommendationDistrict();
    $other = recommendationDistrict('Ajmer', $district->parent);
    $payload = recommendationPayload($crop, ['variety_scope' => 'specific', 'crop_variety_ids' => $varieties->modelKeys(),
        'season_scope' => 'specific', 'season_ids' => $seasons->modelKeys(), 'region_scope' => 'specific', 'region_ids' => [$district->id, $other->id]]);
    $id = $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertCreated()
        ->assertJsonPath('data.varieties_count', 2)->assertJsonPath('data.seasons_count', 2)->assertJsonPath('data.regions_count', 2)
        ->assertJsonPath('data.regions.0.state.name', 'Rajasthan')->assertJsonPath('data.seasons.0.icon', 'sprout')->json('data.id');
    expect($varieties->first()->fertilizerRecommendations()->sole()->id)->toBe($id);
    expect($seasons->first()->fertilizerRecommendations()->sole()->id)->toBe($id);
    $this->getJson('/api/admin/fertilizer-recommendations')->assertOk()->assertJsonPath('data.0.regions.1.name', 'Ajmer');
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id, recommendationPayload($crop))->assertOk()->assertJsonPath('data.region_ids', []);
    foreach (['varieties', 'seasons', 'regions'] as $suffix) {
        $this->assertDatabaseCount('fertilizer_recommendation_'.$suffix, 0);
    }
});

test('requires admin bearer authentication on every endpoint', function (string $method, string $suffix) {
    $record = FertilizerRecommendation::factory()->withNutrients()->create();
    $this->json($method, '/api/admin/fertilizer-recommendations'.str_replace('{id}', (string) $record->id, $suffix))->assertUnauthorized()
        ->assertExactJson(['status' => false, 'data' => null, 'pagination' => null, 'message' => 'Unauthenticated.']);
})->with([['GET', ''], ['GET', '/configuration'], ['GET', '/options'], ['GET', '/statistics'], ['POST', ''], ['GET', '/{id}'],
    ['PATCH', '/{id}'], ['PATCH', '/{id}/status'], ['PATCH', '/{id}/verification-status'], ['POST', '/{id}/duplicate'], ['DELETE', '/{id}']]);

test('rejects farmer tokens inactive admins and missing abilities', function (string $kind) {
    $user = $kind === 'farmer' ? User::factory()->create() : AdminUser::factory()->create(['status' => $kind !== 'inactive']);
    $this->withToken($user->createToken('test', [$kind === 'ability' ? 'frontend' : 'admin'])->plainTextToken);
    $response = $this->getJson('/api/admin/fertilizer-recommendations');
    $kind === 'farmer' ? $response->assertUnauthorized() : $response->assertForbidden();
})->with(['farmer', 'inactive', 'ability']);

test('enforces management authorization on configuration statistics and writes', function (string $method, string $suffix) {
    recommendationAdmin($this, true);
    Gate::define('manage-crops', fn (Authenticatable $user): bool => false);
    $this->json($method, '/api/admin/fertilizer-recommendations'.$suffix)->assertForbidden();
})->with([['GET', '/configuration'], ['GET', '/statistics'], ['POST', '']]);

test('returns 404 for missing bindings', function () {
    recommendationAdmin($this);
    $this->get('/api/admin/fertilizer-recommendations/999999')->assertNotFound()->assertJsonPath('data', null);
});

test('requires full create and update forms without clearing existing relationships on invalid input', function (bool $update) {
    recommendationAdmin($this);
    $record = $update ? FertilizerRecommendation::factory()->withNutrients()->create() : null;
    $response = $this->json($update ? 'PATCH' : 'POST', '/api/admin/fertilizer-recommendations'.($record ? '/'.$record->id : ''), [])
        ->assertUnprocessable()->assertJsonValidationErrors(($update ? ['crop_id', 'variety_scope', 'season_scope', 'region_scope', 'nutrients'] : ['crop_id', 'region_scope', 'nutrients']));
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message', 'errors']);
    $this->assertDatabaseCount('fertilizer_recommendations', $update ? 1 : 0);
    $this->assertDatabaseCount('fertilizer_recommendation_nutrients', $update ? 1 : 0);
})->with([false, true]);

test('rejects invalid nutrient cells without leaving parent records', function (string $field, mixed $value) {
    recommendationAdmin($this);
    $row = array_replace(recommendationNutrient(), [$field => $value]);
    $response = $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), ['nutrients' => [$row]]))->assertUnprocessable();
    $response->assertJsonValidationErrors($field === 'label' ? 'nutrients.0' : 'nutrients.0.'.$field);
    $this->assertDatabaseCount('fertilizer_recommendations', 0);
})->with([['recommended_quantity', '-0.0001'], ['recommended_quantity', ''], ['recommended_quantity', null], ['recommended_quantity', '1.00001'],
    ['recommended_quantity', '10000000000'], ['recommended_quantity', '1e2'], ['nutrient_code', 'n'], ['nutrient_code', 'OC'], ['nutrient_code', 'P'],
    ['nutrient_code', 'pH'], ['nutrient_code', 'EC'], ['soil_status', 'unknown'], ['soil_test_standard_code', 1], ['soil_test_standard_code', false], ['unit_code', 'l'], ['area_unit_code', 'acre'], ['label', 'forged']]);

test('requires all nutrient fields and at least one row', function (string $field) {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $row = recommendationNutrient();
    unset($row[$field]);
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, ['nutrients' => [$row]]))->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.'.$field);
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, ['nutrients' => []]))->assertUnprocessable()->assertJsonValidationErrors('nutrients');
})->with(['nutrient_code', 'soil_status', 'soil_test_standard_code', 'recommended_quantity', 'unit_code', 'area_unit_code']);

test('accepts the decimal maximum and rejects duplicate nutrient status pairs', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, ['nutrients' => [recommendationNutrient('N', '9999999999.9999')]]))
        ->assertCreated()->assertJsonPath('data.nutrients.0.recommended_quantity', '9999999999.9999');
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, ['nutrients' => [recommendationNutrient(), recommendationNutrient()]]))->assertUnprocessable()->assertJsonValidationErrors('nutrients.1.nutrient_code');
});

test('rejects obsolete fields and forged summaries', function (string $field) {
    recommendationAdmin($this);
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), [$field => 'forged']))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with(['crop_variety_id', 'season_id', 'source_id', 'source_reference', 'reference_year', 'reference_code', 'soil_condition', 'application_method',
    'basal_dose_notes', 'top_dressing_notes', 'general_advisory', 'notes', 'verification_status', 'slug', 'title', 'name', 'sort_order', 'nutrient_plan_summary', 'recommendation_type', 'has_general', 'has_soil_test_based']);

test('requires selections for specific scopes and rejects selections for all scopes', function (string $scope, string $field) {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    foreach ([[$scope => 'specific'], [$scope => 'specific', $field => []], [$field => [999999]]] as $overrides) {
        $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, $overrides))->assertUnprocessable()->assertJsonValidationErrors($field);
    }
})->with([['variety_scope', 'crop_variety_ids'], ['season_scope', 'season_ids'], ['region_scope', 'region_ids']]);

test('rejects cross crop varieties states duplicate IDs and newly inactive selections', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $other = CropVariety::factory()->withNames()->create(['is_active' => true]);
    $inactive = CropVariety::factory()->for($crop)->withNames()->create(['is_active' => false]);
    $season = Season::factory()->withNames()->create(['is_active' => false]);
    $district = recommendationDistrict();
    $district->update(['is_active' => false]);
    foreach ([['variety_scope' => 'specific', 'crop_variety_ids' => [$other->id]], ['variety_scope' => 'specific', 'crop_variety_ids' => [$inactive->id]],
        ['season_scope' => 'specific', 'season_ids' => [$season->id]], ['region_scope' => 'specific', 'region_ids' => [$district->parent_id]],
        ['region_scope' => 'specific', 'region_ids' => [$district->id]], ['region_scope' => 'specific', 'region_ids' => [$district->id, $district->id]]] as $overrides) {
        $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, $overrides))->assertUnprocessable();
    }
    $this->assertDatabaseCount('fertilizer_recommendations', 0);
});

test('retains inactive districts for editing but prevents publication and readding after removal', function () {
    recommendationAdmin($this, true);
    $record = FertilizerRecommendation::factory()->withNutrients()->create(['region_scope' => 'specific']);
    $first = recommendationDistrict();
    $second = recommendationDistrict('Ajmer', $first->parent);
    $record->regions()->attach([$first->id, $second->id]);
    $first->update(['is_active' => false]);
    $payload = recommendationPayload($record->crop, ['region_scope' => 'specific', 'region_ids' => [$first->id, $second->id]]);
    $this->getJson('/api/admin/fertilizer-recommendations/'.$record->id)->assertOk()->assertJsonPath('data.regions.0.is_active', false);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, $payload)->assertOk();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/verification-status', ['is_verified' => true])->assertUnprocessable()->assertJsonValidationErrors('region_ids.0');
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, [...$payload, 'region_ids' => [$second->id]])->assertOk();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, $payload)->assertUnprocessable()->assertJsonValidationErrors('region_ids.0');
    expect($record->fresh()->region_scope)->toBe('specific');
});

test('blocks soil test based writes and publication until approved standards exist', function () {
    recommendationAdmin($this, true);
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()->assertJsonPath('data.soil_test_based_available', false)
        ->assertJsonPath('data.soil_test_standards', [])->assertJsonMissingPath('data.recommendation_types');
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), [
        'nutrients' => [[...recommendationNutrient(), 'soil_status' => 'low', 'soil_test_standard_code' => 'unknown_v1']]]))->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
    $record = FertilizerRecommendation::factory()->verified()->create();
    FertilizerRecommendationNutrient::factory()->for($record)->create(recommendationSoilRow(standard: 'unknown_v1'));
    foreach (['verification-status' => ['is_verified' => true], 'status' => ['is_active' => true]] as $suffix => $payload) {
        $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/'.$suffix, $payload)->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
    }
});

test('requires a reviewer for explicit verification and unverification deactivates atomically', function () {
    $manager = recommendationAdmin($this);
    $record = FertilizerRecommendation::factory()->withNutrients()->create();
    expect(Gate::forUser($manager)->allows('verify-fertilizer-recommendations'))->toBeFalse();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/verification-status', ['is_verified' => true])->assertForbidden();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/status', ['is_active' => true])->assertForbidden();
    $reviewer = recommendationAdmin($this, true);
    expect(Gate::forUser($reviewer)->allows('verify-fertilizer-recommendations'))->toBeTrue();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/status', ['is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/verification-status', ['is_verified' => true])->assertOk()->assertJsonPath('data.is_verified', true)->assertJsonPath('data.is_active', false);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/status', ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/verification-status', ['is_verified' => false])->assertOk()->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false);
});

test('ordinary writes cannot grant verification or activation', function (string $field) {
    recommendationAdmin($this, true);
    $crop = Crop::factory()->published()->create();
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, [$field => true]))->assertUnprocessable()->assertJsonValidationErrors($field);
    $record = FertilizerRecommendation::factory()->for($crop)->withNutrients()->create();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, recommendationPayload($crop, [$field => true]))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with(['is_verified', 'is_active']);

test('status endpoints reject invalid booleans and unrelated fields', function (string $suffix, string $field) {
    recommendationAdmin($this, true);
    $record = FertilizerRecommendation::factory()->withNutrients()->create();
    $url = '/api/admin/fertilizer-recommendations/'.$record->id.'/'.$suffix;
    $this->patchJson($url, [$field => 'yes'])->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->patchJson($url, [$field => false, 'crop_id' => $record->crop_id])->assertUnprocessable()->assertJsonValidationErrors('crop_id');
})->with([['status', 'is_active'], ['verification-status', 'is_verified']]);

test('material edits reset both flags preserve matching nutrient IDs and retain verification on no-op reorders', function () {
    recommendationAdmin($this, true);
    $record = FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $id = $record->nutrients()->sole()->id;
    $payload = recommendationPayload($record->crop, ['nutrients' => [recommendationNutrient('N', '80')], 'is_verified' => true, 'is_active' => true]);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, $payload)->assertOk()->assertJsonPath('data.is_verified', true)->assertJsonPath('data.is_active', true);
    $payload['nutrients'] = [recommendationNutrient('N', '90'), recommendationNutrient('P2O5', '0')];
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, $payload)->assertOk()->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false)->assertJsonPath('data.nutrients.0.id', $id);
    $record->refresh()->update(['is_verified' => true, 'is_active' => true]);
    $payload['nutrients'] = array_reverse($payload['nutrients']);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, $payload)->assertOk()->assertJsonPath('data.is_verified', true);
    $payload['nutrients'] = [recommendationNutrient('N', '90')];
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, $payload)->assertOk()->assertJsonCount(1, 'data.nutrients');
    $this->assertDatabaseMissing('fertilizer_recommendation_nutrients', ['nutrient_code' => 'P2O5']);
});

test('parent and applicability edits invalidate scientific verification', function (string $dimension) {
    recommendationAdmin($this);
    $record = FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $overrides = match ($dimension) {
        'crop' => ['crop_id' => Crop::factory()->published()->create()->id], 'irrigation' => ['irrigation_condition' => 'rainfed'],
        'variety' => ['variety_scope' => 'specific', 'crop_variety_ids' => [CropVariety::factory()->for($record->crop)->withNames()->create(['is_active' => true])->id]],
        'season' => ['season_scope' => 'specific', 'season_ids' => [Season::factory()->withNames()->create(['is_active' => true])->id]],
        'region' => ['region_scope' => 'specific', 'region_ids' => [recommendationDistrict()->id]],
    };
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, recommendationPayload($record->crop, $overrides))->assertOk()->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false);
})->with(['crop', 'irrigation', 'variety', 'season', 'region']);

test('rejects redundant specific exceptions when an overlapping recommendation already supplies the same nutrient plan', function (string $dimension, bool $broadFirst) {
    recommendationAdmin($this, true);
    $first = FertilizerRecommendation::factory()->verified()->withNutrients()->create();
    $second = FertilizerRecommendation::factory()->verified()->withNutrients()->for($first->crop)->create();
    $specific = $broadFirst ? $second : $first;
    if ($dimension === 'irrigation') {
        $specific->update(['irrigation_condition' => 'rainfed']);
    } else {
        [$scope, $relation, $selection] = match ($dimension) {
            'variety' => ['variety_scope', 'varieties', CropVariety::factory()->for($first->crop)->withNames()->create(['is_active' => true])],
            'season' => ['season_scope', 'seasons', Season::factory()->withNames()->create(['is_active' => true])],
            'region' => ['region_scope', 'regions', recommendationDistrict()],
        };
        $specific->update([$scope => 'specific']);
        $specific->{$relation}()->attach($selection);
    }
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$first->id.'/status', ['is_active' => true])->assertOk();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$second->id.'/status', ['is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('is_active')
        ->assertJsonPath('errors.is_active.0', __('fertilizer_recommendations.overlap', ['id' => $first->id]));
    expect($second->fresh()->is_active)->toBeFalse();
})->with(['variety', 'season', 'region', 'irrigation'])->with([false, true]);

test('allows disjoint applicability in any one joint dimension', function (string $dimension) {
    recommendationAdmin($this, true);
    $first = FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $second = FertilizerRecommendation::factory()->verified()->withNutrients()->for($first->crop)->create();
    if ($dimension === 'irrigation') {
        $first->update(['irrigation_condition' => 'irrigated']);
        $second->update(['irrigation_condition' => 'rainfed']);
    } else {
        [$scope, $relation, $selections] = match ($dimension) {
            'variety' => ['variety_scope', 'varieties', CropVariety::factory()->for($first->crop)->withNames()->count(2)->create(['is_active' => true])],
            'season' => ['season_scope', 'seasons', Season::factory()->withNames()->count(2)->create(['is_active' => true])],
            'region' => ['region_scope', 'regions', collect([recommendationDistrict(), recommendationDistrict('Ajmer')])],
        };
        foreach ([$first, $second] as $index => $record) {
            $record->update([$scope => 'specific']);
            $record->{$relation}()->attach($selections[$index]);
        }
    }
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$second->id.'/status', ['is_active' => true])->assertOk();
    expect($second->fresh()->is_active)->toBeTrue();
})->with(['variety', 'season', 'region', 'irrigation']);

test('revalidates stored data before publication while deactivation remains available', function (string $field, mixed $value) {
    recommendationAdmin($this, true);
    $record = FertilizerRecommendation::factory()->verified()->withNutrients()->create();
    if ($field === 'crop_id') {
        $record->crop->update(['is_active' => false]);
    } elseif ($field === 'nutrients') {
        $record->nutrients()->delete();
    } elseif ($field === 'region_scope') {
        $record->update(['region_scope' => 'specific']);
    } else {
        $record->nutrients()->firstOrFail()->update([$field => $value]);
    }
    foreach (['verification-status' => ['is_verified' => true], 'status' => ['is_active' => true]] as $suffix => $payload) {
        $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/'.$suffix, $payload)->assertUnprocessable();
    }
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/status', ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
})->with([['crop_id', null], ['nutrients', null], ['region_scope', null], ['nutrient_code', 'OC'], ['unit_code', 'l'], ['area_unit_code', 'acre'], ['soil_status', 'unknown'], ['soil_test_standard_code', 99]]);

test('duplicates configuration and relationships with new IDs and unverified inactive flags', function () {
    recommendationAdmin($this);
    $original = FertilizerRecommendation::factory()->active()->withNutrients()->create(['variety_scope' => 'specific', 'season_scope' => 'specific', 'region_scope' => 'specific']);
    $variety = CropVariety::factory()->for($original->crop)->withNames()->create();
    $season = Season::factory()->withNames()->create();
    $district = recommendationDistrict();
    $original->varieties()->attach($variety);
    $original->seasons()->attach($season);
    $original->regions()->attach($district);
    $response = $this->postJson('/api/admin/fertilizer-recommendations/'.$original->id.'/duplicate')->assertCreated()
        ->assertJsonPath('data.crop_variety_ids', [$variety->id])->assertJsonPath('data.season_ids', [$season->id])->assertJsonPath('data.region_ids', [$district->id])
        ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false);
    expect($response->json('data.id'))->not->toBe($original->id);
    expect($response->json('data.nutrients.0.id'))->not->toBe($original->nutrients()->sole()->id);
    $this->assertDatabaseCount('fertilizer_recommendations', 2);
});

test('protects parent and nutrient history while allowing safe cascading deletion', function (bool $childReference) {
    recommendationAdmin($this);
    $record = FertilizerRecommendation::factory()->withNutrients()->create();
    Schema::create('test_fertilizer_history', function (Blueprint $table) use ($childReference): void {
        $table->id();
        $table->foreignId('reference_id')->constrained($childReference ? 'fertilizer_recommendation_nutrients' : 'fertilizer_recommendations')->cascadeOnDelete();
    });
    DB::table('test_fertilizer_history')->insert(['reference_id' => $childReference ? $record->nutrients()->sole()->id : $record->id]);
    try {
        $this->deleteJson('/api/admin/fertilizer-recommendations/'.$record->id)->assertConflict();
        $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, recommendationPayload($record->crop, ['nutrients' => [recommendationNutrient('N', '90')]]))->assertConflict();
        $this->assertDatabaseCount('test_fertilizer_history', 1);
        expect($record->nutrients()->sole()->recommended_quantity)->toBe('80.0000');
    } finally {
        Schema::dropIfExists('test_fertilizer_history');
    }
    $district = recommendationDistrict();
    $record->regions()->attach($district);
    $this->deleteJson('/api/admin/fertilizer-recommendations/'.$record->id)->assertOk()->assertJsonPath('data', null);
    $this->assertModelMissing($record);
    $this->assertModelExists($district);
    $this->assertDatabaseCount('fertilizer_recommendation_nutrients', 0);
    $this->assertDatabaseCount('fertilizer_recommendation_regions', 0);
})->with([false, true]);

test('returns 409 for active deletion', function () {
    recommendationAdmin($this);
    $record = FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $this->deleteJson('/api/admin/fertilizer-recommendations/'.$record->id)->assertConflict();
    $this->assertModelExists($record);
});

test('rolls back parent nutrients and regions after related write failures', function (bool $updating, string $failingTable) {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $first = recommendationDistrict();
    $second = recommendationDistrict('Ajmer', $first->parent);
    $record = $updating ? FertilizerRecommendation::factory()->withNutrients()->for($crop)->create(['region_scope' => 'specific']) : null;
    $record?->regions()->attach($first);
    $payload = recommendationPayload($crop, ['region_scope' => 'specific', 'region_ids' => [$second->id], 'irrigation_condition' => 'rainfed', 'nutrients' => [recommendationNutrient('S', '20')]]);
    DB::unprepared('CREATE TRIGGER fail_fertilizer_rec_write BEFORE INSERT ON '.$failingTable." BEGIN SELECT RAISE(ABORT, 'Simulated failure'); END");
    Exceptions::fake();
    try {
        $this->json($updating ? 'PATCH' : 'POST', '/api/admin/fertilizer-recommendations'.($record ? '/'.$record->id : ''), $payload)->assertInternalServerError();
        $this->assertDatabaseCount('fertilizer_recommendations', $updating ? 1 : 0);
        $this->assertDatabaseCount('fertilizer_recommendation_nutrients', $updating ? 1 : 0);
        if ($record) {
            expect($record->fresh()->irrigation_condition)->toBeNull();
            expect($record->regions()->allRelatedIds()->all())->toBe([$first->id]);
            expect($record->nutrients()->sole()->nutrient_code)->toBe('N');
        }
        Exceptions::assertReported(QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER fail_fertilizer_rec_write');
    }
})->with([[false, 'fertilizer_recommendation_nutrients'], [true, 'fertilizer_recommendation_nutrients'], [false, 'fertilizer_recommendation_regions'], [true, 'fertilizer_recommendation_regions']]);

test('filters false booleans searches translations slugs nutrients and preserves pagination filters', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published('Mustard', 'HindiMustard')->create(['slug' => 'mustard-display']);
    $records = FertilizerRecommendation::factory()->withNutrients()->for($crop)->count(3)->create();
    FertilizerRecommendation::factory()->active()->withNutrients()->for($crop)->create();
    FertilizerRecommendation::factory()->withNutrients()->create();
    $response = $this->getJson('/api/admin/fertilizer-recommendations?crop_id='.$crop->id.'&is_active=0&is_verified=0&per_page=2')->assertOk()->assertJsonPath('pagination.total', 3)->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $records->last()->id);
    expect($response->json('pagination.next_page_url'))->toContain('is_active=0', 'is_verified=0', 'per_page=2');
    foreach (['Mustard', 'mustard-display', 'N'] as $search) {
        $this->getJson('/api/admin/fertilizer-recommendations?crop_id='.$crop->id.'&search='.$search)->assertOk()->assertJsonPath('pagination.total', 4);
    }
    $this->withHeader('X-Locale', 'hi')->getJson('/api/admin/fertilizer-recommendations?search=HindiMustard')->assertOk()->assertJsonPath('pagination.total', 4)->assertJsonPath('data.0.crop_name', 'HindiMustard')->assertJsonPath('data.0.has_general', true)->assertJsonMissingPath('data.0.recommendation_type');
});

test('search escapes percent underscore and escape characters literally', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published('Test%_!Crop', 'Hindi')->create();
    FertilizerRecommendation::factory()->for($crop)->withNutrients()->create();
    FertilizerRecommendation::factory()->withNutrients()->create();
    $this->getJson('/api/admin/fertilizer-recommendations?search='.urlencode('%_!'))->assertOk()->assertJsonPath('pagination.total', 1);
});

test('validates all listing filters', function (string $field, mixed $value) {
    recommendationAdmin($this);
    $this->getJson('/api/admin/fertilizer-recommendations?'.http_build_query([$field => $value]))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([['crop_id', 999999], ['coverage', 'legacy'], ['irrigation_condition', 'drip'], ['is_verified', 'false'], ['is_active', 2], ['page', 0], ['per_page', 101], ['search', str_repeat('x', 151)]]);

test('statistics count the complete dataset with active limited to verified records', function () {
    recommendationAdmin($this);
    FertilizerRecommendation::factory()->withNutrients()->count(2)->create();
    $combined = FertilizerRecommendation::factory()->verified()->withNutrients()->create();
    FertilizerRecommendationNutrient::factory()->for($combined)->create(recommendationSoilRow());
    FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $soil = FertilizerRecommendation::factory()->create();
    FertilizerRecommendationNutrient::factory()->for($soil)->create(recommendationSoilRow());
    $this->getJson('/api/admin/fertilizer-recommendations/statistics?per_page=1')->assertOk()->assertJsonPath('data', [
        'total' => 5, 'general_coverage' => 4, 'soil_test_based_coverage' => 2, 'verified' => 2, 'pending_verification' => 3, 'active' => 1,
    ])->assertJsonPath('pagination', null);
});

test('listing query count does not grow with recommendation rows', function () {
    recommendationAdmin($this);
    FertilizerRecommendation::factory()->withNutrients()->create();
    $this->getJson('/api/admin/fertilizer-recommendations')->assertOk();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->getJson('/api/admin/fertilizer-recommendations')->assertOk();
    $small = count(DB::getQueryLog());
    DB::disableQueryLog();
    FertilizerRecommendation::factory()->withNutrients()->count(8)->create();
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $this->getJson('/api/admin/fertilizer-recommendations')->assertOk()->assertJsonCount(9, 'data');
        expect(count(DB::getQueryLog()))->toBe($small);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('database constraints allow zero and reject negative and duplicate nutrient status records', function () {
    $record = FertilizerRecommendation::factory()->withNutrients()->create();
    $row = $record->nutrients()->sole();
    $row->update(['recommended_quantity' => 0]);
    expect($row->fresh()->recommended_quantity)->toBe('0.0000');
    expect(fn () => $row->update(['recommended_quantity' => -1]))->toThrow(QueryException::class);
    expect(fn () => FertilizerRecommendationNutrient::factory()->for($record)->create())->toThrow(QueryException::class);
});

test('existing farmer listing uses the new scopes and exposes only verified active general recommendations', function () {
    $user = User::factory()->create();
    $district = recommendationDistrict();
    $farm = Farm::factory()->for($user)->inDistrict($district)->create();
    $crop = Crop::factory()->published()->create();
    $variety = CropVariety::factory()->for($crop)->withNames()->create(['is_active' => true]);
    $season = Season::factory()->withNames()->create(['is_active' => true]);
    $record = FertilizerRecommendation::factory()->for($crop)->active()->withNutrients()->create(['variety_scope' => 'specific', 'season_scope' => 'specific', 'region_scope' => 'specific']);
    $record->varieties()->attach($variety);
    $record->seasons()->attach($season);
    $record->regions()->attach($district);
    FertilizerRecommendation::factory()->for($crop)->withNutrients()->create(['is_active' => true, 'is_verified' => false]);
    FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $this->withToken($user->createToken('farmer', ['frontend'])->plainTextToken);
    $url = '/api/account/fertilizer-recommendations?'.http_build_query(['farm_id' => $farm->id, 'crop_id' => $crop->id, 'crop_variety_id' => $variety->id, 'season_id' => $season->id]);
    $this->getJson($url)->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $record->id)->assertJsonPath('data.0.source', null);
    $district->update(['is_active' => false]);
    $this->getJson($url)->assertOk()->assertJsonPath('pagination.total', 0);
});

test('historical farmer fertilizer plans retain their reference during deletion and material update attempts', function () {
    recommendationAdmin($this);
    $record = FertilizerRecommendation::factory()->withNutrients()->create();
    $cycle = FarmCropCycle::factory()->create(['crop_id' => $record->crop_id]);
    $plan = $cycle->fertilizerPlans()->create(['fertilizer_recommendation_id' => $record->id, 'quantity_unit_code' => 'kg']);
    $this->deleteJson('/api/admin/fertilizer-recommendations/'.$record->id)->assertConflict();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id, recommendationPayload($record->crop, ['irrigation_condition' => 'rainfed']))->assertConflict();
    $this->assertDatabaseHas('farm_crop_fertilizer_plans', ['id' => $plan->id, 'fertilizer_recommendation_id' => $record->id]);
});

test('returns Hindi configuration labels and validation messages through the existing locale header', function () {
    recommendationAdmin($this);
    $this->withHeader('X-Locale', 'hi')->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.nutrient_codes.0.label', 'नाइट्रोजन (N)');
    $response = $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), [
        'nutrients' => [recommendationNutrient('N', '1.00001')],
    ]))->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.recommended_quantity');
    expect($response->json('errors')['nutrients.0.recommended_quantity'][0])->toContain('दशमलव');
});

/** Synthetic boundaries exercise configuration validation only; these are not agricultural standards. @return array<string, mixed> */
function recommendationStandard(array $overrides = []): array
{
    return array_replace([
        'parameter_code' => 'nitrogen', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n',
        'compatible_nutrient_codes' => ['N'],
        'test_method' => 'fixture_method', 'source' => 'fixture', 'source_reference' => 'Synthetic test fixture only; not an agricultural standard.',
        'labels' => ['en' => 'Fixture nitrogen standard', 'hi' => 'Hindi fixture nitrogen standard'],
        'is_verified' => true, 'is_active' => true,
        'classification_ranges' => [
            ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
            ['status' => 'medium', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => 20, 'max_operator' => '<'],
            ['status' => 'high', 'min_value' => 20, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
        ],
    ], $overrides);
}

/** @return array<string, mixed> */
function recommendationSoilRow(string $status = 'low', string $standard = 'n_v1', string $code = 'N', string $quantity = '80'): array
{
    return [...recommendationNutrient($code, $quantity), 'soil_status' => $status, 'soil_test_standard_code' => $standard];
}

test('minimal crop defaults preserve explicit region scope and never broaden an incomplete update', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $input = ['crop_id' => $crop->id, 'region_scope' => 'all', 'nutrients' => [recommendationNutrient()]];
    $response = $this->postJson('/api/admin/fertilizer-recommendations', $input)->assertCreated()
        ->assertJsonPath('data.variety_scope', 'all')->assertJsonPath('data.season_scope', 'all')->assertJsonPath('data.irrigation_condition', null)
        ->assertJsonPath('data.has_general', true)->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$response->json('data.id'), $input)->assertUnprocessable()->assertJsonValidationErrors(['variety_scope', 'season_scope']);
    unset($input['region_scope']);
    $this->postJson('/api/admin/fertilizer-recommendations', $input)->assertUnprocessable()->assertJsonValidationErrors('region_scope');
});

test('approved configuration standards enable only supported nutrients and support a complete status matrix without merging missing nutrients', function () {
    recommendationAdmin($this, true);
    $zinc = recommendationStandard(['parameter_code' => 'zinc', 'compatible_nutrient_codes' => ['Zn'], 'unit_code' => 'ppm', 'reporting_basis' => 'extractable_zn',
        'classification_ranges' => [
            ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
            ['status' => 'sufficient', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
        ]]);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard(), 'zn_v1' => $zinc]);
    $configuration = $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_based_available', true)->assertJsonMissingPath('data.recommendation_types')
        ->assertJsonCount(1, 'data.soil_test_standards_by_nutrient.N')->assertJsonPath('data.soil_test_standards_by_nutrient.K2O', [])
        ->assertJsonPath('data.soil_test_standards.0.measurement_unit', 'kg_ha')->assertJsonPath('data.soil_test_standards.0.test_method', 'fixture_method');
    expect(array_column($configuration->json('data.soil_test_standards_by_nutrient.Zn.0.soil_statuses'), 'value'))->toBe(['deficient', 'sufficient']);
    $crop = Crop::factory()->published()->create();
    $payload = recommendationPayload($crop, ['nutrients' => [
        recommendationSoilRow(), recommendationSoilRow('medium', quantity: '40'), recommendationSoilRow('high', quantity: '0'),
        recommendationSoilRow('deficient', 'zn_v1', 'Zn', '2'), recommendationSoilRow('sufficient', 'zn_v1', 'Zn', '0'),
    ]]);
    $response = $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertCreated()->assertJsonCount(5, 'data.nutrients')
        ->assertJsonPath('data.nutrients.2.recommended_quantity', '0.0000')->assertJsonPath('data.nutrients.0.soil_test_standard_label', 'Fixture nitrogen standard')
        ->assertJsonMissingPath('data.nutrients.0.soil_test_standard_id');
    $id = $response->json('data.id');
    $nutrientId = $response->json('data.nutrients.0.id');
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/verification-status', ['is_verified' => true])->assertOk();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/status', ['is_active' => true])->assertOk();
    $this->getJson('/api/admin/fertilizer-recommendations?coverage=soil_test_based_only')->assertOk()->assertJsonPath('data.0.id', $id);
    config()->set('soil_test_standards.standards.n_v2', recommendationStandard());
    foreach ($payload['nutrients'] as &$row) {
        if ($row['nutrient_code'] === 'N') {
            $row['soil_test_standard_code'] = 'n_v2';
        }
    }
    unset($row);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id, $payload)->assertOk()->assertJsonPath('data.is_verified', false)
        ->assertJsonPath('data.is_active', false)->assertJsonPath('data.nutrients.0.id', $nutrientId);
    $this->postJson('/api/admin/fertilizer-recommendations/'.$id.'/duplicate')->assertCreated()->assertJsonPath('data.nutrients.0.soil_test_standard_code', 'n_v2');
    $this->withHeader('X-Locale', 'hi')->getJson('/api/admin/fertilizer-recommendations/'.$id)->assertOk()
        ->assertJsonPath('data.nutrients.0.soil_test_standard_label', 'Hindi fixture nitrogen standard');
    $this->assertDatabaseMissing('fertilizer_recommendation_nutrients', ['nutrient_code' => 'K2O']);
});

test('rejects unknown incompatible unsupported and mixed classification standard references', function (string $problem) {
    recommendationAdmin($this);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard(), 'n_v2' => recommendationStandard()]);
    $rows = match ($problem) {
        'unknown' => [recommendationSoilRow(standard: 'unknown_v1')],
        'previous 2011 code' => [recommendationSoilRow(standard: 'goi2011_n_alkaline_permanganate_v1')],
        'previous school code' => [recommendationSoilRow(standard: 'goi_school_n_v1')],
        'wrong nutrient' => [recommendationSoilRow(code: 'Zn')],
        'wrong status' => [recommendationSoilRow('deficient')],
        'unsupported very high' => [recommendationSoilRow('very_high')],
        'general status' => [recommendationSoilRow('general')],
        'mixed versions' => [recommendationSoilRow(), recommendationSoilRow('medium', 'n_v2')],
        'duplicate pair' => [recommendationSoilRow(), recommendationSoilRow()],
        'unknown nutrient standard' => [recommendationSoilRow(code: 'K2O')],
    };
    $field = match ($problem) {
        'wrong status', 'unsupported very high' => 'nutrients.0.soil_status', 'mixed versions' => 'nutrients.1.soil_test_standard_code',
        'duplicate pair' => 'nutrients.1.nutrient_code', default => 'nutrients.0.soil_test_standard_code',
    };
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), ['nutrients' => $rows]))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('fertilizer_recommendations', 0);
})->with(['unknown', 'previous 2011 code', 'previous school code', 'wrong nutrient', 'wrong status', 'unsupported very high', 'general status', 'mixed versions', 'duplicate pair', 'unknown nutrient standard']);

test('ineligible standards stay unavailable when approvals metadata basis or range boundaries are invalid', function (string $problem) {
    recommendationAdmin($this);
    $standard = recommendationStandard();
    $code = 'n_v1';
    match ($problem) {
        'unverified' => $standard['is_verified'] = false, 'unavailable' => $standard['is_active'] = false,
        'reference' => $standard['source_reference'] = '', 'method' => $standard['test_method'] = '',
        'unknown parameter' => $standard['parameter_code'] = 'unknown', 'diagnostic parameter' => $standard['parameter_code'] = 'soil_ph',
        'wrong lab unit' => $standard['unit_code'] = 'percent', 'wrong basis' => $standard['reporting_basis'] = 'available_p',
        'overlapping boundaries' => $standard['classification_ranges'][0]['max_operator'] = '<=',
        'inverted range' => $standard['classification_ranges'][0]['min_value'] = 11,
        'empty range' => $standard['classification_ranges'][0]['min_value'] = 10,
        'unknown restrictions' => $standard['applicability'] = ['unsupported' => [1]],
        'unknown metadata' => $standard['region_ids'] = [1],
        'unversioned' => $code = 'nitrogen_fixture',
        'nonfinite' => $standard['classification_ranges'][0]['max_value'] = INF,
        'numeric gap' => $standard['classification_ranges'][1]['min_value'] = '10.000001',
        'excluded boundary' => $standard['classification_ranges'][1]['min_operator'] = '>',
        'missing zero' => $standard['classification_ranges'][0]['min_operator'] = '>',
        'missing lower range' => $standard['classification_ranges'][0]['min_value'] = 1,
        'missing upper range' => [$standard['classification_ranges'][2]['max_value'] = 100, $standard['classification_ranges'][2]['max_operator'] = '<='],
        'unbounded operator' => $standard['classification_ranges'][2]['max_operator'] = '<',
        'no ranges' => $standard['classification_ranges'] = [],
        'no explicit compatibility' => $standard['compatible_nutrient_codes'] = [],
        'different nutrient family' => $standard['compatible_nutrient_codes'] = ['N', 'Zn'],
        'invalid source' => $standard['source'] = 'missing_source',
        'not a reference URL' => config()->set('soil_test_standards.sources.fixture.url', 'untraceable reference'),
        'null intermediate bound' => [$standard['classification_ranges'][1]['max_value'] = null, $standard['classification_ranges'][1]['max_operator'] = null],
        'invalid operator' => $standard['classification_ranges'][1]['min_operator'] = '1',
        'excluded finite maximum' => [$standard['classification_ranges'][2]['max_value'] = config('soil_test.max_value'), $standard['classification_ranges'][2]['max_operator'] = '<'],
        'unknown range key' => $standard['classification_ranges'][0]['unexpected'] = true,
        'duplicate configured status' => $standard['classification_ranges'][2]['status'] = 'low',
        'missing finite operator' => $standard['classification_ranges'][0]['min_operator'] = null,
    };
    config()->set('soil_test_standards.standards', [$code => $standard]);
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()->assertJsonPath('data.soil_test_based_available', false)->assertJsonPath('data.soil_test_standards', []);
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), ['nutrients' => [recommendationSoilRow(standard: $code)]]))
        ->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
})->with(['unverified', 'unavailable', 'reference', 'method', 'unknown parameter', 'diagnostic parameter', 'wrong lab unit', 'wrong basis',
    'overlapping boundaries', 'inverted range', 'empty range', 'unknown restrictions', 'unknown metadata', 'unversioned', 'nonfinite',
    'numeric gap', 'excluded boundary', 'missing zero', 'missing lower range', 'missing upper range', 'unbounded operator', 'no ranges',
    'no explicit compatibility', 'different nutrient family', 'invalid source', 'not a reference URL',
    'null intermediate bound', 'invalid operator', 'excluded finite maximum', 'unknown range key', 'duplicate configured status', 'missing finite operator']);

test('configured scientific applicability must contain every dimension of the recommendation', function (string $dimension) {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $variety = CropVariety::factory()->for($crop)->withNames()->create(['is_active' => true]);
    $season = Season::factory()->withNames()->create(['is_active' => true]);
    $district = recommendationDistrict();
    [$restriction, $values, $matching] = match ($dimension) {
        'crop' => ['crop_ids', [$crop->id], []],
        'variety' => ['crop_variety_ids', [$variety->id], ['variety_scope' => 'specific', 'crop_variety_ids' => [$variety->id]]],
        'season' => ['season_ids', [$season->id], ['season_scope' => 'specific', 'season_ids' => [$season->id]]],
        'region' => ['region_ids', [$district->id], ['region_scope' => 'specific', 'region_ids' => [$district->id]]],
        'irrigation' => ['irrigation_conditions', ['rainfed'], ['irrigation_condition' => 'rainfed']],
    };
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard(['applicability' => [$restriction => $values]])]);
    $base = recommendationPayload($crop, ['nutrients' => [recommendationSoilRow()]]);
    $mismatching = $dimension === 'crop' ? [...$base, 'crop_id' => Crop::factory()->published()->create()->id] : $base;
    $this->postJson('/api/admin/fertilizer-recommendations', $mismatching)->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
    $this->postJson('/api/admin/fertilizer-recommendations', [...$base, ...$matching])->assertCreated();
})->with(['crop', 'variety', 'season', 'region', 'irrigation']);

test('retiring a configured standard prevents verification and activation without deleting its saved code or label', function () {
    recommendationAdmin($this, true);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard()]);
    $record = FertilizerRecommendation::factory()->verified()->create();
    FertilizerRecommendationNutrient::factory()->for($record)->create(recommendationSoilRow());
    config()->set('soil_test_standards.standards.n_v1.is_active', false);
    foreach (['verification-status' => ['is_verified' => true], 'status' => ['is_active' => true]] as $suffix => $input) {
        $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/'.$suffix, $input)->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
    }
    $this->getJson('/api/admin/fertilizer-recommendations/'.$record->id)->assertOk()->assertJsonPath('data.nutrients.0.soil_test_standard_code', 'n_v1')
        ->assertJsonPath('data.nutrients.0.soil_test_standard_label', 'Fixture nitrogen standard')->assertJsonPath('data.nutrients.0.soil_test_standard_available', false);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/status', ['is_active' => false])->assertOk();
});

test('a crop default and a stricter exception with different nutrient requirements may coexist in either activation order', function (string $dimension, bool $broadFirst) {
    recommendationAdmin($this, true);
    $broad = FertilizerRecommendation::factory()->verified()->withNutrients()->create();
    $specific = FertilizerRecommendation::factory()->verified()->withNutrients()->for($broad->crop)->create();
    $specific->nutrients()->firstOrFail()->update(['recommended_quantity' => '90']);
    if ($dimension === 'irrigation') {
        $specific->update(['irrigation_condition' => 'rainfed']);
    } else {
        [$scope, $relation, $selection] = match ($dimension) {
            'variety' => ['variety_scope', 'varieties', CropVariety::factory()->for($broad->crop)->withNames()->create(['is_active' => true])],
            'season' => ['season_scope', 'seasons', Season::factory()->withNames()->create(['is_active' => true])],
            'region' => ['region_scope', 'regions', recommendationDistrict()],
        };
        $specific->update([$scope => 'specific']);
        $specific->{$relation}()->attach($selection);
    }
    foreach ($broadFirst ? [$broad, $specific] : [$specific, $broad] as $record) {
        $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/status', ['is_active' => true])->assertOk();
    }
    expect($specific->fresh()->isMoreSpecificThan($broad->fresh()))->toBeTrue();
    expect($broad->isMoreSpecificThan($specific))->toBeFalse();
    expect(FertilizerRecommendation::query()->where('is_active', true)->count())->toBe(2);
})->with(['variety', 'season', 'region', 'irrigation'])->with([false, true]);

test('specific selection sets allow strict subsets but reject intersecting incomparable sets', function (string $dimension, bool $subset) {
    recommendationAdmin($this, true);
    $first = FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $second = FertilizerRecommendation::factory()->verified()->withNutrients()->for($first->crop)->create();
    $second->nutrients()->firstOrFail()->update(['recommended_quantity' => '90']);
    [$scope, $relation, $records] = match ($dimension) {
        'variety' => ['variety_scope', 'varieties', CropVariety::factory()->for($first->crop)->withNames()->count(3)->create(['is_active' => true])],
        'season' => ['season_scope', 'seasons', Season::factory()->withNames()->count(3)->create(['is_active' => true])],
        'region' => ['region_scope', 'regions', collect([recommendationDistrict(), recommendationDistrict('Ajmer'), recommendationDistrict('Other')])],
    };
    $first->update([$scope => 'specific']);
    $second->update([$scope => 'specific']);
    $first->{$relation}()->attach([$records[0]->id, $records[1]->id]);
    $second->{$relation}()->attach($subset ? [$records[1]->id] : [$records[1]->id, $records[2]->id]);
    $response = $this->patchJson('/api/admin/fertilizer-recommendations/'.$second->id.'/status', ['is_active' => true]);
    $subset ? $response->assertOk() : $response->assertUnprocessable()->assertJsonValidationErrors('is_active');
    expect($second->fresh()->is_active)->toBe($subset);
})->with(['variety', 'season', 'region'])->with([false, true]);

test('variety restrictions never outrank incomparable regional restrictions and identical applicability is rejected', function (bool $identical) {
    recommendationAdmin($this, true);
    $first = FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $second = FertilizerRecommendation::factory()->verified()->withNutrients()->for($first->crop)->create();
    $second->nutrients()->firstOrFail()->update(['recommended_quantity' => '90']);
    if (! $identical) {
        $variety = CropVariety::factory()->for($first->crop)->withNames()->create(['is_active' => true]);
        $first->update(['variety_scope' => 'specific']);
        $first->varieties()->attach($variety);
        $second->update(['region_scope' => 'specific']);
        $second->regions()->attach(recommendationDistrict());
    }
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$second->id.'/status', ['is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    expect($second->fresh()->is_active)->toBeFalse();
})->with([false, true]);

test('separate general and soil only parents with identical applicability cannot both activate', function () {
    recommendationAdmin($this, true);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard()]);
    $general = FertilizerRecommendation::factory()->active()->withNutrients()->create();
    $soil = FertilizerRecommendation::factory()->verified()->for($general->crop)->create();
    FertilizerRecommendationNutrient::factory()->for($soil)->create(recommendationSoilRow(quantity: '0'));
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$soil->id.'/status', ['is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    expect($soil->fresh()->is_active)->toBeFalse();
    expect($general->nutrients()->sole()->recommended_quantity)->toBe('80.0000');
    expect($soil->nutrients()->sole()->recommended_quantity)->toBe('0.0000');
});

test('explicit compatibility keeps elemental lab forms separate from oxide dose quantities', function (string $nutrient, string $parameter, string $oxide, string $element) {
    recommendationAdmin($this);
    $code = $parameter.'_fixture_'.$oxide.'_v1';
    $standard = recommendationStandard(['parameter_code' => $parameter, 'compatible_nutrient_codes' => [$nutrient], 'reporting_basis' => 'available_'.$element]);
    config()->set('soil_test_standards.standards', [$code => $standard]);
    $crop = Crop::factory()->published()->create();
    $payload = recommendationPayload($crop, ['nutrients' => [recommendationSoilRow(standard: $code, code: $nutrient)]]);
    $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertCreated()->assertJsonPath('data.nutrients.0.recommended_quantity', '80.0000');
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['nutrient_code' => $nutrient, 'recommended_quantity' => 80, 'soil_test_standard_code' => $code]);
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_standards.0.reporting_basis', 'available_'.$element)
        ->assertJsonPath('data.soil_test_standards.0.compatible_nutrient_codes', [$nutrient])
        ->assertJsonPath('data.soil_test_standards.0.classification_ranges.1.max_value', 20);
    config()->set('soil_test_standards.standards.'.$code.'.compatible_nutrient_codes', []);
    $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
})->with([['P2O5', 'phosphorus', 'p2o5', 'p'], ['K2O', 'potassium', 'k2o', 'k']]);

test('configuration offers a default only for a sole compatible standard and leaves the global nutrient groups intact', function () {
    recommendationAdmin($this);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard()]);
    $configuration = $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.default_standard_code_by_nutrient.N', 'n_v1')
        ->assertJsonPath('data.default_standard_code_by_nutrient.P2O5', null)
        ->assertJsonPath('data.soil_test_based_unavailable_reason', null)
        ->assertJsonPath('data.soil_test_nutrient_codes.0.value', 'N')->assertJsonCount(1, 'data.soil_test_nutrient_codes')
        ->assertJsonCount(14, 'data.nutrient_codes')->assertJsonCount(4, 'data.nutrient_groups');
    expect(array_column($configuration->json('data.nutrient_groups'), 'value'))->toBe(['primary', 'secondary', 'micronutrient', 'organic']);
    config()->set('soil_test_standards.standards.n_v2', recommendationStandard());
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.default_standard_code_by_nutrient.N', null)->assertJsonCount(2, 'data.soil_test_standards_by_nutrient.N');
    $this->getJson('/api/admin/fertilizer-recommendations/options')->assertOk()->assertJsonCount(15, 'data.nutrient_codes');
});

test('complete decimal ranges accept either exact boundary ownership and bounded laboratory domains', function (string $variant) {
    recommendationAdmin($this);
    $standard = recommendationStandard();
    if ($variant === 'left inclusive') {
        $standard['classification_ranges'][0]['max_operator'] = '<=';
        $standard['classification_ranges'][1]['min_operator'] = '>';
    } elseif ($variant === 'unbounded minimum') {
        $standard['classification_ranges'][0]['min_value'] = null;
        $standard['classification_ranges'][0]['min_operator'] = null;
    } elseif ($variant === 'finite domain') {
        config()->set('soil_test.max_value', 100);
        $standard['classification_ranges'][2]['max_value'] = 100;
        $standard['classification_ranges'][2]['max_operator'] = '<=';
    } else {
        $standard['classification_ranges'][0]['max_value'] = '10.000001';
        $standard['classification_ranges'][1]['min_value'] = '10.000001';
    }
    config()->set('soil_test_standards.standards', ['n_v1' => $standard]);
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_based_available', true)->assertJsonCount(1, 'data.soil_test_standards');
})->with(['left inclusive', 'unbounded minimum', 'finite domain', 'decimal boundary']);

test('a saved standard that loses context compatibility is displayed as unavailable and cannot be republished', function () {
    recommendationAdmin($this, true);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard()]);
    $record = FertilizerRecommendation::factory()->verified()->create();
    FertilizerRecommendationNutrient::factory()->for($record)->create(recommendationSoilRow());
    config()->set('soil_test_standards.standards.n_v1.applicability', ['irrigation_conditions' => ['rainfed']]);
    $this->getJson('/api/admin/fertilizer-recommendations/'.$record->id)->assertOk()->assertJsonPath('data.nutrients.0.soil_test_standard_available', false);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$record->id.'/status', ['is_active' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
    $this->assertDatabaseHas('fertilizer_recommendations', ['id' => $record->id, 'is_active' => false]);
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['fertilizer_recommendation_id' => $record->id, 'soil_test_standard_code' => 'n_v1']);
});

test('the reviewed configuration enables N and K and keeps all 24 standards visible for local review', function () {
    recommendationAdmin($this);
    config()->set('soil_test_standards', require config_path('soil_test_standards.php'));
    $configuration = $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_based_available', true)
        ->assertJsonCount(2, 'data.soil_test_standards')->assertJsonCount(2, 'data.soil_test_nutrient_codes')
        ->assertJsonCount(24, 'data.soil_test_standards_catalog')
        ->assertJsonPath('data.default_standard_code_by_nutrient.N', 'n_v1')
        ->assertJsonPath('data.default_standard_code_by_nutrient.K2O', 'k_v1')
        ->assertJsonPath('data.soil_test_standards_by_nutrient.P2O5', []);
    expect($configuration->json('data.soil_test_based_unavailable_reason'))->toBeNull();
    $catalog = array_column($configuration->json('data.soil_test_standards_catalog'), null, 'code');
    expect(array_column(array_filter($catalog, static fn (array $standard): bool => $standard['is_available']), 'code'))->toBe(['n_v1', 'k_v1']);
    expect($catalog['oc_v1']['nutrient_code'])->toBeNull();
    expect($catalog['oc_v1']['unit_codes'])->toBe([]);
    expect($catalog['p_v2']['is_available'])->toBeFalse();
    expect($catalog['p_v2']['unavailable_reason'])->toBeString()->not->toBeEmpty();
    expect(array_keys(config('soil_test_standards.standards')))->toBe([
        'n_v1', 'p_v1', 'k_v1', 'oc_v1', 's_v1', 'zn_v1', 'fe_v1', 'cu_v1', 'mn_v1', 'b_v1', 'ph_v1', 'ec_v1',
        'n_v2', 'p_v2', 'k_v2', 'oc_v2', 's_v2', 'zn_v2', 'fe_v2', 'cu_v2', 'mn_v2', 'b_v2', 'ph_v2', 'ec_v2',
    ]);
    $parameters = array_column(config('soil_test_standards.standards'), 'parameter_code');
    expect($parameters)->toHaveCount(24);
    expect(array_unique($parameters))->toHaveCount(12)->toContain(...array_keys(config('soil_test.parameters')));
    $scientific = [];
    foreach (config('soil_test_standards.standards') as $code => $standard) {
        foreach (['classification_ranges', 'source', 'source_reference', 'test_method', 'reporting_basis'] as $field) {
            $scientific[$code][$field] = $standard[$field];
        }
    }
    expect(hash('sha256', json_encode($scientific, JSON_THROW_ON_ERROR)))->toBe('99ea043dfc5af439464691566861f59fe54f9292bbfcfd6a4c57253528286505');
});

test('the review catalog is limited to local and testing environments and never enables an unresolved standard', function (string $environment, bool $hasCatalog) {
    recommendationAdmin($this);
    config()->set('soil_test_standards', require config_path('soil_test_standards.php'));
    app()->detectEnvironment(static fn (): string => $environment);
    $response = $this->getJson('/api/admin/fertilizer-recommendations/configuration?include_unavailable=true')->assertOk()
        ->assertJsonCount(2, 'data.soil_test_standards')->assertJsonPath('data.soil_test_based_available', true)
        ->assertJsonPath('data.soil_test_based_unavailable_reason', null);
    if ($hasCatalog) {
        $response->assertJsonCount(24, 'data.soil_test_standards_catalog');
    } else {
        $response->assertJsonMissingPath('data.soil_test_standards_catalog');
    }
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), [
        'nutrients' => [recommendationSoilRow('deficient', 's_v1', 'S', '2')],
    ]))->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
    $this->assertDatabaseCount('fertilizer_recommendations', 0);
})->with([['local', true], ['testing', true], ['production', false], ['staging', false]]);

test('reviewed production standards support creating and editing synthetic dose rows through the existing APIs', function () {
    recommendationAdmin($this, true);
    config()->set('soil_test_standards', require config_path('soil_test_standards.php'));
    app()->detectEnvironment(static fn (): string => 'production');
    $payload = recommendationPayload(Crop::factory()->published()->create(), ['nutrients' => [
        recommendationSoilRow('low', 'n_v1', 'N', '10'), recommendationSoilRow('medium', 'n_v1', 'N', '5'), recommendationSoilRow('high', 'n_v1', 'N', '0'),
        recommendationSoilRow('low', 'k_v1', 'K2O', '8'), recommendationSoilRow('medium', 'k_v1', 'K2O', '4'), recommendationSoilRow('high', 'k_v1', 'K2O', '0'),
    ]]);
    $response = $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertCreated()->assertJsonCount(6, 'data.nutrients')
        ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.nutrients.2.recommended_quantity', '0.0000')->assertJsonPath('data.nutrients.5.recommended_quantity', '0.0000');
    $id = $response->json('data.id');
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['fertilizer_recommendation_id' => $id, 'nutrient_code' => 'K2O',
        'soil_status' => 'high', 'soil_test_standard_code' => 'k_v1', 'recommended_quantity' => 0]);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/verification-status', ['is_verified' => true])->assertOk();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/status', ['is_active' => true])->assertOk();
    $payload['nutrients'][0]['recommended_quantity'] = '11';
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id, $payload)->assertOk()
        ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.nutrients.0.soil_test_standard_code', 'n_v1')->assertJsonPath('data.nutrients.0.recommended_quantity', '11.0000');
    $this->getJson('/api/admin/fertilizer-recommendations/'.$id)->assertOk()->assertJsonCount(6, 'data.nutrients')
        ->assertJsonPath('data.nutrients.0.soil_test_standard_available', true)->assertJsonPath('data.nutrients.3.soil_test_standard_available', true);
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['fertilizer_recommendation_id' => $id, 'nutrient_code' => 'N',
        'soil_status' => 'low', 'soil_test_standard_code' => 'n_v1', 'recommended_quantity' => 11]);
    $this->assertDatabaseCount('fertilizer_recommendation_nutrients', 6);
});

test('short standard codes have readable translated labels and saved records stay readable when a standard is retired', function () {
    recommendationAdmin($this);
    $standard = recommendationStandard(['source' => 'goi_2011']);
    unset($standard['labels']);
    config()->set('soil_test_standards.standards', ['n_v1' => $standard]);
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_standards.0.code', 'n_v1')
        ->assertJsonPath('data.soil_test_standards.0.label', 'Nitrogen (N) — 2011 Manual');
    $payload = recommendationPayload(Crop::factory()->published()->create(), ['nutrients' => [recommendationSoilRow()]]);
    $response = $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertCreated();
    $id = $response->json('data.id');
    config()->set('soil_test_standards.standards.n_v1.is_active', false);
    $this->withHeader('X-Locale', 'hi')->getJson('/api/admin/fertilizer-recommendations/'.$id)->assertOk()
        ->assertJsonPath('data.nutrients.0.soil_test_standard_code', 'n_v1')
        ->assertJsonPath('data.nutrients.0.soil_test_standard_label', 'नाइट्रोजन — 2011 की नियमावली')
        ->assertJsonPath('data.nutrients.0.soil_test_standard_available', false)->assertJsonPath('data.nutrients.0.recommended_quantity', '80.0000');
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['fertilizer_recommendation_id' => $id, 'soil_test_standard_code' => 'n_v1', 'recommended_quantity' => 80]);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id, $payload)->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
});

test('approved four class standards expose translated very high status only for compatible nutrients and preserve it through publication and updates', function () {
    recommendationAdmin($this, true);
    $phosphorus = recommendationStandard(['parameter_code' => 'phosphorus', 'compatible_nutrient_codes' => ['P2O5'], 'reporting_basis' => 'available_p',
        'classification_ranges' => [
            ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
            ['status' => 'medium', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => 20, 'max_operator' => '<'],
            ['status' => 'high', 'min_value' => 20, 'min_operator' => '>=', 'max_value' => 30, 'max_operator' => '<'],
            ['status' => 'very_high', 'min_value' => 30, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
        ]]);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard(), 'p_v1' => $phosphorus]);
    $configuration = $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_standards_by_nutrient.P2O5.0.soil_statuses.3', ['value' => 'very_high', 'label' => 'Very high'])
        ->assertJsonPath('data.default_standard_code_by_nutrient.P2O5', 'p_v1');
    expect(array_column($configuration->json('data.soil_statuses_by_nutrient.P2O5'), 'value'))->toBe(['general', 'low', 'medium', 'high', 'very_high']);
    expect(array_column($configuration->json('data.soil_statuses_by_nutrient.N'), 'value'))->toBe(['general', 'low', 'medium', 'high']);
    $payload = recommendationPayload(Crop::factory()->published()->create(), ['nutrients' => [
        recommendationSoilRow('low', 'p_v1', 'P2O5', '80'),
        recommendationSoilRow('medium', 'p_v1', 'P2O5', '40'),
        recommendationSoilRow('high', 'p_v1', 'P2O5', '20'),
        recommendationSoilRow('very_high', 'p_v1', 'P2O5', '0'),
    ]]);
    $response = $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertCreated()->assertJsonCount(4, 'data.nutrients')
        ->assertJsonPath('data.nutrients.3.soil_status', 'very_high')->assertJsonPath('data.nutrients.3.soil_status_label', 'Very high')
        ->assertJsonPath('data.nutrients.3.recommended_quantity', '0.0000')->assertJsonPath('data.nutrients.3.soil_test_standard_available', true);
    $id = $response->json('data.id');
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['fertilizer_recommendation_id' => $id, 'soil_status' => 'very_high',
        'soil_test_standard_code' => 'p_v1', 'recommended_quantity' => 0]);
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/verification-status', ['is_verified' => true])->assertOk();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/status', ['is_active' => true])->assertOk();
    $this->getJson('/api/admin/fertilizer-recommendations')->assertOk()->assertJsonPath('data.0.nutrient_plan_summary.soil_statuses_count', 4);
    $payload['nutrients'][3]['recommended_quantity'] = '1';
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id, $payload)->assertOk()
        ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false)->assertJsonPath('data.nutrients.3.recommended_quantity', '1.0000');
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['fertilizer_recommendation_id' => $id, 'soil_status' => 'very_high', 'recommended_quantity' => 1]);
    $this->withHeader('X-Locale', 'hi')->getJson('/api/admin/fertilizer-recommendations/'.$id)->assertOk()
        ->assertJsonPath('data.nutrients.3.soil_status_label', 'बहुत अधिक');
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_standards_by_nutrient.P2O5.0.soil_statuses.3.label', 'बहुत अधिक');
});

test('unresolved school manual candidates cannot become available by changing approval flags alone', function (string $code) {
    recommendationAdmin($this);
    $configuration = require config_path('soil_test_standards.php');
    $candidate = $configuration['standards'][$code];
    $candidate['is_verified'] = true;
    $candidate['is_active'] = true;
    config()->set('soil_test_standards', [...$configuration, 'standards' => [$code => $candidate]]);
    $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()
        ->assertJsonPath('data.soil_test_based_available', false)->assertJsonPath('data.soil_test_standards', []);
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload(Crop::factory()->published()->create(), [
        'nutrients' => [recommendationSoilRow(standard: $code)],
    ]))->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
    $this->assertDatabaseCount('fertilizer_recommendations', 0);
})->with(['n_v2', 'p_v2', 'k_v2', 'oc_v2', 's_v2', 'zn_v2', 'fe_v2', 'cu_v2', 'mn_v2', 'b_v2', 'ph_v2', 'ec_v2']);

test('a region constrained standard cannot approve a recommendation containing any extra district', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $first = recommendationDistrict();
    $second = recommendationDistrict('Ajmer', $first->parent);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard(['applicability' => ['region_ids' => [$first->id]]])]);
    $payload = recommendationPayload($crop, ['region_scope' => 'specific',
        'region_ids' => [$first->id, $second->id], 'nutrients' => [recommendationSoilRow()]]);
    $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
});

test('the old standard ID field is rejected and soil test based rows require a versioned code', function () {
    recommendationAdmin($this);
    $crop = Crop::factory()->published()->create();
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, ['nutrients' => [[...recommendationNutrient(), 'soil_test_standard_id' => null]]]))
        ->assertUnprocessable()->assertJsonValidationErrors('nutrients.0');
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard()]);
    $row = recommendationSoilRow();
    unset($row['soil_test_standard_code']);
    $this->postJson('/api/admin/fertilizer-recommendations', recommendationPayload($crop, ['nutrients' => [$row]]))
        ->assertUnprocessable()->assertJsonValidationErrors('nutrients.0.soil_test_standard_code');
});

test('one parent saves general and soil guidance together and preserves matching nutrient IDs during editing', function () {
    recommendationAdmin($this, true);
    config()->set('soil_test_standards.standards', ['n_v1' => recommendationStandard()]);
    $payload = recommendationPayload(Crop::factory()->published()->create(), ['nutrients' => [
        recommendationNutrient(), recommendationSoilRow(quantity: '60'), recommendationSoilRow('medium', quantity: '30'), recommendationSoilRow('high', quantity: '0'),
    ]]);
    $response = $this->postJson('/api/admin/fertilizer-recommendations', $payload)->assertCreated()
        ->assertJsonPath('data.has_general', true)->assertJsonPath('data.has_soil_test_based', true)->assertJsonCount(4, 'data.nutrients')
        ->assertJsonMissingPath('data.recommendation_type')->assertJsonPath('data.nutrients.0.soil_test_standard_code', null)
        ->assertJsonPath('data.nutrients.3.recommended_quantity', '0.0000');
    $id = $response->json('data.id');
    $originalIds = array_column($response->json('data.nutrients'), 'id', 'soil_status');
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/verification-status', ['is_verified' => true])->assertOk();
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id.'/status', ['is_active' => true])->assertOk();
    $payload['nutrients'][0]['recommended_quantity'] = '0';
    $payload['nutrients'] = [$payload['nutrients'][3], $payload['nutrients'][0], $payload['nutrients'][1]];
    $this->patchJson('/api/admin/fertilizer-recommendations/'.$id, $payload)->assertOk()
        ->assertJsonPath('data.is_verified', false)->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.has_general', true)->assertJsonPath('data.has_soil_test_based', true)->assertJsonCount(3, 'data.nutrients');
    foreach (['general', 'low', 'high'] as $status) {
        $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['id' => $originalIds[$status], 'fertilizer_recommendation_id' => $id, 'soil_status' => $status]);
    }
    $this->assertDatabaseMissing('fertilizer_recommendation_nutrients', ['id' => $originalIds['medium']]);
    $this->assertDatabaseHas('fertilizer_recommendation_nutrients', ['id' => $originalIds['general'], 'soil_test_standard_code' => null, 'recommended_quantity' => 0]);
    $this->postJson('/api/admin/fertilizer-recommendations/'.$id.'/duplicate')->assertCreated()
        ->assertJsonPath('data.has_general', true)->assertJsonPath('data.has_soil_test_based', true)->assertJsonCount(3, 'data.nutrients');
});

test('coverage filters derive parent coverage in the database before pagination', function (string $coverage, int $total, bool $hasGeneral, bool $hasSoil) {
    recommendationAdmin($this);
    $general = FertilizerRecommendation::factory()->withNutrients()->create();
    $soil = FertilizerRecommendation::factory()->create();
    FertilizerRecommendationNutrient::factory()->for($soil)->create(recommendationSoilRow());
    $both = FertilizerRecommendation::factory()->withNutrients()->create();
    FertilizerRecommendationNutrient::factory()->for($both)->create(recommendationSoilRow());
    $expected = match ($coverage) {
        'general_only' => $general->id, 'soil_test_based_only' => $soil->id, default => $both->id,
    };
    $response = $this->getJson('/api/admin/fertilizer-recommendations?coverage='.$coverage.'&per_page=1')->assertOk()
        ->assertJsonPath('pagination.total', $total)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expected)
        ->assertJsonPath('data.0.has_general', $hasGeneral)->assertJsonPath('data.0.has_soil_test_based', $hasSoil);
    if ($coverage === 'all') {
        expect($response->json('pagination.next_page_url'))->toContain('coverage=all', 'per_page=1');
    }
    $configuration = $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk()->assertJsonMissingPath('data.recommendation_types');
    expect(array_column($configuration->json('data.coverage_options'), 'value'))->toBe(['all', 'general_only', 'soil_test_based_only', 'both']);
})->with([['all', 3, true, true], ['general_only', 1, true, false], ['soil_test_based_only', 1, false, true], ['both', 1, true, true]]);

test('farmer guidance uses the complete specific plan and never fills its missing general rows from a broader plan', function (bool $hasGeneral) {
    $user = User::factory()->create();
    $farm = Farm::factory()->for($user)->inDistrict(recommendationDistrict())->create();
    $crop = Crop::factory()->published('SelectionCrop', 'SelectionCropHindi')->create();
    $variety = CropVariety::factory()->for($crop)->withNames()->create(['is_active' => true]);
    $broad = FertilizerRecommendation::factory()->for($crop)->active()->create();
    FertilizerRecommendationNutrient::factory()->for($broad)->create(recommendationNutrient('P2O5', '50'));
    $specific = FertilizerRecommendation::factory()->for($crop)->active()->create(['variety_scope' => 'specific']);
    $specific->varieties()->attach($variety);
    FertilizerRecommendationNutrient::factory()->for($specific)->create(recommendationSoilRow(quantity: '10'));
    if ($hasGeneral) {
        FertilizerRecommendationNutrient::factory()->for($specific)->create(recommendationNutrient('N', '0'));
    }
    $this->withToken($user->createToken('farmer', ['frontend'])->plainTextToken);
    $url = '/api/account/fertilizer-recommendations?'.http_build_query(['farm_id' => $farm->id, 'crop_id' => $crop->id, 'crop_variety_id' => $variety->id]);
    $response = $this->getJson($url)->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $specific->id)
        ->assertJsonPath('data.0.has_general', $hasGeneral)->assertJsonPath('data.0.has_soil_test_based', true)
        ->assertJsonCount($hasGeneral ? 1 : 0, 'data.0.nutrients')->assertJsonMissingPath('data.0.recommendation_type');
    expect($response->json('data.0.guidance_warning'))->toBeString()->not->toBeEmpty();
    if ($hasGeneral) {
        $response->assertJsonPath('data.0.nutrients.0.soil_status', 'general')->assertJsonPath('data.0.nutrients.0.recommended_quantity', '0.0000');
    } else {
        $response->assertJsonPath('data.0.availability_status', 'unavailable');
    }
    $this->getJson($url.'&search=P2O5')->assertOk()->assertJsonPath('pagination.total', 0);
})->with([false, true]);
