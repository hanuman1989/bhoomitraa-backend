<?php

use App\Models\AdminUser;
use App\Models\Crop;
use App\Models\CropVariety;
use App\Models\Seed;
use App\Models\SeedImage;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

/** @return array<string, mixed> */
function seedBasicPayload(array $overrides = []): array
{
    return array_replace(['crop_id' => Crop::factory()->published()->create()->id,
        'material_type' => 'seed', 'treatment_status' => 'untreated', 'default_unit_code' => 'kg',
        'translations' => ['en' => ['name' => 'Mustard seed'], 'hi' => ['name' => 'सरसों बीज']]], $overrides);
}

function seedAdminToken(): string
{
    return AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken;
}

test('creates seed translations and images together and updates supplied fields without replacing omitted locales', function () {
    Storage::fake('public');
    $payload = seedBasicPayload(['is_active' => true, 'sort_order' => 4, 'thousand_unit_weight_g' => '40.984',
        'images' => ['front' => UploadedFile::fake()->image('seed.png')]]);
    $created = $this->withToken(seedAdminToken())->post('/api/admin/seeds', $payload, ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.translations.hi.name', 'सरसों बीज')
        ->assertJsonPath('data.is_active', true)->assertJsonPath('data.thousand_unit_weight_g', '40.984')
        ->assertJsonMissingPath('data.slug')->assertJsonMissingPath('data.images.0.alt_text');
    expect(array_keys($created->json()))->toBe(['status', 'data', 'pagination', 'message']);
    $id = $created->json('data.id');
    $seed = Seed::findOrFail($id);
    $this->assertDatabaseHas('seeds', ['id' => $id, 'sort_order' => 4, 'is_active' => true]);
    Storage::disk('public')->assertExists($seed->images()->sole()->image_path);
    $this->patchJson('/api/admin/seeds/'.$id, ['translations' => ['en' => ['description' => 'Updated description']]])
        ->assertOk()->assertJsonPath('data.translations.en.name', 'Mustard seed')
        ->assertJsonPath('data.translations.en.description', 'Updated description')
        ->assertJsonPath('data.translations.hi.name', 'सरसों बीज')->assertJsonCount(1, 'data.images');
    $this->assertDatabaseCount('seeds', 1);
    $this->assertDatabaseCount('seed_translations', 2);
    $this->getJson('/api/admin/seeds/'.$id)->assertOk()->assertJsonMissingPath('data.setup_status')
        ->assertJsonMissingPath('data.source_id')->assertJsonMissingPath('data.planting_instructions');
});

test('seed endpoints reject unauthenticated requests', function (string $method, string $suffix) {
    $seed = Seed::factory()->create();
    $this->json($method, '/api/admin/seeds'.str_replace('{id}', (string) $seed->id, $suffix), [])->assertUnauthorized()
        ->assertExactJson(['status' => false, 'data' => null, 'pagination' => null, 'message' => 'Unauthenticated.']);
})->with(['list' => ['GET', ''], 'show' => ['GET', '/{id}'], 'create' => ['POST', ''], 'update' => ['PUT', '/{id}'],
    'images' => ['POST', '/{id}/images'], 'options' => ['GET', '/options'], 'status' => ['PATCH', '/{id}/status'], 'delete' => ['DELETE', '/{id}']]);

test('seed endpoints reject farmer identities inactive admins and wrong token abilities', function (string $kind) {
    $user = $kind === 'farmer' ? User::factory()->create() : AdminUser::factory()->create(['status' => $kind !== 'inactive']);
    $response = $this->withToken($user->createToken('test', [$kind === 'wrong ability' ? 'frontend' : 'admin'])->plainTextToken)->getJson('/api/admin/seeds');
    $kind === 'farmer' ? $response->assertUnauthorized() : $response->assertForbidden();
})->with(['farmer', 'inactive', 'wrong ability']);

test('seed management requires its explicit authorization gate', function () {
    Gate::define('manage-seeds', fn (Authenticatable $user): bool => false);
    $this->withToken(seedAdminToken())->getJson('/api/admin/seeds')->assertForbidden();
});

test('seed writes reject invalid retained fields and removed fields with 422', function (array $changes, string $field) {
    $payload = seedBasicPayload($changes);
    $response = $this->withToken(seedAdminToken())->postJson('/api/admin/seeds', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message', 'errors']);
    expect($response->json('errors')[$field][0])->toBeString()->not->toBe('');
    $this->assertDatabaseCount('seeds', 0);
})->with([
    'missing crop' => [['crop_id' => null], 'crop_id'],
    'removed slug' => [['slug' => 'mustard-seed'], 'slug'], 'removed alt text' => [['alt_texts' => ['new:front' => 'Front']], 'alt_texts'],
    'producer length' => [['producer_name' => str_repeat('x', 201)], 'producer_name'],
    'brand length' => [['brand_name' => str_repeat('x', 151)], 'brand_name'],
    'unknown material' => [['material_type' => 'other'], 'material_type'],
    'unknown treatment' => [['treatment_status' => 'unverified'], 'treatment_status'],
    'unknown unit' => [['default_unit_code' => 'bag'], 'default_unit_code'],
    'count unit for weight' => [['default_unit_code' => 'count'], 'default_unit_code'],
    'weight unit for count' => [['material_type' => 'sapling', 'default_unit_code' => 'kg'], 'default_unit_code'],
    'weight for count' => [['material_type' => 'sapling', 'default_unit_code' => 'count', 'thousand_unit_weight_g' => 1], 'thousand_unit_weight_g'],
    'zero weight' => [['thousand_unit_weight_g' => 0], 'thousand_unit_weight_g'],
    'negative weight' => [['thousand_unit_weight_g' => -1], 'thousand_unit_weight_g'],
    'germination zero' => [['germination_reference_pct' => 0], 'germination_reference_pct'],
    'germination over 100' => [['germination_reference_pct' => 101], 'germination_reference_pct'],
    'negative order' => [['sort_order' => -1], 'sort_order'], 'fractional order' => [['sort_order' => 1.5], 'sort_order'],
    'invalid status' => [['is_active' => 'active'], 'is_active'],
    'missing English' => [['translations' => ['hi' => ['name' => 'बीज']]], 'translations.en'],
    'blank translation' => [['translations' => ['en' => ['name' => '']]], 'translations.en.name'],
    'unsupported locale' => [['translations' => ['fr' => ['name' => 'Seed']]], 'translations'],
    'nested protected key' => [['translations' => ['en' => ['name' => 'Seed', 'seed_id' => 10]]], 'translations.en'],
    'removed sku' => [['sku' => 'SKU'], 'sku'], 'removed source' => [['source_id' => 1], 'source_id'],
    'removed weight' => [['seeds_per_gram' => 25], 'seeds_per_gram'],
]);

test('partial updates validate the merged material basis and preserve data when invalid', function () {
    $seed = Seed::factory()->withTranslations()->create(['thousand_unit_weight_g' => '40.000']);
    $this->withToken(seedAdminToken())->patchJson('/api/admin/seeds/'.$seed->id, ['material_type' => 'sapling', 'default_unit_code' => 'count'])
        ->assertUnprocessable()->assertJsonValidationErrors('thousand_unit_weight_g');
    $this->assertDatabaseHas('seeds', ['id' => $seed->id, 'material_type' => 'seed']);
    $this->patchJson('/api/admin/seeds/'.$seed->id, ['material_type' => 'sapling', 'default_unit_code' => 'count', 'thousand_unit_weight_g' => null])
        ->assertOk()->assertJsonPath('data.viability_label', 'Survival %');
    $this->assertDatabaseHas('seeds', ['id' => $seed->id, 'material_type' => 'sapling', 'thousand_unit_weight_g' => null]);
});

test('a variety must belong to the crop on both create and update', function () {
    $payload = seedBasicPayload(['crop_variety_id' => CropVariety::factory()->create()->id]);
    $this->withToken(seedAdminToken())->postJson('/api/admin/seeds', $payload)->assertUnprocessable()->assertJsonValidationErrors('crop_variety_id');
    $seed = Seed::factory()->withTranslations()->create(['crop_id' => $payload['crop_id']]);
    $this->patchJson('/api/admin/seeds/'.$seed->id, ['crop_variety_id' => $payload['crop_variety_id']])
        ->assertUnprocessable()->assertJsonValidationErrors('crop_variety_id');
});

test('updates reject slug and alt text as unknown fields and records are addressed by id', function () {
    $seed = Seed::factory()->withTranslations()->create();
    $this->withToken(seedAdminToken())->patchJson('/api/admin/seeds/'.$seed->id, ['slug' => 'new-slug'])
        ->assertUnprocessable()->assertJsonValidationErrors('slug');
    $this->postJson('/api/admin/seeds/'.$seed->id.'/images', ['alt_texts' => []])->assertUnprocessable()->assertJsonValidationErrors('alt_texts');
    $this->getJson('/api/admin/seeds/'.$seed->id)->assertOk()->assertJsonPath('data.id', $seed->id)->assertJsonMissingPath('data.slug')
        ->assertJsonMissingPath('data.deleted_at');
});

test('deleting an inactive seed removes it with its translations image rows and files', function () {
    Storage::fake('public');
    $seed = Seed::factory()->withTranslations()->create();
    $image = SeedImage::factory()->for($seed)->create(['image_path' => 'seeds/'.$seed->id.'/front.jpg']);
    Storage::disk('public')->put($image->image_path, 'front');
    $this->withToken(seedAdminToken())->deleteJson('/api/admin/seeds/'.$seed->id)->assertOk()
        ->assertExactJson(['status' => true, 'data' => null, 'pagination' => null, 'message' => 'Seed deleted successfully.']);
    $this->assertModelMissing($seed);
    $this->assertDatabaseCount('seed_translations', 0);
    $this->assertDatabaseCount('seed_images', 0);
    Storage::disk('public')->assertMissing($image->image_path);
    $this->getJson('/api/admin/seeds/'.$seed->id)->assertNotFound();
});

test('a refused or rolled-back delete keeps the seed and its files', function () {
    Storage::fake('public');
    $seed = Seed::factory()->active()->create();
    $image = SeedImage::factory()->for($seed)->create(['image_path' => 'seeds/'.$seed->id.'/front.jpg']);
    Storage::disk('public')->put($image->image_path, 'front');
    $this->withToken(seedAdminToken())->deleteJson('/api/admin/seeds/'.$seed->id)->assertConflict();
    $seed->update(['is_active' => false]);
    DB::beginTransaction();
    $this->deleteJson('/api/admin/seeds/'.$seed->id)->assertOk();
    DB::rollBack();
    $this->assertModelExists($seed);
    $this->assertModelExists($image);
    Storage::disk('public')->assertExists($image->image_path);
});

test('seed calculator readiness reports blocking issues and the viability warning', function (string $kind, array $issues) {
    $crop = Crop::factory()->published()->create();
    $state = ['crop_id' => $crop->id, 'is_active' => true, 'material_type' => 'seed', 'default_unit_code' => 'kg',
        'thousand_unit_weight_g' => '40.000', 'germination_reference_pct' => '85.00'];
    $state = match ($kind) {
        'ready' => $state, 'no weight' => [...$state, 'thousand_unit_weight_g' => null],
        'no viability' => [...$state, 'germination_reference_pct' => null], 'inactive' => [...$state, 'is_active' => false],
        'count material' => [...$state, 'material_type' => 'sapling', 'default_unit_code' => 'count', 'thousand_unit_weight_g' => null,
            'germination_reference_pct' => null],
        default => $state,
    };
    $seed = Seed::factory()->withTranslations()->create($state);
    match ($kind) {
        'inactive crop' => $crop->update(['is_active' => false]),
        'inactive category' => $crop->category()->update(['is_active' => false]),
        'inactive variety' => $seed->update(['crop_variety_id' => CropVariety::factory()->for($crop)->create(['is_active' => false])->id]),
        default => null,
    };
    $ready = array_diff($issues, ['viability_missing']) === [];
    $this->withToken(seedAdminToken())->getJson('/api/admin/seeds/'.$seed->id)->assertOk()
        ->assertJsonPath('data.calculator_ready', $ready)->assertJsonPath('data.calculator_issues', $issues);
    $response = $this->getJson('/api/admin/seeds')->assertOk()->assertJsonPath('data.0.calculator_ready', $ready)
        ->assertJsonPath('data.0.calculator_issues', $issues);
    expect(array_keys($response->json('data.0.calculator_issue_labels') ?? []))->toBe($issues);
})->with([
    'ready' => ['ready', []], 'no weight' => ['no weight', ['weight_missing']],
    'no viability' => ['no viability', ['viability_missing']], 'inactive' => ['inactive', ['inactive']],
    'inactive crop' => ['inactive crop', ['crop_unpublished']], 'inactive category' => ['inactive category', ['crop_unpublished']],
    'inactive variety' => ['inactive variety', ['crop_unpublished']], 'count material' => ['count material', []],
]);

test('seed readiness adds no queries per listed seed', function () {
    $token = seedAdminToken();
    $count = function () use ($token): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($token)->getJson('/api/admin/seeds')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    Seed::factory()->active()->create();
    $count(); // The first request also resolves the token.
    $one = $count();
    Seed::factory()->active()->count(4)->create();
    expect($count())->toBe($one);
});

test('ordinary active admins can publish and deactivate without seed verification', function () {
    $seed = Seed::factory()->withTranslations()->create();
    $this->withToken(seedAdminToken())->patchJson('/api/admin/seeds/'.$seed->id.'/status', ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    $this->deleteJson('/api/admin/seeds/'.$seed->id)->assertConflict();
    $this->patchJson('/api/admin/seeds/'.$seed->id.'/status', ['is_active' => false])->assertOk();
    $this->deleteJson('/api/admin/seeds/'.$seed->id)->assertOk();
    $this->assertModelMissing($seed);
});

test('seed listing sorts before pagination and searches names brands and producers with literal wildcard escaping', function () {
    $first = Seed::factory()->withTranslations('Z seed')->create(['sort_order' => 0, 'brand_name' => 'Brand 100%_!']);
    $second = Seed::factory()->withTranslations('A seed')->create(['sort_order' => 1, 'producer_name' => 'Producer']);
    Seed::factory()->withTranslations('B seed')->create(['sort_order' => 1]);
    $response = $this->withToken(seedAdminToken())->getJson('/api/admin/seeds?per_page=1')->assertOk()->assertJsonPath('data.0.id', $first->id)->assertJsonPath('pagination.total', 3);
    expect($response->json('pagination.next_page_url'))->toContain('per_page=1');
    $this->getJson('/api/admin/seeds?keyword='.urlencode('%_!'))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/admin/seeds?keyword=Producer')->assertOk()->assertJsonPath('data.0.id', $second->id);
    $this->getJson('/api/admin/seeds?keyword=missing')->assertOk()->assertJsonPath('data', [])->assertJsonPath('pagination.from', null);
    $this->getJson('/api/admin/seeds?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

test('an invalid image ownership rolls back seed and all translation writes', function () {
    $seed = Seed::factory()->withTranslations()->create();
    $this->withToken(seedAdminToken())->patchJson('/api/admin/seeds/'.$seed->id, ['brand_name' => 'Changed',
        'translations' => ['en' => ['name' => 'Changed']], 'retain_image_ids' => [999999]])
        ->assertUnprocessable()->assertJsonValidationErrors('retain_image_ids');
    expect($seed->fresh()->brand_name)->toBeNull();
    expect($seed->translations()->where('locale', 'en')->value('name'))->toBe('Test seed');
});
