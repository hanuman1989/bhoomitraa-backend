<?php

use App\Models\SoilAssessmentType;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilProblemRuleFixtures.php';

/**
 * @param  array<string, list<SoilAssessmentType>|null>  $answers  null for "unknown"
 * @return array<string, array{state: string, option_ids: list<int>}>
 */
function evaluatorAnswers(array $answers): array
{
    return array_map(fn (?array $options): array => $options === null ? ['state' => 'unknown', 'option_ids' => []]
        : ['state' => 'answered', 'option_ids' => array_map(fn (SoilAssessmentType $option): int => $option->id, $options)], $answers);
}

test('evaluates Hard Soil AND (Surface Runoff OR Subsoil Hardpan) with three-valued logic', function (array $problems, ?string $water, string $outcome) {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]], ['any', [$options['runoff'], $options['hardpan']]]]),
        ['verification_status' => 'verified', 'is_active' => true]);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers([
        'soil_problems' => array_map(fn (string $key): SoilAssessmentType => $options[$key], $problems),
        'water_behavior' => $water === null ? null : [$options[$water]],
    ]));

    expect(match ($outcome) {
        'true' => array_column($result['findings'], 'soil_problem_id') === [$rule->soil_problem_id],
        'false' => $result['findings'] === [] && $result['not_evaluated'] === [],
        'unknown' => $result['findings'] === [] && $result['not_evaluated'] === [['rule_id' => $rule->id,
            'soil_problem_id' => $rule->soil_problem_id, 'missing_categories' => ['water_behavior']]],
    })->toBeTrue();
})->with([
    'T T F' => [['hard'], 'runoff', 'true'],
    'T F T' => [['hard', 'hardpan'], 'quick', 'true'],
    'F T T' => [['hardpan'], 'runoff', 'false'],
    'T F F' => [['hard'], 'quick', 'false'],
    'T unknown F' => [['hard'], null, 'unknown'],
]);

test('special answers follow the requirement for single and multi-select categories', function () {
    $options = ruleOptions();
    $noProblem = ruleOption('soil_problems', 'No Problem', 'कोई समस्या नहीं', ['slug' => 'no_problem']);
    $dontKnow = ruleOption('soil_problems', "Don't Know", 'पता नहीं', ['slug' => 'unknown']);
    $problemsOther = ruleOption('soil_problems', 'Other', 'अन्य', ['slug' => 'other']);
    $textureOther = ruleOption('soil_texture', 'Other', 'अन्य', ['slug' => 'other']);
    $notHard = ruleRecord(ruleProblem(), ruleConditions('any', [['any', [$options['hard'], $options['hardpan']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $loam = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['loam']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $evaluator = app(SoilProblemRuleEvaluator::class);
    $outcome = fn (array $answers): array => [array_column($evaluator->evaluate($answers)['findings'], 'soil_problem_id'),
        array_column($evaluator->evaluate($answers)['not_evaluated'], 'rule_id')];

    expect($outcome(evaluatorAnswers(['soil_problems' => [$noProblem], 'soil_texture' => [$textureOther]])))->toBe([[], [$loam->id]])
        ->and($outcome(evaluatorAnswers(['soil_problems' => [$dontKnow], 'soil_texture' => [$options['loam']]])))->toBe([[$loam->soil_problem_id], [$notHard->id]])
        ->and($outcome(evaluatorAnswers(['soil_problems' => [$problemsOther, $options['hardpan']], 'soil_texture' => [$options['sand']]])))->toBe([[$notHard->soil_problem_id], []])
        ->and($outcome(evaluatorAnswers(['soil_problems' => [$problemsOther], 'soil_texture' => null])))->toBe([[], [$loam->id]]);
});

test('matching rules for one problem give one finding with every rule and the strongest evidence', function () {
    $options = ruleOptions();
    $problem = ruleProblem();
    $suspected = ruleRecord($problem, ruleConditions('all', [['all', [$options['hard'], $options['runoff']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $reported = ruleRecord($problem, ruleConditions('all', [['all', [$options['hardpan']]]]),
        ['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => 'reported', 'version' => 1]);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers([
        'soil_problems' => [$options['hard'], $options['hardpan']], 'water_behavior' => [$options['runoff']],
    ]));

    expect($result['findings'])->toBe([[
        'soil_problem_id' => $problem->id, 'evidence' => 'reported', 'evidence_all' => ['reported', 'suspected'],
        'matched_rules' => [['id' => $suspected->id, 'version' => 1, 'evidence' => 'suspected'], ['id' => $reported->id, 'version' => 1, 'evidence' => 'reported']],
        'supporting_option_ids' => [$options['hard']->id, $options['runoff']->id, $options['hardpan']->id],
    ]]);
});

test('only eligible rules are evaluated and rules left unknown list their unanswered categories', function () {
    $options = ruleOptions();
    $hard = ruleConditions('all', [['all', [$options['hard']]]]);
    ruleRecord(ruleProblem(), $hard);
    ruleRecord(ruleProblem(), $hard, ['verification_status' => 'verified']);
    ruleRecord(ruleProblem(false), $hard, ['verification_status' => 'verified', 'is_active' => true]);
    $inactiveSource = ruleRecord(ruleProblem(), $hard, ['verification_status' => 'verified', 'is_active' => true]);
    $inactiveSource->source->forceFill(['is_active' => false])->save();
    $retired = ruleOption('soil_problems', 'Retired', 'पुराना', ['status' => false]);
    ruleRecord(ruleProblem(), ruleConditions('any', [['any', [$options['hard'], $retired]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $texture = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]], ['all', [$options['loam']]]]), ['verification_status' => 'verified', 'is_active' => true]);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers(['soil_problems' => [$options['hard']]]));

    expect($result['findings'])->toBe([])
        ->and($result['not_evaluated'])->toBe([['rule_id' => $texture->id, 'soil_problem_id' => $texture->soil_problem_id, 'missing_categories' => ['soil_texture']]]);
});

test('a verified active rule without a knowledge source is evaluated', function () {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]),
        ['verification_status' => 'verified', 'is_active' => true, 'source_id' => null]);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers(['soil_problems' => [$options['hard']]]));

    expect(array_column($result['findings'], 'soil_problem_id'))->toBe([$rule->soil_problem_id]);
});
