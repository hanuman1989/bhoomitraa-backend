<?php

use App\Models\AdminUser;
use App\Models\KnowledgeSource;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblemRule;
use App\Models\User;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilProblemRules\RuleExpressionFormatter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilProblemRuleFixtures.php';

// Authorization

test('soil problem rules require an active admin token with the admin ability', function (string $identity, bool $active, array $abilities, int $status) {
    $actor = $identity === 'farmer' ? User::factory()->create() : AdminUser::factory()->create(['status' => $active]);

    $this->withToken($actor->createToken('test', $abilities)->plainTextToken)->getJson(SOIL_PROBLEM_RULES_URL)->assertStatus($status);
})->with([
    'farmer token' => ['farmer', true, ['admin'], 401],
    'inactive admin' => ['admin', false, ['admin'], 403],
    'wrong ability' => ['admin', true, ['frontend'], 403],
]);

test('the rule gates follow the existing admin and reviewer eligibility', function () {
    expect(Gate::forUser(AdminUser::factory()->create())->allows('manage-soil-problem-rules'))->toBeTrue()
        ->and(Gate::forUser(AdminUser::factory()->create())->allows('verify-soil-problem-rules'))->toBeFalse()
        ->and(Gate::forUser(AdminUser::factory()->superUser()->create())->allows('verify-soil-problem-rules'))->toBeTrue()
        ->and(Gate::forUser(AdminUser::factory()->superUser()->inactive()->create())->allows('manage-soil-problem-rules'))->toBeFalse()
        ->and(Gate::forUser(User::factory()->create())->allows('manage-soil-problem-rules'))->toBeFalse();
});

test('an admin without the verify ability cannot verify activate or run bulk actions', function (string $suffix, array $payload) {
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [ruleOption('soil_problems', 'Hard Soil')]]]));

    $this->withToken(ruleAdminToken())->postJson(SOIL_PROBLEM_RULES_URL.str_replace('{id}', $rule->id, $suffix), $payload)->assertForbidden();

    expect($rule->fresh()->verification_status)->toBe('pending');
})->with([
    'verification' => ['/{id}/verification', ['status' => 'verified']],
    'activation' => ['/{id}/activation', ['is_active' => true]],
    'bulk' => ['/bulk', ['action' => 'verify', 'ids' => [1]]],
]);

test('every rule endpoint enforces the management gate', function (string $method, string $suffix) {
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [ruleOption('soil_problems', 'Hard Soil')]]]));
    $token = ruleAdminToken(true);
    Gate::define('manage-soil-problem-rules', fn (): bool => false);

    $this->withToken($token)->json($method, SOIL_PROBLEM_RULES_URL.str_replace('{id}', $rule->id, $suffix))->assertForbidden();
})->with([
    ['GET', ''], ['POST', ''], ['GET', '/builder-options'], ['GET', '/coverage'], ['GET', '/{id}'], ['PUT', '/{id}'],
    ['DELETE', '/{id}'], ['POST', '/{id}/verification'], ['POST', '/{id}/activation'], ['POST', '/bulk'],
]);

// Create and validation

test('a new rule is pending and inactive, keeps its arrangement and derives its input type', function () {
    $options = ruleOptions();
    $problem = ruleProblem();
    $source = KnowledgeSource::factory()->active()->create(['title' => 'RBSE Class 11 Krishi Vigyan']);
    $conditions = ruleConditions('all', [['all', [$options['hard']]], ['any', [$options['runoff'], $options['hardpan']]]]);

    $response = $this->withToken(ruleAdminToken())->postJson(SOIL_PROBLEM_RULES_URL, rulePayload($problem, $conditions, [
        'input_type' => 'soil_test', 'source_id' => $source->id, 'source_reference' => 'Soil chapter, pp. 21–36',
    ]))->assertCreated();

    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message'])
        ->and($response->json('data.verification_status'))->toBe('pending')
        ->and($response->json('data.is_active'))->toBeFalse()
        ->and($response->json('data.input_type'))->toBe('assessment')
        ->and($response->json('data.input_type_label'))->toBe('Soil Assessment')
        ->and($response->json('data.conditions'))->toBe($conditions)
        ->and($response->json('data.expression.en'))->toBe('Hard Soil AND (Surface Runoff OR Subsoil Hardpan)')
        ->and($response->json('data.expression.hi'))->toBe('कठोर मिट्टी और (पानी सतह पर बह जाता है या मिट्टी के नीचे कठोर परत)')
        ->and($response->json('data.groups.1.conditions.0'))->toMatchArray(['soil_assessment_type_id' => $options['runoff']->id,
            'category_key' => 'water_behavior', 'category_label' => 'Water Behaviour', 'name' => 'Surface Runoff', 'is_active' => true])
        ->and($response->json('data.soil_problem'))->toMatchArray(['id' => $problem->id, 'name' => 'Soil Compaction', 'name_hi' => 'मिट्टी का संघनन', 'type' => 'physical'])
        ->and($response->json('data.source'))->toMatchArray(['id' => $source->id, 'title' => 'RBSE Class 11 Krishi Vigyan'])
        ->and($response->json('data.evidence_label_hi'))->toBe('संदिग्ध')
        ->and($response->json('data.permissions'))->toMatchArray(['can_edit' => true, 'can_delete' => true, 'can_verify' => false, 'can_activate' => false]);
    expect(Schema::getColumnListing('soil_problem_rules'))->toHaveCount(11);
    $this->assertDatabaseHas('soil_problem_rules', ['id' => $response->json('data.id'), 'input_type' => 'assessment', 'source_reference' => 'Soil chapter, pp. 21–36']);
});

test('the rule shape is validated with field keys pointing at the exact group or condition', function (Closure $conditions, string $key) {
    $options = ruleOptions();

    $this->withToken(ruleAdminToken())->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), $conditions($options)))
        ->assertUnprocessable()->assertJsonValidationErrors([$key]);

    $this->assertDatabaseCount('soil_problem_rules', 0);
})->with([
    'no groups' => [fn (): array => ['match' => 'all', 'groups' => []], 'conditions.groups'],
    'empty group' => [fn (): array => ['match' => 'all', 'groups' => [['match' => 'all', 'conditions' => []]]], 'conditions.groups.0.conditions'],
    'unknown root key' => [fn (array $o): array => [...ruleConditions('all', [['all', [$o['hard']]]]), 'note' => 'x'], 'conditions'],
    'unknown group key' => [fn (array $o): array => ['match' => 'all', 'groups' => [['match' => 'all', 'label' => 'x', 'conditions' => [['source' => 'assessment', 'soil_assessment_type_id' => $o['hard']->id]]]]], 'conditions.groups.0'],
    'unknown leaf key' => [fn (array $o): array => ['match' => 'all', 'groups' => [['match' => 'all', 'conditions' => [['source' => 'assessment', 'soil_assessment_type_id' => $o['hard']->id, 'operator' => 'equals']]]]], 'conditions.groups.0.conditions.0.operator'],
    'invalid match' => [fn (array $o): array => ruleConditions('both', [['all', [$o['hard']]]]), 'conditions.match'],
    'invalid source' => [fn (): array => ['match' => 'all', 'groups' => [['match' => 'all', 'conditions' => [['source' => 'weather']]]]], 'conditions.groups.0.conditions.0.source'],
    'too many groups' => [fn (array $o): array => ruleConditions('any', array_fill(0, 8, ['all', [$o['hard']]])), 'conditions.groups'],
]);

test('rules respect the configured condition limits', function () {
    $ids = collect(range(1, 51))->map(fn (int $index) => ruleOption('soil_problems', 'Problem '.$index)->id)->all();
    $this->withToken(ruleAdminToken());

    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['any', array_slice($ids, 0, 16)]])))
        ->assertUnprocessable()->assertJsonValidationErrors(['conditions.groups.0.conditions']);
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('any', [
        ['any', array_slice($ids, 0, 15)], ['any', array_slice($ids, 15, 15)],
        ['any', array_slice($ids, 30, 15)], ['all', array_slice($ids, 45, 6)],
    ])))
        ->assertUnprocessable()->assertJsonPath('errors.conditions.0', 'A rule can have at most 50 conditions.');
});

test('options must exist, be active, not be special answers and appear once', function (Closure $leaf, string $message) {
    $options = ruleOptions();
    $special = ruleOption('soil_problems', 'No Problem', 'कोई समस्या नहीं', ['slug' => 'no_problem']);
    $inactive = ruleOption('soil_problems', 'Dries Quickly Old', 'पुराना', ['status' => false]);
    [$conditions, $key] = $leaf($options, $special, $inactive);

    $this->withToken(ruleAdminToken())->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), $conditions))
        ->assertUnprocessable()->assertJsonValidationErrors([$key => $message]);
})->with([
    'special option' => [fn ($o, $special): array => [ruleConditions('all', [['all', [$special]]]), 'conditions.groups.0.conditions.0'],
        'Option “No Problem” is a special answer and cannot be used in a rule.'],
    'inactive option' => [fn ($o, $s, $inactive): array => [ruleConditions('all', [['all', [$o['hard'], $inactive]]]), 'conditions.groups.0.conditions.1'],
        'Option “Dries Quickly Old” is inactive.'],
    'missing option' => [fn (): array => [ruleConditions('all', [['all', [999999]]]), 'conditions.groups.0.conditions.0'], 'Option #999999 does not exist.'],
    'option used twice' => [fn ($o): array => [ruleConditions('any', [['all', [$o['hard']]], ['all', [$o['hard']]]]), 'conditions.groups.1.conditions.0'],
        'Option “Hard Soil” is already used in this rule.'],
]);

test('soil test conditions are unavailable without an approved standard', function () {
    useSoilStandards([]);
    $this->withToken(ruleAdminToken());

    $this->getJson(SOIL_PROBLEM_RULES_URL.'/builder-options')->assertOk()
        ->assertJsonPath('data.condition_sources.1', ['value' => 'soil_test', 'label' => 'Soil Test', 'available' => false,
            'message' => 'Soil test conditions are not available yet: no soil test parameter has an approved standard with ranges.'])
        ->assertJsonPath('data.soil_test_parameters', []);
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', ['nitrogen=low']]])))
        ->assertUnprocessable()->assertJsonValidationErrors(['conditions.groups.0.conditions.0' => 'Soil test parameter “nitrogen” has no approved standard with ranges.']);
});

test('builder options list the soil test parameters and statuses a rule may use', function () {
    useSoilStandards(['nitrogen' => soilStandard()]);

    $this->withToken(ruleAdminToken())->getJson(SOIL_PROBLEM_RULES_URL.'/builder-options')->assertOk()
        ->assertJsonPath('data.condition_sources.1.available', true)
        ->assertJsonPath('data.soil_test_parameters', [['code' => 'nitrogen', 'label' => 'Nitrogen (N)', 'label_hi' => __('soil_test.parameters.nitrogen.label', [], 'hi'),
            'statuses' => [['value' => 'low', 'label' => 'Low', 'label_hi' => 'कम'], ['value' => 'medium', 'label' => 'Medium', 'label_hi' => 'मध्यम'],
                ['value' => 'high', 'label' => 'High', 'label_hi' => 'अधिक']]]])
        ->assertJsonPath('data.soil_test_operators', [['value' => 'equals', 'label' => 'is', 'label_hi' => 'है']]);
});

test('a combined rule with a soil test condition is saved with readable labels', function () {
    useSoilStandards(['nitrogen' => soilStandard()]);
    $options = ruleOptions();
    $conditions = ruleConditions('all', [['all', [$options['hard'], 'nitrogen=low']]]);

    $response = $this->withToken(ruleAdminToken())->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), $conditions, ['evidence_status' => 'lab_supported']))
        ->assertCreated()
        ->assertJsonPath('data.input_type', 'combined')
        ->assertJsonPath('data.conditions', $conditions)
        ->assertJsonPath('data.expression.en', 'Hard Soil AND Nitrogen (N) is Low')
        ->assertJsonPath('data.groups.0.conditions.1.name', 'Nitrogen (N) is Low')
        ->assertJsonPath('data.warnings', []);

    useSoilStandards([]);
    $this->getJson(SOIL_PROBLEM_RULES_URL.'/'.$response->json('data.id'))->assertOk()
        ->assertJsonPath('data.warnings', ['Soil test condition “Nitrogen (N) is Low” has no approved standard.']);
});

test('soil test conditions are validated', function (array $groups, string $key, string $message) {
    useSoilStandards(['nitrogen' => soilStandard()]);
    $hard = ruleOptions()['hard'];
    $groups = array_map(fn (array $group): array => [$group[0], array_map(fn (string $leaf): SoilAssessmentType|string => $leaf === 'hard' ? $hard : $leaf, $group[1])], $groups);

    $this->withToken(ruleAdminToken())->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', $groups)))
        ->assertUnprocessable()->assertJsonValidationErrors([$key => $message]);
})->with([
    'parameter without a standard' => [[['all', ['hard', 'zinc=deficient']]], 'conditions.groups.0.conditions.1', 'Soil test parameter “zinc” has no approved standard with ranges.'],
    'status outside the standard' => [[['all', ['hard', 'nitrogen=deficient']]], 'conditions.groups.0.conditions.1', 'Status “deficient” is not a status of this parameter’s approved standard.'],
    'repeated condition' => [[['any', ['nitrogen=low', 'nitrogen=low']]], 'conditions.groups.0.conditions.1', 'This soil test condition is already used in this rule.'],
    'two statuses at once' => [[['all', ['nitrogen=low', 'nitrogen=high']]], 'conditions.groups.0', 'This rule can never match: one soil test parameter cannot have two statuses at the same time.'],
]);

test('the statuses of every approved scale are offered with their labels, and a rule may use them', function () {
    $icar = ['acute_deficient', 'deficient', 'latent_deficient', 'marginally_sufficient', 'adequate', 'high'];
    $bounds = [0, 0.3, 0.6, 0.9, 1.2, 1.8, null];
    useSoilStandards(['nitrogen' => soilStandard(), 'zinc' => soilStandard(['unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_zn', 'compatible_nutrient_codes' => [],
        'classification_ranges' => array_map(fn (int $index): array => ['status' => $icar[$index], 'min_value' => $bounds[$index], 'min_operator' => $index === 0 ? '>=' : '>',
            'max_value' => $bounds[$index + 1], 'max_operator' => $bounds[$index + 1] === null ? null : '<='], array_keys($icar))])]);
    $this->withToken(ruleAdminToken());

    $zinc = collect($this->getJson(SOIL_PROBLEM_RULES_URL.'/builder-options')->assertOk()->json('data.soil_test_parameters'))->firstWhere('code', 'zinc');
    expect(array_column($zinc['statuses'], 'value'))->toBe($icar)
        ->and(array_column($zinc['statuses'], 'label'))->toBe(['Acute deficient', 'Deficient', 'Latent deficient', 'Marginally sufficient', 'Adequate', 'High'])
        ->and(array_column($zinc['statuses'], 'label_hi'))->each->not->toStartWith('fertilizer_recommendations.');

    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', ['zinc=latent_deficient']]]), ['evidence_status' => 'lab_supported']))
        ->assertCreated()->assertJsonPath('data.expression.en', 'Zinc (Zn) is Latent deficient');
});

test('a soil test condition can only compare with equals', function () {
    useSoilStandards(['nitrogen' => soilStandard()]);
    $conditions = ruleConditions('all', [['all', ['nitrogen=low']]]);
    $conditions['groups'][0]['conditions'][0]['operator'] = 'below';

    $this->withToken(ruleAdminToken())->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), $conditions, ['evidence_status' => 'lab_supported']))
        ->assertUnprocessable()->assertJsonValidationErrors(['conditions.groups.0.conditions.0' => 'A soil test condition can only check that the status equals a value.']);
});

test('lab supported needs a true soil test condition on every way the rule can match', function () {
    useSoilStandards(['nitrogen' => soilStandard()]);
    $options = ruleOptions();
    $this->withToken(ruleAdminToken());

    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['any', [$options['hard'], 'nitrogen=low']]]), ['evidence_status' => 'lab_supported']))
        ->assertUnprocessable()->assertJsonPath('errors.evidence_status.0', 'Lab Supported needs a soil test condition on every way the rule can match.');
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', ['nitrogen=low']]]), ['evidence_status' => 'suspected']))
        ->assertUnprocessable()->assertJsonPath('errors.evidence_status.0', 'Suspected needs at least one Soil Assessment condition.');
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', ['nitrogen=low']]]), ['evidence_status' => 'lab_supported']))
        ->assertCreated()->assertJsonPath('data.input_type', 'soil_test');
});

test('a rule that can never match is rejected and alternatives are accepted', function () {
    $options = ruleOptions();
    $this->withToken(ruleAdminToken());
    $never = 'This rule can never match: a farmer can choose only one answer in Soil Type.';

    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', [$options['loam'], $options['sand']]]])))
        ->assertUnprocessable()->assertJsonValidationErrors(['conditions.groups.0' => $never]);
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', [$options['loam']]], ['any', [$options['sand'], $options['hard']]], ['all', [$options['runoff']]]])))
        ->assertCreated();
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', [$options['loam'], $options['hard']]], ['all', [$options['sand']]]])))
        ->assertUnprocessable()->assertJsonPath('errors.conditions.0', $never);
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['any', [$options['loam'], $options['sand']]]])))->assertCreated();
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', [$options['hard'], $options['hardpan']]]])))->assertCreated();
});

test('evidence is restricted by the rule shape', function (Closure $conditions, string $evidence, ?string $error) {
    $response = $this->withToken(ruleAdminToken())
        ->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), $conditions(ruleOptions()), ['evidence_status' => $evidence]));

    $error === null ? $response->assertCreated() : $response->assertUnprocessable()->assertJsonPath('errors.evidence_status.0', $error);
})->with([
    'reported with one condition' => [fn (array $o): array => ruleConditions('all', [['all', [$o['hard']]]]), 'reported', null],
    'reported with an any group' => [fn (array $o): array => ruleConditions('all', [['any', [$o['hard'], $o['runoff']]]]), 'reported', null],
    'reported with any between groups' => [fn (array $o): array => ruleConditions('any', [['all', [$o['hard']]], ['any', [$o['runoff'], $o['loam']]]]), 'reported', null],
    'reported with an all group' => [fn (array $o): array => ruleConditions('all', [['all', [$o['hard'], $o['hardpan']]]]), 'reported',
        'Reported is allowed only for a Soil Assessment rule without AND.'],
    'reported with all between groups' => [fn (array $o): array => ruleConditions('all', [['all', [$o['hard']]], ['any', [$o['runoff'], $o['loam']]]]), 'reported',
        'Reported is allowed only for a Soil Assessment rule without AND.'],
    'lab supported' => [fn (array $o): array => ruleConditions('all', [['all', [$o['hard']]]]), 'lab_supported', 'Lab Supported needs a soil test condition.'],
]);

test('unknown fields and missing problems are rejected', function () {
    $options = ruleOptions();
    $this->withToken(ruleAdminToken());

    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['is_active' => true]))
        ->assertUnprocessable()->assertJsonValidationErrors(['is_active']);
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['soil_problem_id' => 999999]))
        ->assertUnprocessable()->assertJsonValidationErrors(['soil_problem_id']);
});

// Duplicates

test('the same logic in another arrangement is a duplicate for the same problem only', function () {
    $options = ruleOptions();
    $problem = ruleProblem();
    $this->withToken(ruleAdminToken());
    $first = $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload($problem, ruleConditions('all', [['all', [$options['hard']]], ['all', [$options['hardpan']]]])))
        ->assertCreated()->json('data.id');

    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload($problem, ruleConditions('any', [['all', [$options['hardpan'], $options['hard']]]])))
        ->assertUnprocessable()->assertJsonPath('errors.conditions.0', "An identical rule already exists: #$first.");
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload(ruleProblem(true, 'Hardpan'), ruleConditions('all', [['all', [$options['hard'], $options['hardpan']]]])))
        ->assertCreated();
    SoilProblemRule::query()->whereKey($first)->update(['verification_status' => 'rejected']);
    $this->postJson(SOIL_PROBLEM_RULES_URL, rulePayload($problem, ruleConditions('all', [['all', [$options['hard'], $options['hardpan']]]])))->assertCreated();
});

test('editing an existing rule skips duplicate rule validation', function () {
    $options = ruleOptions();
    $problem = ruleProblem();
    $rule = ruleRecord($problem, ruleConditions('all', [['all', [$options['hard']]]]));
    $otherRule = ruleRecord($problem, ruleConditions('all', [['all', [$options['hardpan']]]]));
    $duplicateConditions = $otherRule->conditions;
    $this->withToken(ruleAdminToken());

    $this->putJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id, ruleUpdatePayload($rule, ['conditions' => $duplicateConditions]))
        ->assertOk()->assertJsonPath('data.conditions', $duplicateConditions);

    expect($rule->fresh()->conditions)->toBe($duplicateConditions);
    $this->assertDatabaseCount('soil_problem_rules', 2);
});

// Updates

test('unverified and outdated rules can be edited in place and return to pending', function (string $status) {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => $status]);
    $changed = ruleConditions('all', [['all', [$options['hard'], $options['hardpan']]]]);

    $response = $this->withToken(ruleAdminToken())->putJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id, ruleUpdatePayload($rule, ['conditions' => $changed]))
        ->assertOk()->assertJsonPath('data.id', $rule->id);

    expect($response->json('data.verification_status'))->toBe('pending')
        ->and($rule->fresh()->conditions)->toBe($changed);
    $this->assertDatabaseCount('soil_problem_rules', 1);
})->with(['pending', 'rejected', 'outdated']);

test('a verified rule is edited in place and stays verified', function () {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $newProblem = ruleProblem(true, 'Updated Soil Problem');
    $this->withToken(ruleAdminToken());

    $response = $this->putJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id, ruleUpdatePayload($rule, [
        'soil_problem_id' => $newProblem->id,
        'evidence_status' => 'reported',
    ]))->assertOk()->assertJsonPath('data.id', $rule->id)
        ->assertJsonPath('data.soil_problem.id', $newProblem->id);

    expect(array_intersect(['version', 'previous_rule_id', 'next_revision_id', 'revisions'], array_keys($response->json('data'))))->toBe([])
        ->and($response->json('data'))->toMatchArray(['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => 'reported'])
        ->and($rule->fresh()->only(['soil_problem_id', 'verification_status', 'is_active', 'evidence_status']))
        ->toBe(['soil_problem_id' => $newProblem->id, 'verification_status' => 'verified', 'is_active' => true, 'evidence_status' => 'reported']);

    $this->assertDatabaseCount('soil_problem_rules', 1);
    $this->getJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id)->assertJsonPath('data.permissions.can_edit', true);
});

test('outdated rules can be edited and an old updated_at value is ignored', function () {
    $options = ruleOptions();
    $outdated = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'outdated']);
    $pending = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hardpan']]]]));
    $previousUpdatedAt = $pending->updated_at;
    $previousCreatedAt = $pending->created_at;
    $this->withToken(ruleAdminToken());

    $this->putJson(SOIL_PROBLEM_RULES_URL.'/'.$outdated->id, ruleUpdatePayload($outdated))
        ->assertOk()->assertJsonPath('data.verification_status', 'pending');
    $this->travel(1)->seconds();
    $this->putJson(SOIL_PROBLEM_RULES_URL.'/'.$pending->id, ruleUpdatePayload($pending, [
        'updated_at' => '2020-01-01T00:00:00.000000Z',
        'source_reference' => 'p. 4',
    ]))->assertOk()->assertJsonPath('data.source_reference', 'p. 4');

    expect($pending->fresh()->source_reference)->toBe('p. 4')
        ->and($pending->fresh()->created_at->equalTo($previousCreatedAt))->toBeTrue()
        ->and($pending->fresh()->updated_at->greaterThan($previousUpdatedAt))->toBeTrue();
    $this->travelBack();
});

test('an unverified rule can be moved to another soil problem', function () {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]));
    $newProblem = ruleProblem();

    $this->withToken(ruleAdminToken())->putJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id, ruleUpdatePayload($rule, ['soil_problem_id' => $newProblem->id]))
        ->assertOk()->assertJsonPath('data.soil_problem.id', $newProblem->id);

    expect($rule->fresh()->soil_problem_id)->toBe($newProblem->id);
});

// Publication

test('verification and activation follow the rule lifecycle', function () {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['source_id' => null]);
    $this->withToken(ruleAdminToken(true));
    $url = SOIL_PROBLEM_RULES_URL.'/'.$rule->id;

    $this->postJson("$url/activation", ['is_active' => true])->assertUnprocessable()
        ->assertJsonPath('errors.is_active.0', 'Only a verified rule can be activated.');
    $this->postJson("$url/verification", ['status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("$url/verification", ['status' => 'outdated'])->assertUnprocessable()->assertJsonValidationErrors(['status']);
    // A knowledge source is optional, also for verification.
    $this->postJson("$url/verification", ['status' => 'verified'])->assertOk()->assertJsonPath('data.verification_status', 'verified')
        ->assertJsonPath('data.source', null)->assertJsonPath('data.is_active', false)->assertJsonPath('data.permissions.can_activate', true);
    $this->postJson("$url/activation", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    $this->postJson("$url/activation", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    $this->postJson("$url/verification", ['status' => 'outdated', 'reason' => 'Superseded by a newer chapter.'])->assertOk()
        ->assertJsonPath('data.verification_status', 'outdated');
});

test('a rejected rule records the reason in the audit log', function () {
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [ruleOption('soil_problems', 'Hard Soil')]]]));
    Log::spy();

    $this->withToken(ruleAdminToken(true))->postJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id.'/verification', ['status' => 'rejected', 'reason' => 'Not supported by the source.'])
        ->assertOk()->assertJsonPath('data.verification_status', 'rejected');

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Soil problem rule verification changed.'
        && $context['reason'] === 'Not supported by the source.' && $context['to'] === 'rejected');
});

test('activating a rule does not change other rules', function () {
    $options = ruleOptions();
    $problem = ruleProblem();
    $active = ruleRecord($problem, ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $inactive = ruleRecord($problem, ruleConditions('all', [['all', [$options['hard'], $options['hardpan']]]]), ['verification_status' => 'verified']);

    $this->withToken(ruleAdminToken(true))->postJson(SOIL_PROBLEM_RULES_URL.'/'.$inactive->id.'/activation', ['is_active' => true])->assertOk();

    expect($inactive->fresh()->is_active)->toBeTrue()
        ->and($active->fresh()->is_active)->toBeTrue();
    $this->getJson(SOIL_PROBLEM_RULES_URL.'/'.$inactive->id)->assertOk()
        ->assertJsonMissingPath('data.version')
        ->assertJsonMissingPath('data.previous_rule_id')
        ->assertJsonMissingPath('data.revisions');
});

test('activation is blocked by an inactive problem, option or source', function (Closure $break, string $message) {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'verified']);
    $break($rule, $options);

    $this->withToken(ruleAdminToken(true))->postJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id.'/activation', ['is_active' => true])
        ->assertUnprocessable()->assertJsonPath('errors.is_active.0', $message);

    expect($rule->fresh()->is_active)->toBeFalse();
})->with([
    'inactive problem' => [fn (SoilProblemRule $rule) => $rule->soilProblem->forceFill(['is_active' => false])->save(), 'Soil problem “Soil Compaction” is not verified and active.'],
    'inactive option' => [fn (SoilProblemRule $rule, array $o) => $o['hard']->update(['status' => false]), 'Option “Hard Soil” is inactive.'],
    'inactive source' => [fn (SoilProblemRule $rule) => $rule->source->forceFill(['is_active' => false])->save(), 'Source “RBSE Class 11 Krishi Vigyan” is inactive.'],
]);

// Delete

test('rules can be deleted regardless of verification or active status', function (string $status, bool $isActive) {
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [ruleOption('soil_problems', 'Hard Soil')]]]),
        ['verification_status' => $status, 'is_active' => $isActive]);

    $this->withToken(ruleAdminToken());
    $this->getJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id)->assertOk()
        ->assertJsonPath('data.permissions.can_delete', true);
    $this->deleteJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id)->assertOk();

    $this->assertDatabaseMissing('soil_problem_rules', ['id' => $rule->id]);
})->with([
    'pending' => ['pending', false],
    'rejected' => ['rejected', false],
    'verified inactive' => ['verified', false],
    'verified active' => ['verified', true],
    'outdated' => ['outdated', false],
]);

test('a soil problem with rules cannot be deleted', function () {
    $problem = ruleProblem(false);
    ruleRecord($problem, ruleConditions('all', [['all', [ruleOption('soil_problems', 'Hard Soil')]]]));
    $token = AdminUser::factory()->superUser()->create()->createToken('test', ['admin'])->plainTextToken;

    $this->withToken($token)->deleteJson('/api/admin/soil-problems/'.$problem->id)->assertConflict();

    $this->assertModelExists($problem);
});

// Bulk

test('bulk actions report a result for every id and never stop at the first failure', function () {
    $options = ruleOptions();
    $problem = ruleProblem();
    $pending = ruleRecord($problem, ruleConditions('all', [['all', [$options['hard']]]]));
    $unverified = ruleRecord($problem, ruleConditions('all', [['all', [$options['hardpan']]]]));
    $verified = ruleRecord($problem, ruleConditions('all', [['all', [$options['runoff']]]]), ['verification_status' => 'verified']);
    $this->withToken(ruleAdminToken(true));

    $this->postJson(SOIL_PROBLEM_RULES_URL.'/bulk', ['action' => 'verify', 'ids' => [$pending->id, $verified->id, 999999]])->assertOk()
        ->assertJsonPath('data.results', [
            ['id' => $pending->id, 'ok' => true, 'message' => 'Verified.'],
            ['id' => $verified->id, 'ok' => false, 'message' => 'Only a pending rule can be verified.'],
            ['id' => 999999, 'ok' => false, 'message' => 'Rule not found.'],
        ])->assertJsonPath('data.totals', ['requested' => 3, 'succeeded' => 1, 'failed' => 2]);
    $this->postJson(SOIL_PROBLEM_RULES_URL.'/bulk', ['action' => 'activate', 'ids' => [$unverified->id, $verified->id]])->assertOk()
        ->assertJsonPath('data.results.0.ok', false)->assertJsonPath('data.results.1.ok', true);

    expect($unverified->fresh()->is_active)->toBeFalse()->and($verified->fresh()->is_active)->toBeTrue();
});

// Listing, detail and builder options

test('the list filters by problem, option use and attention, newest change first', function () {
    $options = ruleOptions();
    $compaction = ruleProblem();
    $crust = ruleProblem(false, 'Surface Crusting', 'सतह पर पपड़ी');
    $crust->update(['problem_type' => 'chemical']);
    $first = ruleRecord($compaction, ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $second = ruleRecord($compaction, ruleConditions('all', [['any', [$options['runoff'], $options['hardpan']]]]), ['evidence_status' => 'reported']);
    $third = ruleRecord($crust, ruleConditions('all', [['all', [$options['loam']]]]), ['verification_status' => 'verified']);
    $this->withToken(ruleAdminToken());
    $ids = fn (string $query): array => array_column($this->getJson(SOIL_PROBLEM_RULES_URL.$query)->assertOk()->json('data'), 'id');

    expect($ids(''))->toBe([$third->id, $second->id, $first->id])
        ->and($ids('?search=पपड़ी'))->toBe([$third->id])
        ->and($ids('?search=compaction'))->toBe([$second->id, $first->id])
        ->and($ids('?soil_problem_id='.$compaction->id.'&evidence_status=reported'))->toBe([$second->id])
        ->and($ids('?problem_type=chemical'))->toBe([$third->id])
        ->and($ids('?verification_status=verified&is_active=true'))->toBe([$first->id])
        ->and($ids('?input_type=assessment&per_page=2'))->toBe([$third->id, $second->id])
        ->and($ids('?uses_option_id[]='.$options['hardpan']->id.'&uses_option_id[]='.$options['loam']->id))->toBe([$third->id, $second->id])
        ->and($ids('?needs_attention=1'))->toBe([$third->id, $second->id])
        ->and($ids('?needs_attention=false'))->toBe([$first->id]);
    $this->getJson(SOIL_PROBLEM_RULES_URL.'?per_page=2&page=2')->assertJsonPath('pagination.total', 3)->assertJsonPath('pagination.current_page', 2)
        ->assertJsonCount(1, 'data');
    $this->getJson(SOIL_PROBLEM_RULES_URL.'?per_page=101')->assertUnprocessable();
});

test('the list loads problems, translations and sources without a query per rule', function () {
    $options = ruleOptions();
    $token = ruleAdminToken();
    $count = function () use ($token): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($token)->getJson(SOIL_PROBLEM_RULES_URL)->assertOk();

        return count(DB::getQueryLog());
    };
    ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]));
    $count(); // The first request also resolves the bearer token.
    $few = $count();
    foreach (['hardpan', 'runoff', 'loam', 'quick'] as $key) {
        ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options[$key]]]]));
    }

    expect($count())->toBe($few);
});

test('builder options list the six categories with selection modes, special flags and rule counts', function () {
    $options = ruleOptions();
    ruleOption('soil_texture', 'Other', 'अन्य', ['slug' => 'other']);
    ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]));

    $response = $this->withToken(ruleAdminToken())->getJson(SOIL_PROBLEM_RULES_URL.'/builder-options')->assertOk();

    expect(array_column($response->json('data.categories'), 'key'))
        ->toBe(['soil_texture', 'soil_color', 'water_behavior', 'crop_performance', 'soil_moisture', 'soil_problems'])
        ->and(array_column($response->json('data.categories'), 'selection_mode', 'key'))->toMatchArray(['soil_texture' => 'single', 'soil_problems' => 'multiple'])
        ->and(collect($response->json('data.categories.0.options'))->firstWhere('key', 'other')['is_special'])->toBeTrue()
        ->and(collect($response->json('data.categories.5.options'))->firstWhere('id', $options['hard']->id))
        ->toMatchArray(['name' => 'Hard Soil', 'name_hi' => 'कठोर मिट्टी', 'is_special' => false, 'is_active' => true, 'rule_count' => 1])
        ->and($response->json('data.limits'))->toBe(['max_groups' => 7, 'max_conditions_per_group' => 15, 'max_conditions' => 50])
        ->and($response->json('data.evidence_statuses.0'))->toMatchArray(['value' => 'reported', 'label' => 'Reported', 'label_hi' => 'बताई गई'])
        ->and($response->json('data.can_verify'))->toBeFalse();
});

test('the expression brackets only multi-condition groups when there are several groups', function (Closure $conditions, string $english, string $hindi) {
    $options = ruleOptions();
    request()->attributes->remove('soil_assessment.catalog');

    $expression = app(RuleExpressionFormatter::class)->format($conditions($options), SoilAssessmentOptions::catalog()->keyBy('id'));

    expect($expression['en'])->toBe($english)->and($expression['hi'])->toBe($hindi);
})->with([
    'single group' => [fn (array $o): array => ruleConditions('all', [['any', [$o['hard'], $o['runoff']]]]),
        'Hard Soil OR Surface Runoff', 'कठोर मिट्टी या पानी सतह पर बह जाता है'],
    'several groups' => [fn (array $o): array => ruleConditions('any', [['all', [$o['hard'], $o['hardpan']]], ['all', [$o['loam'], $o['runoff']]]]),
        '(Hard Soil AND Subsoil Hardpan) OR (Loam AND Surface Runoff)', '(कठोर मिट्टी और मिट्टी के नीचे कठोर परत) या (दोमट और पानी सतह पर बह जाता है)'],
    'one-card groups' => [fn (array $o): array => ruleConditions('all', [['all', [$o['hard']]], ['any', [$o['hardpan']]]]),
        'Hard Soil AND Subsoil Hardpan', 'कठोर मिट्टी और मिट्टी के नीचे कठोर परत'],
]);

test('the detail warns about broken references', function () {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard'], 999999]]]));
    $options['hard']->update(['status' => false]);

    $this->withToken(ruleAdminToken())->getJson(SOIL_PROBLEM_RULES_URL.'/'.$rule->id)->assertOk()
        ->assertJsonPath('data.warnings', ['Option “Hard Soil” is inactive.', 'Option #999999 no longer exists.'])
        ->assertJsonPath('data.groups.0.conditions.1.is_missing', true)
        ->assertJsonPath('data.expression.en', 'Hard Soil AND Deleted option #999999');
});

test('missing rules return the not-found envelope', function () {
    $this->withToken(ruleAdminToken())->getJson(SOIL_PROBLEM_RULES_URL.'/999999')->assertNotFound()->assertJsonPath('data', null);
});
