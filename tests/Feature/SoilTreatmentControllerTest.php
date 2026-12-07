<?php

use App\Models\AdminUser;
use App\Models\Fertilizer;
use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../SoilTreatmentFixtures.php';

uses(LazilyRefreshDatabase::class);

test('treatment configuration and opening never create an empty draft', function () {
    $this->withToken(treatmentAdminToken())->withHeader('X-Locale', 'hi')
        ->getJson('/api/admin/soil-treatments/configuration')->assertOk()
        ->assertJsonCount(14, 'data.treatment_types')->assertJsonCount(13, 'data.application_timings')
        ->assertJsonPath('data.application_timings.1.requires_days', true)->assertJsonPath('data.can_verify', false)
        ->assertJsonPath('data.applicability_enabled', false);
    $this->getJson('/api/admin/soil-treatments')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/soil-treatments/statistics')->assertOk()->assertJsonPath('data.total', 0);

    $this->assertDatabaseCount('soil_treatments', 0);
});

test('treatments enforce admin identity ability active account and management gate', function (string $identity, bool $active, array $abilities, int $status) {
    $actor = $identity === 'farmer' ? User::factory()->create() : AdminUser::factory()->create(['status' => $active]);

    $this->withToken($actor->createToken('test', $abilities)->plainTextToken)
        ->getJson('/api/admin/soil-treatments')->assertStatus($status);
})->with([['farmer', true, ['admin'], 401], ['admin', false, ['admin'], 403], ['admin', true, ['frontend'], 403]]);

test('all treatment operations enforce the management permission', function (string $method, string $suffix) {
    $treatment = SoilTreatment::factory()->authored()->create();
    $token = treatmentAdminToken(true);
    Gate::define('manage-soil-treatments', fn (): bool => false);

    $this->withToken($token)->json($method, '/api/admin/soil-treatments'.str_replace('{id}', $treatment->id, $suffix),
        treatmentWritePayload($treatment))->assertForbidden();

    $this->assertModelExists($treatment);
})->with([
    ['GET', ''], ['GET', '/statistics'], ['GET', '/configuration'], ['GET', '/fertilizer-options'], ['POST', '/step-1'],
    ['GET', '/{id}'], ['GET', '/{id}/review'], ['PATCH', '/{id}/step-1'], ['PATCH', '/{id}/step-2'],
    ['PATCH', '/{id}/step-3'], ['PATCH', '/{id}/step-4'], ['POST', '/{id}/finalize'],
    ['PATCH', '/{id}/status'], ['PATCH', '/{id}/verification-status'], ['DELETE', '/{id}'],
]);

test('the five treatment tables have only approved columns and first save returns progress', function () {
    $response = $this->withToken(treatmentAdminToken())->postJson('/api/admin/soil-treatments/step-1', treatmentBasicPayload())
        ->assertCreated()->assertJsonPath('data.setup_status', 'draft')->assertJsonPath('data.completed_step', 1)
        ->assertJsonPath('data.next_step', 2)->assertJsonPath('data.is_active', false)->assertJsonPath('data.name', 'example-treatment');
    $columns = array_map(fn (string $table): int => count(Schema::getColumnListing($table)),
        ['soil_treatments', 'soil_treatment_translations', 'soil_treatment_images', 'soil_problem_treatments', 'soil_treatment_fertilizers']);

    expect($columns)->toBe([15, 12, 6, 11, 4]);
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
    expect($response->json('data.expected_updated_at'))->toMatch('/\.\d{6}Z$/D');
    $this->assertDatabaseCount('soil_treatments', 1);
});

test('new drafts persist each step resume and finalize the same header without duplicate records', function () {
    $this->withToken(treatmentAdminToken());
    $id = $this->postJson('/api/admin/soil-treatments/step-1', treatmentBasicPayload())->assertCreated()->json('data.id');
    $treatment = SoilTreatment::findOrFail($id);
    $this->patchJson('/api/admin/soil-treatments/'.$id.'/step-2', treatmentWritePayload($treatment))
        ->assertOk()->assertJsonPath('data.completed_step', 2)->assertJsonCount(0, 'data.images');
    $this->patchJson('/api/admin/soil-treatments/'.$id.'/step-3', treatmentWritePayload($treatment, ['translations' => treatmentTranslations()]))
        ->assertOk()->assertJsonPath('data.completed_step', 3);
    $this->getJson('/api/admin/soil-treatments/'.$id)->assertOk()->assertJsonPath('data.next_step', 4)
        ->assertJsonPath('data.translations.hi.name', 'उदाहरण उपचार');
    $this->patchJson('/api/admin/soil-treatments/'.$id.'/step-1', treatmentWritePayload($treatment, ['sort_order' => 3]))
        ->assertOk()->assertJsonPath('data.completed_step', 3)->assertJsonPath('data.translations.hi.name', 'उदाहरण उपचार');
    $this->patchJson('/api/admin/soil-treatments/'.$id.'/step-4', treatmentWritePayload($treatment, ['problem_mappings' => [], 'fertilizer_ids' => []]))
        ->assertOk()->assertJsonPath('data.completed_step', 4)->assertJsonPath('data.next_step', 5);
    $this->getJson('/api/admin/soil-treatments/'.$id.'/review')->assertOk()->assertJsonPath('data.can_finalize', true);
    $finalize = treatmentWritePayload($treatment);
    $this->postJson('/api/admin/soil-treatments/'.$id.'/finalize', $finalize)->assertOk()
        ->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.completed_step', 5)
        ->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.is_active', false);
    $stamp = $treatment->fresh()->updated_at->toISOString();
    $this->postJson('/api/admin/soil-treatments/'.$id.'/finalize', $finalize)->assertOk()->assertJsonPath('data.expected_updated_at', $stamp);

    $this->assertDatabaseCount('soil_treatments', 1);
    $this->assertDatabaseCount('soil_treatment_translations', 2);
});

test('drafts cannot skip steps or complete unfinished setup', function () {
    $treatment = SoilTreatment::factory()->create();
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-3',
        treatmentWritePayload($treatment, ['translations' => treatmentTranslations()]))->assertConflict();
    $this->postJson('/api/admin/soil-treatments/'.$treatment->id.'/finalize', treatmentWritePayload($treatment))
        ->assertUnprocessable()->assertJsonValidationErrors('completed_step');

    $this->assertDatabaseHas('soil_treatments', ['id' => $treatment->id, 'completed_step' => 1, 'setup_status' => 'draft']);
    $this->assertDatabaseCount('soil_treatment_translations', 0);
});

test('stale and missing version tokens cannot overwrite newer treatment data', function () {
    $treatment = SoilTreatment::factory()->create();
    $old = treatmentWritePayload($treatment, ['sort_order' => 9]);
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', treatmentWritePayload($treatment, ['sort_order' => 2]))->assertOk();

    $response = $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', $old)->assertConflict();
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', ['sort_order' => 8])->assertUnprocessable()->assertJsonValidationErrors('expected_updated_at');
    $this->assertDatabaseHas('soil_treatments', ['id' => $treatment->id, 'sort_order' => 2]);
});

test('relative timing validates positive integral days and nonrelative timing clears irrelevant days', function () {
    $this->withToken(treatmentAdminToken());
    foreach (SoilTreatment::RELATIVE_TIMINGS as $timing) {
        $this->postJson('/api/admin/soil-treatments/step-1', treatmentBasicPayload(['application_timing' => $timing]))
            ->assertUnprocessable()->assertJsonValidationErrors('application_days');
    }
    $id = $this->postJson('/api/admin/soil-treatments/step-1', treatmentBasicPayload(['application_timing' => 'after_sowing', 'application_days' => 5]))
        ->assertCreated()->assertJsonPath('data.formatted_timing_label', '5 days after sowing.')->json('data.id');
    $treatment = SoilTreatment::findOrFail($id);
    $this->withHeader('X-Locale', 'hi')->getJson('/api/admin/soil-treatments/'.$id)->assertOk()->assertJsonPath('data.formatted_timing_label', 'बुवाई के 5 दिन बाद।');
    $this->patchJson('/api/admin/soil-treatments/'.$id.'/step-1', treatmentWritePayload($treatment, ['application_timing' => 'condition_based', 'application_days' => 0]))
        ->assertOk()->assertJsonPath('data.application_days', null);

    expect($treatment->fresh()->application_days)->toBeNull();
});

test('relative timing labels use the singular day and preserve Hindi formatting', function () {
    $treatment = SoilTreatment::factory()->create(['application_timing' => 'after_sowing', 'application_days' => 1]);

    $this->withToken(treatmentAdminToken())->getJson('/api/admin/soil-treatments/'.$treatment->id)
        ->assertOk()->assertJsonPath('data.formatted_timing_label', '1 day after sowing.');
    $this->withHeader('X-Locale', 'hi')->getJson('/api/admin/soil-treatments/'.$treatment->id)
        ->assertOk()->assertJsonPath('data.formatted_timing_label', 'बुवाई के 1 दिन बाद।');
});

test('catalog treatment categories and timing windows can be edited with localized labels and null days', function (string $locale, array $typeLabels, array $timingLabels) {
    $this->withToken(treatmentAdminToken())->withHeader('X-Locale', $locale);
    $configuration = $this->getJson('/api/admin/soil-treatments/configuration')->assertOk()->json('data');
    $windows = array_keys($timingLabels);
    $position = 0;

    foreach ($typeLabels as $type => $label) {
        $timing = $windows[$position % count($windows)];
        $slug = 'catalog-treatment-'.$position++;
        $this->postJson('/api/admin/soil-treatments/step-1', treatmentBasicPayload([
            'slug' => $slug, 'treatment_type' => $type, 'application_timing' => $timing, 'application_days' => null,
        ]))->assertCreated()->assertJsonPath('data.treatment_type_label', $label)
            ->assertJsonPath('data.application_timing', $timing)->assertJsonPath('data.application_days', null)
            ->assertJsonPath('data.application_timing_label', $timingLabels[$timing])
            ->assertJsonPath('data.formatted_timing_label', $timingLabels[$timing]);
        $this->assertDatabaseHas('soil_treatments', ['slug' => $slug, 'treatment_type' => $type,
            'application_timing' => $timing, 'application_days' => null, 'is_active' => false]);
    }
    foreach ($timingLabels as $timing => $label) {
        expect(collect($configuration['application_timings'])->firstWhere('value', $timing))
            ->toBe(['value' => $timing, 'label' => $label, 'requires_days' => false]);
    }
})->with([
    'English' => ['en', ['chemical' => 'Chemical', 'water_management' => 'Water Management', 'cultural' => 'Cultural Practices', 'remediation' => 'Remediation'],
        ['pre_sowing' => 'Pre-sowing Window', 'between_crops' => 'Between Crops', 'post_harvest' => 'Post-harvest Window']],
    'Hindi' => ['hi', ['chemical' => 'रासायनिक', 'water_management' => 'जल प्रबंधन', 'cultural' => 'कृषि पद्धतियाँ', 'remediation' => 'मृदा सुधार'],
        ['pre_sowing' => 'बुवाई पूर्व अवधि', 'between_crops' => 'फसलों के बीच', 'post_harvest' => 'कटाई पश्चात अवधि']],
]);

test('invalid step one data never creates a draft', function (array $input, string $field) {
    $this->withToken(treatmentAdminToken())->postJson('/api/admin/soil-treatments/step-1', treatmentBasicPayload($input))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('soil_treatments', 0);
})->with([
    [['treatment_type' => 'unsupported'], 'treatment_type'], [['treatment_type' => 'water'], 'treatment_type'],
    [['application_timing' => 'tomorrow'], 'application_timing'], [['sort_order' => -1], 'sort_order'],
    [['sort_order' => 65536], 'sort_order'], [['setup_status' => 'completed'], 'setup_status'],
    [['completed_step' => 5], 'completed_step'], [['is_active' => true], 'is_active'],
    [['source_id' => 2], 'source_id'], [['slug' => 'Bad_Slug'], 'slug'],
    [['application_timing' => 'after_sowing', 'application_days' => 0], 'application_days'],
    [['application_timing' => 'before_sowing', 'application_days' => null], 'application_days'],
    [['application_timing' => 'after_sowing', 'application_days' => -1], 'application_days'],
    [['application_timing' => 'after_sowing', 'application_days' => 1.5], 'application_days'],
    [['application_timing' => 'after_sowing', 'application_days' => 65536], 'application_days'],
]);

test('completed records can edit any data step and stay completed and active without losing other sections', function (int $step, array $changes) {
    $treatment = SoilTreatment::factory()->published()->create();
    $before = $treatment->updated_at->toISOString();
    $this->withToken(treatmentAdminToken())->getJson('/api/admin/soil-treatments/'.$treatment->id)->assertOk()->assertJsonPath('data.setup_status', 'completed');
    expect($treatment->fresh()->updated_at->toISOString())->toBe($before);

    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-'.$step, treatmentWritePayload($treatment, $changes))
        ->assertOk()->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.completed_step', 5)
        ->assertJsonPath('data.is_active', true)->assertJsonPath('data.requested_is_active', true)->assertJsonPath('data.verification_status', 'verified');

    $this->assertDatabaseCount('soil_treatment_translations', 2);
})->with([[1, ['sort_order' => 7]], [2, []], [3, ['translations' => ['en' => ['name' => 'Example treatment']]]], [4, []]]);

test('a completed treatment left below step five is repaired with every step complete and the database refuses that state again', function () {
    $treatment = SoilTreatment::factory()->published()->create();
    $draft = SoilTreatment::factory()->authored()->create(['completed_step' => 3]);
    $migration = require database_path('migrations/2026_12_07_040837_enforce_soil_treatment_completed_step.php');
    $migration->down();
    DB::table('soil_treatments')->where('id', $treatment->id)->update(['completed_step' => 1]);
    $updatedAt = DB::table('soil_treatments')->where('id', $treatment->id)->value('updated_at');
    $this->withToken(treatmentAdminToken())->getJson('/api/admin/soil-treatments/'.$treatment->id.'/review')->assertOk()
        ->assertJsonPath('data.can_finalize', false)->assertJsonPath('data.validation_issues.completed_step.0', __('soil_treatments.validation.incomplete'));

    $migration->up();

    $this->assertDatabaseHas('soil_treatments', ['id' => $treatment->id, 'setup_status' => 'completed', 'completed_step' => 5, 'updated_at' => $updatedAt]);
    $this->assertDatabaseHas('soil_treatments', ['id' => $draft->id, 'setup_status' => 'draft', 'completed_step' => 3]);
    $this->getJson('/api/admin/soil-treatments/'.$treatment->id.'/review')->assertOk()
        ->assertJsonPath('data.completed_step', 5)->assertJsonPath('data.can_finalize', true)->assertJsonMissingPath('data.validation_issues.completed_step');
    expect(fn () => DB::table('soil_treatments')->where('id', $treatment->id)->update(['completed_step' => 1]))->toThrow(QueryException::class)
        ->and(fn () => SoilTreatment::factory()->create(['setup_status' => 'completed', 'completed_step' => 4]))->toThrow(QueryException::class);
});

test('material treatment edits invalidate verification and clear an obsolete activation request', function (int $step, array $changes) {
    $treatment = SoilTreatment::factory()->published()->create();

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-'.$step, treatmentWritePayload($treatment, $changes))
        ->assertOk()->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.requested_is_active', false)
        ->assertJsonPath('data.is_active', false)->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.completed_step', 5);
})->with([
    [1, ['application_timing' => 'after_sowing', 'application_days' => 2]],
    [1, ['requires_soil_test' => true]], [1, ['requires_expert_review' => true]], [1, ['treatment_type' => 'physical']],
    [3, ['translations' => ['en' => ['application_guidance' => 'Changed scientific guidance.']]]],
]);

test('the activation switch on a completed treatment takes effect without reopening setup', function () {
    $treatment = SoilTreatment::factory()->completed()->create(['verification_status' => 'verified']);

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', treatmentWritePayload($treatment, ['requested_is_active' => true]))
        ->assertOk()->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.completed_step', 5)
        ->assertJsonPath('data.requested_is_active', true)->assertJsonPath('data.is_active', true);
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', treatmentWritePayload($treatment, ['requested_is_active' => false]))
        ->assertOk()->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.requested_is_active', false)->assertJsonPath('data.is_active', false);
});

test('a completed treatment cannot be switched on from a step before it is verified', function () {
    $treatment = SoilTreatment::factory()->completed()->create();
    $before = $treatment->updated_at->toISOString();

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', treatmentWritePayload($treatment, ['requested_is_active' => true]))
        ->assertUnprocessable()->assertJsonValidationErrors('requested_is_active');

    $fresh = $treatment->fresh();
    expect($fresh->updated_at->toISOString())->toBe($before)
        ->and($fresh->setup_status)->toBe('completed')->and($fresh->is_active)->toBeFalse()->and($fresh->requested_is_active)->toBeFalse();
});

test('translated updates preserve omitted languages and fields and reject missing scientific text', function () {
    $treatment = SoilTreatment::factory()->authored()->create();
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-3', treatmentWritePayload($treatment, [
        'translations' => ['en' => ['benefits' => 'Example benefit', 'short_description' => '  ']],
    ]))->assertOk()->assertJsonPath('data.translations.hi.name', 'उदाहरण उपचार')->assertJsonPath('data.translations.en.short_description', null);
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-3', treatmentWritePayload($treatment, ['translations' => ['en' => ['description' => null]]]))
        ->assertUnprocessable()->assertJsonValidationErrors('translations.en.description');

    $this->assertDatabaseCount('soil_treatment_translations', 2);
    $this->assertDatabaseHas('soil_treatment_translations', ['soil_treatment_id' => $treatment->id, 'locale' => 'en', 'benefits' => 'Example benefit']);
});

test('new translation saves require both languages and reject unsupported locales or executable HTML', function (array $translations, string $field) {
    $treatment = SoilTreatment::factory()->create(['completed_step' => 2]);

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-3',
        treatmentWritePayload($treatment, ['translations' => $translations]))->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('soil_treatment_translations', 0);
    expect($treatment->fresh()->completed_step)->toBe(2);
})->with([
    [['en' => ['name' => 'Example', 'description' => 'Text']], 'translations.hi.name'],
    [['en' => ['name' => 'Example'], 'hi' => ['name' => 'उदाहरण']], 'translations.en.description'],
    [['en' => ['name' => 'Example', 'description' => 'Text'], 'fr' => ['name' => 'French']], 'translations'],
    [['en' => ['name' => 'Example', 'description' => '<script>alert(1)</script>'], 'hi' => ['name' => 'उदाहरण', 'description' => 'विवरण']], 'translations.en.description'],
]);

test('ordinary admins cannot approve treatments or mappings and reviewers cannot approve incomplete setup', function () {
    $treatment = SoilTreatment::factory()->create();
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/verification-status',
        treatmentWritePayload($treatment, ['verification_status' => 'verified']))->assertForbidden();
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', treatmentWritePayload($treatment, ['verification_status' => 'verified']))
        ->assertForbidden();
    $this->withToken(treatmentAdminToken(true))->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/verification-status',
        treatmentWritePayload($treatment, ['verification_status' => 'verified']))->assertUnprocessable()->assertJsonValidationErrors('completed_step');

    expect($treatment->fresh()->verification_status)->toBe('pending');
});

test('completion and verification remain separate and activation requires both', function () {
    $treatment = SoilTreatment::factory()->authored()->create(['requested_is_active' => true]);
    $this->withToken(treatmentAdminToken())->postJson('/api/admin/soil-treatments/'.$treatment->id.'/finalize', treatmentWritePayload($treatment))
        ->assertUnprocessable()->assertJsonValidationErrors('requested_is_active');
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/status', treatmentWritePayload($treatment, ['is_active' => true]))
        ->assertUnprocessable();
    $this->withToken(treatmentAdminToken(true))->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/verification-status', treatmentWritePayload($treatment, ['verification_status' => 'verified']))
        ->assertOk()->assertJsonPath('data.is_active', false);
    $this->postJson('/api/admin/soil-treatments/'.$treatment->id.'/finalize', treatmentWritePayload($treatment))
        ->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.completed_step', 5);
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/status', treatmentWritePayload($treatment, ['is_active' => false]))
        ->assertOk()->assertJsonPath('data.requested_is_active', false)->assertJsonPath('data.setup_status', 'completed');

    expect($treatment->fresh()->is_active)->toBeFalse();
});

test('withdrawing review deactivates a published treatment without changing completion', function (string $status) {
    $treatment = SoilTreatment::factory()->published()->create();

    $this->withToken(treatmentAdminToken(true))->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/verification-status',
        treatmentWritePayload($treatment, ['verification_status' => $status]))->assertOk()
        ->assertJsonPath('data.is_active', false)->assertJsonPath('data.requested_is_active', false)->assertJsonPath('data.setup_status', 'completed');

    expect($treatment->fresh()->verification_status)->toBe($status);
})->with(['pending', 'rejected', 'outdated']);

test('relations save mappings in place and preserve omitted relationship sets', function () {
    $treatment = SoilTreatment::factory()->authored()->create();
    $problem = SoilProblem::factory()->withTranslations()->create();
    $fertilizer = treatmentEligibleFertilizer();
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, [
        'problem_mappings' => [['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected']]],
        'fertilizer_ids' => [$fertilizer->id],
    ]))->assertOk()->assertJsonCount(1, 'data.fertilizers');
    $mapping = $treatment->problemTreatments()->sole();

    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, [
        'problem_mappings' => [['soil_problem_id' => $problem->id, 'allowed_evidence' => ['reported', 'suspected'], 'sort_order' => 2]],
    ]))->assertOk()->assertJsonPath('data.problem_mappings.0.id', $mapping->id)->assertJsonCount(1, 'data.fertilizers');
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, ['problem_mappings' => [], 'fertilizer_ids' => []]))
        ->assertOk()->assertJsonCount(0, 'data.problem_mappings')->assertJsonCount(0, 'data.fertilizers');

    $this->assertDatabaseCount('soil_problem_treatments', 0);
    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
});

test('mappings can share or repeat an evidence type when saving relations and finalizing', function () {
    $treatment = SoilTreatment::factory()->authored()->create();
    $problems = SoilProblem::factory()->withTranslations()->count(3)->create();

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, [
        'problem_mappings' => [
            ['soil_problem_id' => $problems[0]->id, 'allowed_evidence' => ['lab_supported']],
            ['soil_problem_id' => $problems[1]->id, 'allowed_evidence' => ['lab_supported']],
            ['soil_problem_id' => $problems[2]->id, 'allowed_evidence' => ['lab_supported', 'lab_supported']],
        ],
    ]))->assertOk()->assertJsonCount(3, 'data.problem_mappings');
    $this->postJson('/api/admin/soil-treatments/'.$treatment->id.'/finalize', treatmentWritePayload($treatment))
        ->assertOk()->assertJsonPath('data.setup_status', 'completed');

    $this->assertDatabaseCount('soil_problem_treatments', 3);
});

test('invalid relationships cannot advance progress or change either relationship collection', function (array $changes, string $field) {
    $treatment = SoilTreatment::factory()->authored()->create();
    $problem = SoilProblem::factory()->withTranslations()->create();
    $mapping = $treatment->problemTreatments()->create(['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected']]);
    $fertilizer = treatmentEligibleFertilizer();
    $treatment->fertilizers()->attach($fertilizer->id);
    $before = $treatment->updated_at->toISOString();

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, $changes))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertModelExists($mapping);
    $this->assertDatabaseHas('soil_treatment_fertilizers', ['soil_treatment_id' => $treatment->id, 'fertilizer_id' => $fertilizer->id]);
    expect($treatment->fresh()->updated_at->toISOString())->toBe($before);
})->with([
    [['fertilizer_ids' => [999999]], 'fertilizer_ids'],
    [['problem_mappings' => [['soil_problem_id' => 999999, 'allowed_evidence' => ['suspected']]]], 'problem_mappings'],
    [['problem_mappings' => [['soil_problem_id' => 1, 'allowed_evidence' => []]]], 'problem_mappings.0.allowed_evidence'],
    [['problem_mappings' => [['soil_problem_id' => 1, 'allowed_evidence' => ['invented']]]], 'problem_mappings.0.allowed_evidence.0'],
    [['problem_mappings' => [['soil_problem_id' => 1, 'allowed_evidence' => ['suspected'], 'applicability_conditions' => ['match' => 'all']]]], 'problem_mappings.0.applicability_conditions'],
]);

test('new fertilizer selections require eligibility but inactive existing references remain explicit', function () {
    $treatment = SoilTreatment::factory()->authored()->create();
    $fertilizer = treatmentEligibleFertilizer();
    $treatment->fertilizers()->attach($fertilizer->id);
    $fertilizer->is_active = false;
    $fertilizer->save();
    $other = Fertilizer::factory()->create();
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4',
        treatmentWritePayload($treatment, ['fertilizer_ids' => [$fertilizer->id]]))->assertOk()->assertJsonPath('data.fertilizers.0.is_eligible', false);
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, ['fertilizer_ids' => [$other->id]]))
        ->assertUnprocessable()->assertJsonValidationErrors('fertilizer_ids');

    $this->assertDatabaseHas('soil_treatment_fertilizers', ['soil_treatment_id' => $treatment->id, 'fertilizer_id' => $fertilizer->id]);
});

test('fertilizer choices expose both names and eligibility without duplicating the fertilizer master', function () {
    $eligible = treatmentEligibleFertilizer();
    $eligible->translations()->where('locale', 'hi')->update(['name' => 'चयन उर्वरक']);
    Fertilizer::factory()->create();

    $this->withToken(treatmentAdminToken())->getJson('/api/admin/soil-treatments/fertilizer-options?search='.rawurlencode('चयन'))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $eligible->id)
        ->assertJsonPath('data.0.name_hi', 'चयन उर्वरक')->assertJsonPath('data.0.is_eligible', true)->assertJsonPath('pagination.total', 1);

    $this->assertDatabaseCount('fertilizers', 2);
});

test('mapping publication is independently authorized and ineffective under a draft parent', function () {
    $treatment = SoilTreatment::factory()->authored()->create();
    $problem = SoilProblem::factory()->withTranslations()->active()->create();
    $payload = ['problem_mappings' => [['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected'], 'verification_status' => 'verified', 'is_active' => true]]];
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, $payload))->assertForbidden();
    $this->assertDatabaseCount('soil_problem_treatments', 0);
    $this->withToken(treatmentAdminToken(true))->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, $payload))
        ->assertOk()->assertJsonPath('data.problem_mappings.0.publication_eligible', false);
    $mappingId = $treatment->problemTreatments()->sole()->id;
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/verification-status', treatmentWritePayload($treatment, ['verification_status' => 'verified']))->assertOk();
    $this->postJson('/api/admin/soil-treatments/'.$treatment->id.'/finalize', treatmentWritePayload($treatment))->assertOk();
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/status', treatmentWritePayload($treatment, ['is_active' => true]))
        ->assertOk()->assertJsonPath('data.problem_mappings.0.publication_eligible', true);
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, [
        'problem_mappings' => [['soil_problem_id' => $problem->id, 'allowed_evidence' => ['lab_supported']]],
    ]))->assertOk()->assertJsonPath('data.problem_mappings.0.id', $mappingId)
        ->assertJsonPath('data.problem_mappings.0.verification_status', 'pending')->assertJsonPath('data.problem_mappings.0.is_active', false);
});

test('a failed pivot write rolls back mapping changes as well as workflow progress', function () {
    $treatment = SoilTreatment::factory()->authored()->create(['completed_step' => 3]);
    $problem = SoilProblem::factory()->withTranslations()->create();
    $fertilizer = treatmentEligibleFertilizer();
    $before = $treatment->updated_at->toISOString();
    Event::listen('eloquent.saved: '.SoilProblemTreatment::class, function (): void {
        throw new RuntimeException('Simulated relation failure.');
    });

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, [
        'problem_mappings' => [['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected']]],
        'fertilizer_ids' => [$fertilizer->id],
    ]))->assertInternalServerError();

    $this->assertDatabaseCount('soil_problem_treatments', 0);
    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
    expect($treatment->fresh()->updated_at->toISOString())->toBe($before);
    expect($treatment->fresh()->completed_step)->toBe(3);
});

test('scientific re-verification is logged once after a successful state change', function () {
    $treatment = SoilTreatment::factory()->published()->create();
    $token = treatmentAdminToken();
    Log::spy();

    $this->withToken($token)->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-1', treatmentWritePayload($treatment, ['requires_soil_test' => true]))
        ->assertOk()->assertJsonPath('data.verification_status', 'pending');

    Log::shouldHaveReceived('info')->once()->with('Soil treatment verification changed.', Mockery::on(
        fn (array $context): bool => $context['soil_treatment_id'] === $treatment->id && $context['from'] === 'verified' && $context['to'] === 'pending',
    ));
});

test('duplicate problem and fertilizer IDs are rejected without updating relations', function (bool $problems) {
    $treatment = SoilTreatment::factory()->authored()->create();
    $problem = SoilProblem::factory()->withTranslations()->create();
    $fertilizer = treatmentEligibleFertilizer();
    $changes = $problems ? ['problem_mappings' => [
        ['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected']],
        ['soil_problem_id' => $problem->id, 'allowed_evidence' => ['reported']],
    ]] : ['fertilizer_ids' => [$fertilizer->id, $fertilizer->id]];

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, $changes))
        ->assertUnprocessable();

    $this->assertDatabaseCount('soil_problem_treatments', 0);
    $this->assertDatabaseCount('soil_treatment_fertilizers', 0);
})->with([true, false]);

test('reviewed mappings cannot be silently removed from the submitted manifest', function () {
    $treatment = SoilTreatment::factory()->authored()->create();
    $problem = SoilProblem::factory()->withTranslations()->active()->create();
    $mapping = $treatment->problemTreatments()->create(['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected']]);
    $mapping->verification_status = 'verified';
    $mapping->save();

    $this->withToken(treatmentAdminToken(true))->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-4', treatmentWritePayload($treatment, ['problem_mappings' => []]))
        ->assertConflict();

    $this->assertModelExists($mapping);
});

test('finalization revalidates persisted translations and publication eligibility of linked fertilizers', function () {
    $treatment = SoilTreatment::factory()->authored()->create(['verification_status' => 'verified', 'requested_is_active' => true]);
    $fertilizer = treatmentEligibleFertilizer();
    $treatment->fertilizers()->attach($fertilizer->id);
    $fertilizer->is_active = false;
    $fertilizer->save();
    $this->withToken(treatmentAdminToken())->postJson('/api/admin/soil-treatments/'.$treatment->id.'/finalize', treatmentWritePayload($treatment))
        ->assertUnprocessable()->assertJsonValidationErrors('fertilizer_ids');
    $treatment->translations()->where('locale', 'hi')->delete();
    $this->postJson('/api/admin/soil-treatments/'.$treatment->id.'/finalize', treatmentWritePayload($treatment))
        ->assertUnprocessable()->assertJsonValidationErrors('translations.hi.name');

    expect($treatment->fresh()->setup_status)->toBe('draft');
});

test('listing searches drafts and both languages filters and paginates with stable duplicate positions', function () {
    $first = SoilTreatment::factory()->authored()->create(['sort_order' => 1]);
    $second = SoilTreatment::factory()->authored()->create(['sort_order' => 1]);
    SoilTreatment::factory()->create(['slug' => 'untranslated-draft', 'sort_order' => 2]);
    $this->withToken(treatmentAdminToken())->getJson('/api/admin/soil-treatments?search='.rawurlencode('उदाहरण'))
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.translations');
    $this->getJson('/api/admin/soil-treatments?search=untranslated')->assertOk()->assertJsonPath('data.0.name', 'untranslated-draft');
    $this->getJson('/api/admin/soil-treatments?setup_status=draft&is_active=false&treatment_type=organic&application_timing=condition_based&verification_status=pending&per_page=1&page=2')
        ->assertOk()->assertJsonPath('data.0.id', $second->id)->assertJsonPath('pagination.total', 3);

    expect($first->id)->toBeLessThan($second->id);
});

test('global statistics count actual states and exclude inconsistent active records', function () {
    SoilTreatment::factory()->create();
    SoilTreatment::factory()->completed()->create(['verification_status' => 'outdated']);
    SoilTreatment::factory()->published()->create();
    SoilTreatment::factory()->create(['verification_status' => 'verified', 'is_active' => true]);
    SoilTreatment::factory()->create(['verification_status' => 'rejected']);

    $this->withToken(treatmentAdminToken())->getJson('/api/admin/soil-treatments/statistics?per_page=1&setup_status=draft')
        ->assertOk()->assertJsonPath('data.total', 5)->assertJsonPath('data.active', 1)
        ->assertJsonPath('data.verified', 2)->assertJsonPath('data.pending', 1)->assertJsonPath('data.rejected', 1)
        ->assertJsonPath('data.outdated', 1)->assertJsonPath('data.draft', 3)->assertJsonPath('data.completed', 2);
});

test('eligible drafts delete pending relationships while completed or reviewed treatments are protected', function () {
    $draft = SoilTreatment::factory()->authored()->create();
    $problem = SoilProblem::factory()->withTranslations()->create();
    $draft->problemTreatments()->create(['soil_problem_id' => $problem->id, 'allowed_evidence' => ['suspected']]);
    $completed = SoilTreatment::factory()->completed()->create();
    $this->withToken(treatmentAdminToken())->deleteJson('/api/admin/soil-treatments/'.$draft->id, treatmentWritePayload($draft))->assertOk();
    $this->deleteJson('/api/admin/soil-treatments/'.$completed->id, treatmentWritePayload($completed))->assertConflict();

    $this->assertModelMissing($draft);
    $this->assertModelExists($completed);
    $this->assertModelExists($problem);
    $this->assertDatabaseCount('soil_problem_treatments', 0);
});
