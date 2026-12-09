<?php

use App\Models\AdminUser;
use App\Models\KnowledgeSource;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemRule;

require_once __DIR__.'/SoilTestFixtures.php';

const SOIL_PROBLEM_RULES_URL = '/api/admin/soil-problem-rules';

function ruleAdminToken(bool $reviewer = false): string
{
    app('auth')->forgetGuards();
    $admin = $reviewer ? AdminUser::factory()->superUser()->create() : AdminUser::factory()->create();

    return $admin->createToken('soil-problem-rules-test', ['admin'])->plainTextToken;
}

/** @param  array<string, mixed>  $state */
function ruleOption(string $category, string $english, string $hindi = 'उदाहरण', array $state = []): SoilAssessmentType
{
    return SoilAssessmentType::factory()->withTitles($english, $hindi)->create(['assessment_type' => $category, ...$state]);
}

/**
 * The options used by the requirement's examples.
 *
 * @return array<string, SoilAssessmentType>
 */
function ruleOptions(): array
{
    return [
        'hard' => ruleOption('soil_problems', 'Hard Soil', 'कठोर मिट्टी'),
        'hardpan' => ruleOption('soil_problems', 'Subsoil Hardpan', 'मिट्टी के नीचे कठोर परत'),
        'runoff' => ruleOption('water_behavior', 'Surface Runoff', 'पानी सतह पर बह जाता है'),
        'quick' => ruleOption('water_behavior', 'Dries Quickly', 'जल्दी सूखती है'),
        'loam' => ruleOption('soil_texture', 'Loam', 'दोमट'),
        'sand' => ruleOption('soil_texture', 'Sand', 'बलुई'),
    ];
}

/**
 * Groups of conditions: an option (or its id) is an assessment condition, a "parameter=status"
 * string a soil-test condition, e.g. 'nitrogen=low'.
 *
 * @param  list<array{0: string, 1: list<SoilAssessmentType|int|string>}>  $groups
 * @return array<string, mixed>
 */
function ruleConditions(string $match, array $groups): array
{
    $leaf = static function (SoilAssessmentType|int|string $condition): array {
        if (is_string($condition)) {
            [$parameter, $status] = explode('=', $condition, 2);

            return ['source' => 'soil_test', 'parameter_code' => $parameter, 'operator' => 'equals', 'value' => $status];
        }

        return ['source' => 'assessment', 'soil_assessment_type_id' => $condition instanceof SoilAssessmentType ? $condition->id : $condition];
    };

    return ['match' => $match, 'groups' => array_map(fn (array $group): array => ['match' => $group[0], 'conditions' => array_map($leaf, $group[1])], $groups)];
}

function ruleProblem(bool $active = true, string $english = 'Soil Compaction', string $hindi = 'मिट्टी का संघनन'): SoilProblem
{
    $factory = SoilProblem::factory()->withTranslations($english, $hindi);

    return ($active ? $factory->active() : $factory)->create();
}

/**
 * A rule saved directly, bypassing the API.
 *
 * @param  array<string, mixed>  $conditions
 * @param  array<string, mixed>  $state
 */
function ruleRecord(SoilProblem $problem, array $conditions, array $state = []): SoilProblemRule
{
    return SoilProblemRule::factory()->create(['soil_problem_id' => $problem->id, 'conditions' => $conditions,
        'source_id' => KnowledgeSource::factory()->active()->create(['title' => 'RBSE Class 11 Krishi Vigyan'])->id, ...$state]);
}

/**
 * @param  array<string, mixed>  $conditions
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function rulePayload(SoilProblem $problem, array $conditions, array $changes = []): array
{
    return ['soil_problem_id' => $problem->id, 'conditions' => $conditions, 'evidence_status' => 'suspected', ...$changes];
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function ruleUpdatePayload(SoilProblemRule $rule, array $changes = []): array
{
    $rule = $rule->fresh();

    return ['conditions' => $rule->conditions, 'evidence_status' => $rule->evidence_status, ...$changes];
}
