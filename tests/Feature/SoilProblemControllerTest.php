<?php

use App\Models\AdminUser;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilProblem;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

uses(LazilyRefreshDatabase::class);

/** @return array<string, mixed> */
function soilProblemPayload(array $overrides = []): array
{
    return array_replace([
        'slug' => 'example-condition', 'problem_type' => 'physical',
        'translations' => [
            'en' => ['name' => 'Example condition', 'description' => 'Example scientific text.', 'possible_causes' => 'Original cause.'],
            'hi' => ['name' => 'उदाहरण समस्या', 'description' => 'उदाहरण वैज्ञानिक विवरण।'],
        ],
    ], $overrides);
}

function soilProblemAdminToken(bool $reviewer = false): string
{
    $admin = $reviewer ? AdminUser::factory()->superUser()->create() : AdminUser::factory()->create();

    return $admin->createToken('soil-problems-test', ['admin'])->plainTextToken;
}

test('soil problems require admin identity ability and active account', function (string $identity, bool $active, array $abilities, int $status) {
    $actor = $identity === 'farmer' ? User::factory()->create()
        : AdminUser::factory()->create(['status' => $active]);

    $this->withToken($actor->createToken('test', $abilities)->plainTextToken)
        ->getJson('/api/admin/soil-problems')->assertStatus($status);
})->with([
    'farmer token' => ['farmer', true, ['admin'], 401],
    'inactive admin' => ['admin', false, ['admin'], 403],
    'wrong ability' => ['admin', true, ['frontend'], 403],
]);

test('unauthenticated soil problem requests return the application envelope', function () {
    $response = $this->getJson('/api/admin/soil-problems')->assertUnauthorized()->assertJsonPath('data', null);

    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
});

test('the soil problem gates follow existing admin and reviewer eligibility', function () {
    $admin = AdminUser::factory()->create();
    $reviewer = AdminUser::factory()->superUser()->create();
    $inactive = AdminUser::factory()->superUser()->inactive()->create();
    $farmer = User::factory()->create();

    expect(Gate::forUser($admin)->allows('manage-soil-problems'))->toBeTrue();
    expect(Gate::forUser($admin)->allows('verify-soil-problems'))->toBeFalse();
    expect(Gate::forUser($reviewer)->allows('verify-soil-problems'))->toBeTrue();
    expect(Gate::forUser($inactive)->allows('manage-soil-problems'))->toBeFalse();
    expect(Gate::forUser($inactive)->allows('verify-soil-problems'))->toBeFalse();
    expect(Gate::forUser($farmer)->allows('manage-soil-problems'))->toBeFalse();
});

test('every soil problem endpoint enforces the management gate', function (string $method, string $suffix) {
    $problem = SoilProblem::factory()->withTranslations()->create();
    $token = soilProblemAdminToken(true);
    Gate::define('manage-soil-problems', fn (): bool => false);

    $this->withToken($token)->json($method, '/api/admin/soil-problems'.str_replace('{id}', $problem->id, $suffix), soilProblemPayload())
        ->assertForbidden();

    $this->assertModelExists($problem);
})->with([
    ['GET', ''], ['POST', ''], ['GET', '/options'], ['GET', '/{id}'], ['PATCH', '/{id}'],
    ['DELETE', '/{id}'], ['PATCH', '/{id}/status'], ['PATCH', '/{id}/verification-status'],
    ['POST', '/{id}/image'], ['DELETE', '/{id}/image'],
]);

test('soil problem creation saves only the approved schema with both translations and defaults', function () {
    $response = $this->withToken(soilProblemAdminToken())->postJson('/api/admin/soil-problems', soilProblemPayload())
        ->assertCreated()->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.default_priority', 'medium')->assertJsonPath('data.sort_order', 0)
        ->assertJsonPath('data.translations.hi.name', 'उदाहरण समस्या')->assertJsonPath('pagination', null);
    $id = $response->json('data.id');

    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
    expect(Schema::getColumnListing('soil_problems'))->toHaveCount(10);
    expect(Schema::getColumnListing('soil_problem_translations'))->toHaveCount(12);
    $this->assertDatabaseHas('soil_problem_translations', ['soil_problem_id' => $id, 'locale' => 'en', 'description' => 'Example scientific text.']);
    $this->assertDatabaseCount('soil_problem_translations', 2);
});

test('soil problems accept duplicate sort order and reject duplicate slugs', function () {
    $this->withToken(soilProblemAdminToken());
    $this->postJson('/api/admin/soil-problems', soilProblemPayload(['sort_order' => 5]))->assertCreated();
    $this->postJson('/api/admin/soil-problems', soilProblemPayload(['slug' => 'second-condition', 'sort_order' => 5]))->assertCreated();

    $this->postJson('/api/admin/soil-problems', soilProblemPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('slug')
        ->assertJsonPath('errors.slug.0', 'This soil problem slug is already in use.');

    $this->assertDatabaseCount('soil_problems', 2);
});

test('soil problem validation rejects invalid controlled fields without writing', function (array $changes, string $field) {
    $response = $this->withToken(soilProblemAdminToken(true))
        ->postJson('/api/admin/soil-problems', soilProblemPayload($changes))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message', 'errors']);
    $this->assertDatabaseCount('soil_problems', 0);
})->with([
    'type' => [['problem_type' => 'invented'], 'problem_type'],
    'priority' => [['default_priority' => 'urgent'], 'default_priority'],
    'verification' => [['verification_status' => 'approved'], 'verification_status'],
    'negative order' => [['sort_order' => -1], 'sort_order'],
    'order overflow' => [['sort_order' => 65536], 'sort_order'],
    'malformed slug' => [['slug' => 'Invalid_slug'], 'slug'],
    'slug length' => [['slug' => str_repeat('a', 151)], 'slug'],
    'nonboolean activation' => [['is_active' => 'active'], 'is_active'],
    'unexpected field' => [['source_id' => 1], 'source_id'],
    'name only screenshot is not authoritative' => [['translations' => ['en' => ['name' => 'Example'], 'hi' => ['name' => 'उदाहरण']]], 'translations.en.description'],
    'missing Hindi' => [['translations' => ['en' => ['name' => 'Example', 'description' => 'Description']]], 'translations.hi'],
    'unsupported locale' => [['translations' => ['en' => ['name' => 'Example', 'description' => 'Text'], 'hi' => ['name' => 'उदाहरण', 'description' => 'विवरण'], 'fr' => ['name' => 'Example']]], 'translations'],
    'nested unexpected field' => [['translations' => ['en' => ['name' => 'Example', 'description' => 'Text', 'soil_problem_id' => 2], 'hi' => ['name' => 'उदाहरण', 'description' => 'विवरण']]], 'translations.en'],
    'unsafe HTML' => [['translations' => ['en' => ['name' => 'Example', 'description' => '<script>alert(1)</script>'], 'hi' => ['name' => 'उदाहरण', 'description' => 'विवरण']]], 'translations.en.description'],
    'short description length' => [['translations' => ['en' => ['name' => 'Example', 'description' => 'Text', 'short_description' => str_repeat('x', 501)], 'hi' => ['name' => 'उदाहरण', 'description' => 'विवरण']]], 'translations.en.short_description'],
]);

test('partial soil problem updates preserve omitted languages fields and image and allow optional clearing', function () {
    $problem = SoilProblem::factory()->withTranslations()->create(['image' => 'soil-problems/original.jpg']);
    $problem->translations()->where('locale', 'en')->update(['possible_causes' => 'Keep this', 'short_description' => 'Clear this']);

    $this->withToken(soilProblemAdminToken())->patchJson('/api/admin/soil-problems/'.$problem->id, [
        'slug' => $problem->slug, 'translations' => ['en' => ['name' => 'Changed', 'short_description' => '   ']],
    ])->assertOk()->assertJsonPath('data.translations.hi.name', 'उदाहरण समस्या')
        ->assertJsonPath('data.translations.en.possible_causes', 'Keep this')
        ->assertJsonPath('data.translations.en.short_description', null)
        ->assertJsonPath('data.image', 'soil-problems/original.jpg');

    $this->assertDatabaseCount('soil_problem_translations', 2);
    $this->assertDatabaseHas('soil_problem_translations', ['soil_problem_id' => $problem->id, 'locale' => 'en', 'name' => 'Changed', 'short_description' => null]);
});

test('existing canonical soil problem slugs stay permanent', function () {
    $problem = SoilProblem::factory()->withTranslations()->active()->create();

    $this->withToken(soilProblemAdminToken())->patchJson('/api/admin/soil-problems/'.$problem->id, ['slug' => 'new-slug'])
        ->assertUnprocessable()->assertJsonValidationErrors('slug');

    $this->assertDatabaseHas('soil_problems', ['id' => $problem->id, 'slug' => $problem->slug, 'is_active' => true]);
});

test('soil problem searches both names and slug using literal wildcards', function (string $search) {
    $problem = SoilProblem::factory()->withTranslations('Salt % condition', 'लवणीय मिट्टी')->create(['slug' => 'matching-slug']);
    SoilProblem::factory()->withTranslations('Unrelated', 'अन्य समस्या')->create();

    $this->withToken(soilProblemAdminToken())->getJson('/api/admin/soil-problems?search='.rawurlencode($search))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $problem->id);
})->with(['Salt', 'लवणीय', '%', 'matching-slug']);

test('soil problem filters compose and false active values remain filters', function (string $query, int $expected) {
    SoilProblem::factory()->withTranslations()->active()->create(['problem_type' => 'physical']);
    SoilProblem::factory()->withTranslations()->create(['problem_type' => 'water']);
    SoilProblem::factory()->withTranslations()->verified()->create(['problem_type' => 'water']);

    $this->withToken(soilProblemAdminToken())->getJson('/api/admin/soil-problems?'.$query)
        ->assertOk()->assertJsonPath('pagination.total', $expected);
})->with([
    ['problem_type=water', 2], ['verification_status=pending', 1], ['is_active=1', 1], ['is_active=true', 1],
    ['is_active=0', 2], ['is_active=false', 2], ['problem_type=water&is_active=0&verification_status=verified', 1],
]);

test('soil problem pagination orders duplicate positions by ID and omits scientific listing text', function () {
    $first = SoilProblem::factory()->withTranslations('First', 'पहला')->create(['sort_order' => 1]);
    $second = SoilProblem::factory()->withTranslations('Second', 'दूसरा')->create(['sort_order' => 1]);
    SoilProblem::factory()->withTranslations()->create(['sort_order' => 2]);

    $response = $this->withToken(soilProblemAdminToken())->getJson('/api/admin/soil-problems?per_page=1&page=2&is_active=0')
        ->assertOk()->assertJsonPath('data.0.id', $second->id)->assertJsonPath('pagination.total', 3)
        ->assertJsonMissingPath('data.0.description')->assertJsonMissingPath('data.0.translations.en.description');

    expect($first->id)->toBeLessThan($second->id);
    expect($response->json('pagination.next_page_url'))->toContain('is_active=0')->toContain('per_page=1');
});

test('invalid pagination and filters fail authoritative validation', function (string $query, string $field) {
    $this->withToken(soilProblemAdminToken())->getJson('/api/admin/soil-problems?'.$query)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([['page=0', 'page'], ['per_page=101', 'per_page'], ['is_active=invalid', 'is_active'], ['problem_type=invalid', 'problem_type']]);

test('soil problem details options and labels resolve Hindi with English fallback', function () {
    $problem = SoilProblem::factory()->withTranslations('English label', 'हिन्दी नाम')->create();

    $this->withToken(soilProblemAdminToken())->withHeader('X-Locale', 'hi')->getJson('/api/admin/soil-problems/'.$problem->id)
        ->assertOk()->assertJsonPath('data.name', 'हिन्दी नाम')->assertJsonPath('data.problem_type_label', 'भौतिक')
        ->assertJsonPath('data.is_active_label', 'निष्क्रिय');
    $this->getJson('/api/admin/soil-problems/options')->assertOk()->assertJsonCount(7, 'data.problem_types')
        ->assertJsonPath('data.problem_types.0.label', 'भौतिक')->assertJsonPath('data.can_verify', false)
        ->assertJsonCount(2, 'data.languages');
    $problem->translations()->where('locale', 'hi')->delete();

    $this->getJson('/api/admin/soil-problems/'.$problem->id)->assertOk()->assertJsonPath('data.name', 'English label');
});

test('ordinary admins cannot bypass scientific verification through CRUD or the review endpoint', function (string $method, string $suffix) {
    $problem = SoilProblem::factory()->withTranslations()->create();

    $this->withToken(soilProblemAdminToken())->json($method, '/api/admin/soil-problems'.str_replace('{id}', $problem->id, $suffix),
        soilProblemPayload(['verification_status' => 'verified', 'is_active' => true]))
        ->assertForbidden();

    $this->assertDatabaseHas('soil_problems', ['id' => $problem->id, 'verification_status' => 'pending', 'is_active' => false]);
})->with([['POST', ''], ['PATCH', '/{id}'], ['PATCH', '/{id}/verification-status']]);

test('unverified problems cannot be activated', function (string $status) {
    $problem = SoilProblem::factory()->withTranslations()->create(['verification_status' => $status]);

    $this->withToken(soilProblemAdminToken())->patchJson('/api/admin/soil-problems/'.$problem->id.'/status', ['is_active' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('is_active');

    expect($problem->fresh()->is_active)->toBeFalse();
})->with(['pending', 'rejected', 'outdated']);

test('reviewers verify separately and authorized admins can then activate and deactivate', function () {
    $problem = SoilProblem::factory()->withTranslations()->create();
    $this->withToken(soilProblemAdminToken(true))->patchJson('/api/admin/soil-problems/'.$problem->id.'/verification-status', ['verification_status' => 'verified'])
        ->assertOk()->assertJsonPath('data.verification_status', 'verified')->assertJsonPath('data.is_active', false);
    $this->withToken(soilProblemAdminToken())->patchJson('/api/admin/soil-problems/'.$problem->id.'/status', ['is_active' => true])
        ->assertOk()->assertJsonPath('data.is_active', true);
    $this->patchJson('/api/admin/soil-problems/'.$problem->id.'/status', ['is_active' => false])->assertOk();

    $this->assertDatabaseHas('soil_problems', ['id' => $problem->id, 'verification_status' => 'verified', 'is_active' => false]);
});

test('verification and activation reject incomplete scientific translations', function () {
    $problem = SoilProblem::factory()->verified()->create();

    $this->withToken(soilProblemAdminToken(true))->patchJson('/api/admin/soil-problems/'.$problem->id.'/verification-status', ['verification_status' => 'verified'])
        ->assertUnprocessable()->assertJsonValidationErrors('translations.en.name');
    $this->patchJson('/api/admin/soil-problems/'.$problem->id.'/status', ['is_active' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('translations.en.name');
    $this->patchJson('/api/admin/soil-problems/'.$problem->id.'/status', ['is_active' => false])->assertOk();

    expect($problem->fresh()->is_active)->toBeFalse();
});

test('reviewer CRUD withdrawal deactivates a problem even if the form echoes the old active value', function () {
    $problem = SoilProblem::factory()->withTranslations()->active()->create();

    $this->withToken(soilProblemAdminToken(true))->patchJson('/api/admin/soil-problems/'.$problem->id, [
        'verification_status' => 'outdated', 'is_active' => true,
    ])->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.verification_status', 'outdated');

    expect($problem->fresh()->is_active)->toBeFalse();
});

test('withdrawing scientific verification always deactivates the problem', function (string $status) {
    $problem = SoilProblem::factory()->withTranslations()->active()->create();

    $this->withToken(soilProblemAdminToken(true))->patchJson('/api/admin/soil-problems/'.$problem->id.'/verification-status', ['verification_status' => $status])
        ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.verification_status', $status);

    expect($problem->fresh()->is_active)->toBeFalse();
})->with(['pending', 'rejected', 'outdated']);

test('material scientific edits require new verification even when the old form echoes verified active', function (array $changes) {
    $problem = SoilProblem::factory()->withTranslations()->active()->create();

    $this->withToken(soilProblemAdminToken())->patchJson('/api/admin/soil-problems/'.$problem->id, [
        ...$changes, 'verification_status' => 'verified', 'is_active' => true,
    ])->assertOk()->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('soil_problems', ['id' => $problem->id, 'verification_status' => 'pending', 'is_active' => false]);
})->with([
    [['problem_type' => 'chemical']], [['default_priority' => 'high']],
    ...array_map(fn (string $field): array => [['translations' => ['en' => [$field => 'Changed scientific text.']]]], SoilProblem::TRANSLATABLE),
]);

test('sort and identical scientific values preserve verification while failed updates preserve all saved content', function () {
    $problem = SoilProblem::factory()->withTranslations()->active()->create();
    $this->withToken(soilProblemAdminToken())->patchJson('/api/admin/soil-problems/'.$problem->id, [
        'sort_order' => 5, 'translations' => ['en' => ['name' => 'Example problem']],
    ])->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.verification_status', 'verified');

    $this->patchJson('/api/admin/soil-problems/'.$problem->id, ['sort_order' => 8, 'translations' => ['en' => ['description' => null]]])
        ->assertUnprocessable()->assertJsonValidationErrors('translations.en.description');

    $this->assertDatabaseHas('soil_problems', ['id' => $problem->id, 'sort_order' => 5, 'is_active' => true]);
    $this->assertDatabaseHas('soil_problem_translations', ['soil_problem_id' => $problem->id, 'locale' => 'en', 'description' => 'Example problem description']);
});

test('soil problem deletion is guarded and legitimate deletion removes its translations', function (bool $verified, int $expected) {
    $problem = $verified ? SoilProblem::factory()->withTranslations()->verified()->create() : SoilProblem::factory()->withTranslations()->create();

    $this->withToken(soilProblemAdminToken())->deleteJson('/api/admin/soil-problems/'.$problem->id)->assertStatus($expected);

    if ($verified) {
        $this->assertModelExists($problem);
        $this->assertDatabaseCount('soil_problem_translations', 2);
    } else {
        $this->assertModelMissing($problem);
        $this->assertDatabaseCount('soil_problem_translations', 0);
    }
})->with([[true, 409], [false, 200]]);

test('soil problem management leaves existing farmer assessment history intact', function () {
    $assessment = FarmerSoilAssessment::factory()->completed()->create();
    $answer = $assessment->results()->create(['assessment_type' => 'soil_moisture', 'other_type' => 'unknown']);

    $this->withToken(soilProblemAdminToken())->postJson('/api/admin/soil-problems', soilProblemPayload())->assertCreated();

    $this->assertModelExists($assessment);
    $this->assertModelExists($answer);
    $this->assertDatabaseCount('farmer_soil_assessments', 1);
    $this->assertDatabaseCount('farmer_soil_assessment_results', 1);
});

test('soil problem listing eager loads its names without per-record translation queries', function () {
    SoilProblem::factory()->count(8)->withTranslations()->create();
    $token = soilProblemAdminToken();
    DB::enableQueryLog();

    $this->withToken($token)->getJson('/api/admin/soil-problems')->assertOk()->assertJsonCount(8, 'data');
    $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select')
        && str_contains($query['query'], 'soil_problem_translations'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1);
});
