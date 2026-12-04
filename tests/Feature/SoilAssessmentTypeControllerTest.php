<?php

use App\Models\AdminUser;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilAssessmentType;
use App\Models\User;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

function soilTypeAdminPayload(array $attributes = []): array
{
    return array_replace(['assessment_type' => 'soil_texture', 'slug' => 'loamy', 'sort_order' => 4, 'status' => true,
        'translations' => ['en' => ['title' => 'Loam', 'short_description' => 'Balanced texture', 'description' => 'Original description'],
            'hi' => ['title' => 'दोमट मिट्टी', 'short_description' => 'संतुलित बनावट']]], $attributes);
}

test('soil type management requires the admin guard ability active account and gate', function (string $identity, bool $active, array $abilities, int $status) {
    $user = $identity === 'user' ? User::factory()->create() : AdminUser::factory()->create(['status' => $active]);
    $this->withToken($user->createToken('test', $abilities)->plainTextToken)
        ->getJson('/api/admin/soil-assessment-types')->assertStatus($status);
})->with([
    'farmer' => ['user', true, ['admin'], 401],
    'inactive' => ['admin', false, ['admin'], 403],
    'missing ability' => ['admin', true, ['frontend'], 403],
]);

test('the soil type management gate protects every operation', function (string $method, string $suffix) {
    $admin = AdminUser::factory()->create();
    $option = SoilAssessmentType::factory()->withTitles()->create();
    Gate::define('manage-soil-assessment-types', fn (): bool => false);

    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)
        ->json($method, '/api/admin/soil-assessment-types'.str_replace('{id}', $option->id, $suffix), soilTypeAdminPayload())->assertForbidden();

    $this->assertModelExists($option);
})->with([['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PATCH', '/{id}'], ['DELETE', '/{id}'], ['POST', '/{id}/image']]);

test('soil type writes save bilingual content and preserve omitted fields and locales', function () {
    $admin = AdminUser::factory()->create();
    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken);

    $created = $this->postJson('/api/admin/soil-assessment-types', soilTypeAdminPayload())->assertCreated()
        ->assertJsonPath('data.translations.en.short_description', 'Balanced texture')->json('data');

    $this->patchJson('/api/admin/soil-assessment-types/'.$created['id'], ['sort_order' => 8, 'translations' => ['en' => ['title' => 'Updated Loam']]])
        ->assertOk()->assertJsonPath('data.translations.hi.title', 'दोमट मिट्टी')
        ->assertJsonPath('data.translations.en.description', 'Original description')->assertJsonPath('data.sort_order', 8);
    $this->assertDatabaseHas('soil_assessment_type_translations', ['soil_assessment_type_id' => $created['id'], 'locale' => 'en', 'title' => 'Updated Loam']);
    $this->assertDatabaseCount('soil_assessment_types', 1);
});

test('soil type validation rejects unsupported structure and missing language titles without writes', function (array $overrides, string $error) {
    $admin = AdminUser::factory()->create();

    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)
        ->postJson('/api/admin/soil-assessment-types', soilTypeAdminPayload($overrides))
        ->assertUnprocessable()->assertJsonValidationErrors($error);
    $this->assertDatabaseCount('soil_assessment_types', 0);
})->with([
    'category' => [['assessment_type' => 'other'], 'assessment_type'],
    'negative order' => [['sort_order' => -1], 'sort_order'],
    'missing Hindi' => [['translations' => ['en' => ['title' => 'Loam']]], 'translations.hi'],
    'unsupported language' => [['translations' => ['en' => ['title' => 'Loam'], 'hi' => ['title' => 'दोमट'], 'xx' => ['title' => 'Invalid']]], 'translations'],
    'nested unknown field' => [['translations' => ['en' => ['title' => 'Loam', 'farm_id' => 1], 'hi' => ['title' => 'दोमट']]], 'translations.en'],
    'ownership input' => [['user_id' => 1], 'user_id'],
]);

test('admin options filter and paginate with literal wildcard search and stable custom ordering', function () {
    $admin = AdminUser::factory()->create();
    SoilAssessmentType::factory()->withTitles('Percent % name')->create(['slug' => 'literal_percent', 'sort_order' => 2]);
    $first = SoilAssessmentType::factory()->withTitles('First')->create(['slug' => 'first', 'sort_order' => 1]);
    SoilAssessmentType::factory()->withTitles('Inactive')->create(['status' => false]);

    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)
        ->getJson('/api/admin/soil-assessment-types?status=1&assessment_type=soil_texture&per_page=1')
        ->assertOk()->assertJsonPath('data.0.id', $first->id)->assertJsonPath('pagination.total', 2);
    $this->getJson('/api/admin/soil-assessment-types?keyword=%25')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'literal_percent');
});

test('catalog seeding is idempotent and preserves administrator titles order images and status', function () {
    $this->seed(SoilAssessmentTypeSeeder::class);
    $option = SoilAssessmentType::query()->where('assessment_type', 'soil_texture')->where('slug', 'loamy')->firstOrFail();
    $option->update(['sort_order' => 91, 'status' => false, 'image' => 'soil-assessment-types/custom.png']);
    $option->translations()->where('locale', 'en')->update(['title' => 'Administrator title', 'short_description' => 'Managed text']);

    $this->seed(SoilAssessmentTypeSeeder::class);

    $this->assertDatabaseCount('soil_assessment_types', 64);
    $this->assertDatabaseCount('soil_assessment_type_translations', 128);
    expect($option->fresh()->only(['sort_order', 'status', 'image']))->toBe(['sort_order' => 91, 'status' => false, 'image' => 'soil-assessment-types/custom.png']);
    $this->assertDatabaseHas('soil_assessment_type_translations', ['soil_assessment_type_id' => $option->id, 'locale' => 'en', 'title' => 'Administrator title', 'short_description' => 'Managed text']);
});

test('farmers receive every active option with real IDs bilingual descriptions images and custom order', function () {
    $this->seed(SoilAssessmentTypeSeeder::class);
    $user = User::factory()->create();
    $loam = SoilAssessmentType::query()->where('assessment_type', 'soil_texture')->where('slug', 'loamy')->firstOrFail();
    $loam->update(['sort_order' => 0]);
    $loam->translations()->where('locale', 'hi')->update(['short_description' => 'विवरण']);

    $response = $this->withToken($user->createToken('test', ['frontend'])->plainTextToken)
        ->getJson('/api/account/soil-assessment-types', ['X-Locale' => 'hi'])->assertOk()->assertJsonCount(64, 'data')
        ->assertJsonPath('data.0.id', $loam->id)->assertJsonPath('data.0.title', 'दोमट मिट्टी')
        ->assertJsonPath('data.0.short_description', 'विवरण')
        ->assertJsonPath('data.0.image', '/images/soil-assessment/soil-types/loamy-soil-field.png');
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);

    $loam->update(['status' => false]);
    $this->getJson('/api/account/soil-assessment-types')->assertJsonCount(63, 'data');
});

test('reserved options cannot be renamed deactivated or deleted and referenced options retain identifiers', function () {
    $admin = AdminUser::factory()->create();
    $option = SoilAssessmentType::factory()->withTitles()->create(['slug' => 'unknown']);
    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken);

    $this->patchJson("/api/admin/soil-assessment-types/{$option->id}", ['status' => false])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->patchJson("/api/admin/soil-assessment-types/{$option->id}", ['slug' => 'renamed'])->assertUnprocessable()->assertJsonValidationErrors('slug');
    $this->deleteJson("/api/admin/soil-assessment-types/{$option->id}")->assertConflict();

    $normal = SoilAssessmentType::factory()->withTitles()->create();
    $assessment = FarmerSoilAssessment::factory()->completed()->create();
    $assessment->results()->create(['assessment_type' => $normal->assessment_type, 'soil_assessment_type_id' => $normal->id]);
    $this->patchJson("/api/admin/soil-assessment-types/{$normal->id}", ['assessment_type' => 'soil_color'])->assertUnprocessable();
    $this->deleteJson("/api/admin/soil-assessment-types/{$normal->id}")->assertConflict();
    $this->patchJson("/api/admin/soil-assessment-types/{$normal->id}", ['status' => false])->assertOk();
});

test('soil option images use validated uploads and deletion is limited to unreferenced options', function () {
    Storage::fake('public');
    $admin = AdminUser::factory()->create();
    $option = SoilAssessmentType::factory()->withTitles()->create();
    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken);

    $this->post("/api/admin/soil-assessment-types/{$option->id}/image", ['image' => UploadedFile::fake()->image('soil.png')])
        ->assertOk()->assertJsonPath('data.id', $option->id);
    $path = $option->fresh()->image;
    Storage::disk('public')->assertExists($path);
    $this->deleteJson("/api/admin/soil-assessment-types/{$option->id}")->assertOk();
    $this->assertModelMissing($option);
});
