<?php

use App\Services\SoilProblemRules\RuleConditionNormalizer;
use App\Services\SoilProblemRules\RuleReferenceChecker;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;

/**
 * @param  list<array{0: string, 1: list<int>}>  $groups
 * @return array<string, mixed>
 */
function logicConditions(string $match, array $groups): array
{
    return ['match' => $match, 'groups' => array_map(fn (array $group): array => ['match' => $group[0],
        'conditions' => array_map(fn (int $id): array => ['source' => 'assessment', 'soil_assessment_type_id' => $id], $group[1])], $groups)];
}

test('all and any combine true, false and unknown values', function (string $match, array $values, ?bool $expected) {
    expect((new SoilProblemRuleEvaluator(new RuleReferenceChecker))->combine($match, $values))->toBe($expected);
})->with([
    ['all', [true, true], true], ['all', [true, false], false], ['all', [null, false], false], ['all', [true, null], null],
    ['any', [false, true], true], ['any', [false, false], false], ['any', [null, true], true], ['any', [false, null], null],
]);

test('Hard Soil AND (Surface Runoff OR Subsoil Hardpan) follows the truth table', function (?bool $hard, ?bool $runoff, ?bool $hardpan, ?bool $expected) {
    $values = [1 => $hard, 2 => $runoff, 3 => $hardpan];
    $conditions = logicConditions('all', [['all', [1]], ['any', [2, 3]]]);

    $result = (new SoilProblemRuleEvaluator(new RuleReferenceChecker))
        ->result($conditions, fn (array $leaf): ?bool => $values[$leaf['soil_assessment_type_id']]);

    expect($result)->toBe($expected);
})->with([
    'T T F' => [true, true, false, true],
    'T F T' => [true, false, true, true],
    'F T T' => [false, true, true, false],
    'T F F' => [true, false, false, false],
    'T unknown F' => [true, null, false, null],
]);

test('the signature treats logically identical arrangements as equal', function (array $first, array $second, bool $equal) {
    $normalizer = new RuleConditionNormalizer;

    expect($normalizer->signature($first) === $normalizer->signature($second))->toBe($equal);
})->with([
    'one-card groups and one all group' => [logicConditions('all', [['all', [1]], ['any', [2]]]), logicConditions('any', [['all', [2, 1]]]), true],
    'reordered groups' => [logicConditions('all', [['any', [2, 3]], ['all', [1]]]), logicConditions('all', [['all', [1]], ['any', [3, 2]]]), true],
    'nested all groups' => [logicConditions('all', [['all', [1, 2]], ['all', [3]]]), logicConditions('all', [['all', [3, 2, 1]]]), true],
    'one-card groups under any' => [logicConditions('any', [['all', [1]], ['all', [2]]]), logicConditions('all', [['any', [1, 2]]]), true],
    'different logic' => [logicConditions('all', [['all', [1]], ['any', [2, 3]]]), logicConditions('any', [['all', [1, 2]], ['all', [3]]]), false],
    'and versus or' => [logicConditions('all', [['all', [1, 2]]]), logicConditions('all', [['any', [1, 2]]]), false],
]);

test('stored conditions keep the arrangement with only contract keys and integer ids', function () {
    $stored = (new RuleConditionNormalizer)->forStorage(['match' => 'any', 'groups' => [
        ['match' => 'all', 'conditions' => [['source' => 'assessment', 'soil_assessment_type_id' => '6'], ['source' => 'assessment', 'soil_assessment_type_id' => 3]]],
    ]]);

    expect($stored)->toBe(logicConditions('any', [['all', [6, 3]]]));
});
