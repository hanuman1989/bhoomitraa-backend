<?php

use App\Models\SoilAssessmentType;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilProblemRuleFixtures.php';

/** Soil test conditions compare with the statuses of an approved nitrogen standard. */
beforeEach(function () {
    useSoilStandards(['nitrogen' => soilStandard()]);
});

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
            'soil_problem_id' => $rule->soil_problem_id, 'missing_categories' => ['water_behavior'], 'missing_parameters' => []]],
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
        'supporting_lab' => [], 'contradicting_lab' => [], 'sources' => ['assessment'],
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
        ->and($result['not_evaluated'])->toBe([['rule_id' => $texture->id, 'soil_problem_id' => $texture->soil_problem_id, 'missing_categories' => ['soil_texture'], 'missing_parameters' => []]]);
});

test('a verified active rule without a knowledge source is evaluated', function () {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]),
        ['verification_status' => 'verified', 'is_active' => true, 'source_id' => null]);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers(['soil_problems' => [$options['hard']]]));

    expect(array_column($result['findings'], 'soil_problem_id'))->toBe([$rule->soil_problem_id]);
});

/**
 * @param  array<string, string>  $statuses  parameter code => classified status
 * @return array<string, array{status: string, standard_code: string}>
 */
function evaluatorLab(array $statuses): array
{
    return array_map(fn (string $status): array => ['status' => $status, 'standard_code' => 'nitrogen'], $statuses);
}

test('a soil test condition is true for its status, false for another and unknown when not classified', function (array $lab, string $outcome) {
    $options = ruleOptions();
    $rule = ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard'], 'nitrogen=low']]]),
        ['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => 'lab_supported']);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers(['soil_problems' => [$options['hard']]]), evaluatorLab($lab));

    expect(match ($outcome) {
        'true' => $result['findings'] === [['soil_problem_id' => $rule->soil_problem_id, 'evidence' => 'lab_supported', 'evidence_all' => ['lab_supported'],
            'matched_rules' => [['id' => $rule->id, 'version' => 1, 'evidence' => 'lab_supported']], 'supporting_option_ids' => [$options['hard']->id],
            'supporting_lab' => [['parameter_code' => 'nitrogen', 'status' => 'low', 'standard_code' => 'nitrogen']], 'contradicting_lab' => [],
            'sources' => ['assessment', 'soil_test']]],
        'false' => $result['findings'] === [] && $result['not_evaluated'] === [],
        'unknown' => $result['findings'] === [] && $result['not_evaluated'] === [['rule_id' => $rule->id,
            'soil_problem_id' => $rule->soil_problem_id, 'missing_categories' => [], 'missing_parameters' => ['nitrogen']]],
    })->toBeTrue();
})->with([
    'low' => [['nitrogen' => 'low'], 'true'],
    'high' => [['nitrogen' => 'high'], 'false'],
    'not tested or not classified' => [[], 'unknown'],
]);

test('a finding from answers alone is kept and requires confirmation when the soil test proves every lab rule of its problem false', function () {
    $options = ruleOptions();
    $problem = ruleProblem();
    ruleRecord($problem, ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    ruleRecord($problem, ruleConditions('all', [['all', [$options['hard'], 'nitrogen=low']]]),
        ['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => 'lab_supported']);
    $evaluate = fn (array $lab): array => app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers(['soil_problems' => [$options['hard']]]), evaluatorLab($lab));

    $disproved = $evaluate(['nitrogen' => 'high']);
    $untested = $evaluate([]);
    $supported = $evaluate(['nitrogen' => 'low']);

    // The soil test never removes the problem: it stays with its own evidence and the value that disagrees.
    expect(array_column($disproved['findings'], 'soil_problem_id'))->toBe([$problem->id])
        ->and($disproved['findings'][0])->toMatchArray(['evidence' => 'requires_confirmation', 'evidence_all' => ['suspected'],
            'contradicting_lab' => [['parameter_code' => 'nitrogen', 'status' => 'high', 'standard_code' => 'nitrogen', 'expected' => ['low']]]])
        ->and($disproved)->not->toHaveKey('not_confirmed')
        // Untested or unclassified values are unknown, never evidence against the problem.
        ->and(array_column($untested['findings'], 'evidence'))->toBe(['suspected'])
        ->and($untested['findings'][0]['contradicting_lab'])->toBe([])
        ->and(array_column($supported['findings'], 'evidence_all'))->toBe([['lab_supported', 'suspected']]);
});

test('a true soil test condition in a group that does not hold never makes an assessment match lab supported', function (bool $runoff, string $evidence) {
    $options = ruleOptions();
    // Either the answers alone, or a low nitrogen value together with runoff.
    $rule = ruleRecord(ruleProblem(), ruleConditions('any', [['all', [$options['hard']]], ['all', ['nitrogen=low', $options['runoff']]]]),
        ['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => 'lab_supported']);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers(['soil_problems' => [$options['hard']],
        'water_behavior' => [$runoff ? $options['runoff'] : $options['quick']]]), evaluatorLab(['nitrogen' => 'low']));

    expect($result['findings'][0]['matched_rules'])->toBe([['id' => $rule->id, 'version' => 1, 'evidence' => $evidence]])
        ->and($result['findings'][0]['supporting_lab'] !== [])->toBe($evidence === 'lab_supported');
})->with([
    'the lab group holds' => [true, 'lab_supported'],
    'only the assessment group holds' => [false, 'suspected'],
]);

test('a lab supported rule that matches without a true soil test condition counts as suspected', function () {
    $options = ruleOptions();
    // Saved directly: the API would reject it, because the answers alone can make it match.
    $rule = ruleRecord(ruleProblem(), ruleConditions('any', [['all', [$options['hard']]], ['all', ['nitrogen=low']]]),
        ['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => 'lab_supported']);

    $result = app(SoilProblemRuleEvaluator::class)->evaluate(evaluatorAnswers(['soil_problems' => [$options['hard']]]), evaluatorLab(['nitrogen' => 'high']));

    expect($result['findings'][0]['matched_rules'])->toBe([['id' => $rule->id, 'version' => 1, 'evidence' => 'suspected']])
        ->and($result['findings'][0]['sources'])->toBe(['assessment']);
});
