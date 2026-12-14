<?php

use App\Models\Region;
use App\Services\SoilTest\SoilTestClassifier;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../SoilTestFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    useSoilStandards(['nitrogen' => soilStandard()]);
});

/**
 * A nitrogen result as stored, measured the way the fixture standard expects unless overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function classifierResult(?string $value, string $qualifier = 'eq', array $overrides = []): array
{
    return ['parameter_code' => 'nitrogen', 'reported_value' => $value, 'numeric_value' => $value, 'qualifier' => $qualifier,
        'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'fixture_method', ...$overrides];
}

/** A state region (with its country) whose chain a farm passes as `region_ids`. */
function classifierState(string $name): Region
{
    $country = Region::factory()->withEnglishName('India')->create();

    return Region::factory()->under($country)->withEnglishName($name)->create();
}

/** The fixture nitrogen standard for the given states, with its own low/high boundary at 15. */
function classifierStateStandard(array $regionIds, array $overrides = []): array
{
    return soilStandard(['region_scope' => 'specific', 'region_ids' => $regionIds, 'classification_ranges' => [
        ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 15, 'max_operator' => '<'],
        ['status' => 'high', 'min_value' => 15, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ], ...$overrides]);
}

test('a value is rated by its standard, boundaries included as the standard says', function (string $value, string $status) {
    expect(SoilTestClassifier::classify(classifierResult($value)))->toMatchArray(['state' => 'classified', 'status' => $status, 'standard_code' => 'nitrogen', 'reason' => null]);
})->with([
    'zero' => ['0', 'low'],
    'just below 10' => ['9.999999', 'low'],
    'exactly 10' => ['10', 'medium'],
    'just below 20' => ['19.999999', 'medium'],
    'exactly 20' => ['20', 'high'],
    'far above' => ['5000', 'high'],
]);

test('a boundary value follows the operators exactly, without rounding', function (string $value, string $status) {
    useSoilStandards(['nitrogen' => soilStandard(['classification_ranges' => [
        ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<'],
        ['status' => 'medium', 'min_value' => 280, 'min_operator' => '>=', 'max_value' => 560, 'max_operator' => '<='],
        ['status' => 'high', 'min_value' => 560, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
    ]])]);

    expect(SoilTestClassifier::classify(classifierResult($value))['status'])->toBe($status);
})->with([
    '279.9999 is below < 280' => ['279.9999', 'low'],
    '280 is not below < 280 but meets >= 280' => ['280', 'medium'],
    '560 meets <= 560' => ['560', 'medium'],
    '560.0001 meets > 560' => ['560.0001', 'high'],
]);

test('a rated result keeps the matched range with its light', function () {
    expect(SoilTestClassifier::classify(classifierResult('12'))['range'])
        ->toBe(['status' => 'medium', 'min_value' => '10', 'min_operator' => '>=', 'max_value' => '20', 'max_operator' => '<', 'light' => 'amber']);
});

test('a range light override replaces the status light', function () {
    $ranges = soilStandard()['classification_ranges'];
    $ranges[0]['light_override'] = 'amber';
    useSoilStandards(['nitrogen' => soilStandard(['classification_ranges' => $ranges])]);

    expect(SoilTestClassifier::classify(classifierResult('5'))['range']['light'])->toBe('amber');
});

test('a qualified value is rated only when everything it may stand for is in one range', function (string $value, string $qualifier, array $expected) {
    expect(SoilTestClassifier::classify(classifierResult($value, $qualifier)))->toMatchArray($expected);
})->with([
    '< 10 is low' => ['10', 'lt', ['state' => 'classified', 'status' => 'low']],
    '<= 10 could be medium' => ['10', 'lte', ['state' => 'unclassified', 'reason' => 'crosses_boundary', 'standard_code' => 'nitrogen']],
    '> 20 is high' => ['20', 'gt', ['state' => 'classified', 'status' => 'high']],
    '>= 15 could be high' => ['15', 'gte', ['state' => 'unclassified', 'reason' => 'crosses_boundary']],
    '~ 12 is approximate' => ['12', 'approx', ['state' => 'unclassified', 'reason' => 'approximate', 'standard_code' => 'nitrogen']],
]);

test('a value without a number is never rated, and is not read as zero', function () {
    expect(SoilTestClassifier::classify(classifierResult(null, 'eq', ['reported_value' => 'Trace'])))
        ->toBe(['state' => 'unclassified', 'status' => null, 'standard_code' => 'nitrogen', 'reason' => 'no_number', 'range' => null]);
});

test('method, unit and basis must match exactly; a missing one is unknown, never a wildcard', function (array $overrides, string $reason) {
    expect(SoilTestClassifier::classify(classifierResult('8', 'eq', $overrides)))
        ->toBe(['state' => 'unclassified', 'status' => null, 'standard_code' => null, 'reason' => $reason, 'range' => null]);
})->with([
    'method missing' => [['test_method' => null], 'method_unknown'],
    'other method' => [['test_method' => 'kjeldahl'], 'method_mismatch'],
    'unit missing' => [['unit_code' => null], 'unit_unknown'],
    'other unit' => [['unit_code' => 'ppm'], 'unit_mismatch'],
    'basis missing' => [['reporting_basis' => null], 'basis_unknown'],
    'other basis' => [['reporting_basis' => 'total_n'], 'basis_mismatch'],
]);

test('a printed method matches its standard by code or an alias, ignoring case and spacing; nothing else is equal', function (string $method, string $state) {
    config()->set('soil_test.methods.fixture_method.aliases', ['Fixture KMnO4']);

    expect(SoilTestClassifier::classify(classifierResult('8', 'eq', ['test_method' => $method]))['state'])->toBe($state);
})->with([
    'the code' => ['fixture_method', 'classified'],
    'the code in capitals' => ['FIXTURE_METHOD', 'classified'],
    'an alias with other case and spacing' => ['  fixture   kmno4 ', 'classified'],
    'part of an alias' => ['KMnO4', 'unclassified'],
    'another method' => ['Kjeldahl', 'unclassified'],
]);

test('a standard that cannot classify says why, and its parameter is left out of rules and approvals', function (array $standards, string $reason) {
    useSoilStandards($standards);

    expect(SoilTestClassifier::classify(classifierResult('8')))
        ->toBe(['state' => 'unclassified', 'status' => null, 'standard_code' => null, 'reason' => $reason, 'range' => null])
        ->and(SoilTestClassifier::unavailableReason('nitrogen'))->toBe($reason)
        ->and(SoilTestClassifier::approvedStandards()->all())->toBe([])
        ->and(SoilTestClassifier::ruleStatuses())->toBe([]);
})->with([
    'none exists' => [[], 'no_standard'],
    'not verified' => [['nitrogen' => soilStandard(['is_verified' => false, 'is_active' => false])], 'not_verified'],
    'verified but inactive' => [['nitrogen' => soilStandard(['is_active' => false])], 'inactive'],
]);

test('inactive and unverified standards are ignored when an approved one exists', function () {
    useSoilStandards([
        'nitrogen_in' => soilStandard(),
        'nitrogen_draft' => soilStandard(['is_active' => false, 'classification_ranges' => [
            ['status' => 'high', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null]]]),
        'nitrogen_unverified' => soilStandard(['is_verified' => false, 'is_active' => false]),
    ]);

    expect(SoilTestClassifier::classify(classifierResult('5')))->toMatchArray(['status' => 'low', 'standard_code' => 'nitrogen_in']);
});

test('a value in a gap between ranges stays unclassified', function (string $value, string $qualifier, array $expected) {
    useSoilStandards(['soil_ph' => soilStandard(['unit_code' => 'unitless', 'reporting_basis' => 'water_suspension', 'compatible_nutrient_codes' => [],
        'classification_ranges' => [
            ['status' => 'strongly_acidic', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 6.5, 'max_operator' => '<='],
            ['status' => 'neutral', 'min_value' => 6.6, 'min_operator' => '>=', 'max_value' => 7.5, 'max_operator' => '<='],
        ]])]);
    $result = classifierResult($value, $qualifier, ['parameter_code' => 'soil_ph', 'unit_code' => 'unitless', 'reporting_basis' => 'water_suspension']);

    expect(SoilTestClassifier::classify($result))->toMatchArray($expected);
})->with([
    'top of the lower range' => ['6.5', 'eq', ['state' => 'classified', 'status' => 'strongly_acidic']],
    'inside the gap' => ['6.55', 'eq', ['state' => 'unclassified', 'reason' => 'gap', 'standard_code' => 'soil_ph']],
    'bottom of the upper range' => ['6.6', 'eq', ['state' => 'classified', 'status' => 'neutral']],
    'a qualified value reaching into the gap' => ['6.55', 'lt', ['state' => 'unclassified', 'reason' => 'crosses_boundary']],
]);

test('the farm\'s state standard beats the All India one', function () {
    $state = classifierState('Tamil Nadu');
    useSoilStandards(['nitrogen_in' => soilStandard(), 'nitrogen_tamil_nadu' => classifierStateStandard([$state->id])]);

    expect(SoilTestClassifier::classify(classifierResult('12'), ['region_ids' => [99, $state->id, $state->parent_id]]))
        ->toMatchArray(['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen_tamil_nadu']);
});

test('the All India standard is used when the farm\'s state has none, or the region is unknown', function (bool $regionKnown) {
    $state = classifierState('Tamil Nadu');
    $other = classifierState('Kerala');
    useSoilStandards(['nitrogen_in' => soilStandard(), 'nitrogen_kerala' => classifierStateStandard([$other->id])]);

    expect(SoilTestClassifier::classify(classifierResult('12'), ['region_ids' => $regionKnown ? [$state->id] : []]))
        ->toMatchArray(['state' => 'classified', 'status' => 'medium', 'standard_code' => 'nitrogen_in']);
})->with(['state known' => true, 'region unknown' => false]);

test('only another state\'s standard does not apply', function () {
    $other = classifierState('Kerala');
    useSoilStandards(['nitrogen_kerala' => classifierStateStandard([$other->id])]);

    expect(SoilTestClassifier::classify(classifierResult('12'), ['region_ids' => [12345]]))->toMatchArray(['state' => 'unclassified', 'reason' => 'not_applicable']);
});

test('two candidates at the same level are ambiguous', function (string $level) {
    $state = classifierState('Tamil Nadu');
    useSoilStandards($level === 'state'
        ? ['nitrogen_a' => classifierStateStandard([$state->id]), 'nitrogen_b' => classifierStateStandard([$state->id])]
        : ['nitrogen_a' => soilStandard(), 'nitrogen_b' => soilStandard()]);

    expect(SoilTestClassifier::classify(classifierResult('12'), ['region_ids' => [$state->id]]))
        ->toBe(['state' => 'unclassified', 'status' => null, 'standard_code' => null, 'reason' => 'ambiguous', 'range' => null]);
})->with(['state' => 'state', 'All India' => 'all']);

test('the method narrows the candidates before the region is compared', function () {
    useSoilStandards(['nitrogen_a' => soilStandard(), 'nitrogen_b' => soilStandard(['test_method' => 'other_fixture_method'])]);

    expect(SoilTestClassifier::classify(classifierResult('12'))['standard_code'])->toBe('nitrogen_a');
});

test('the standards are read once per request, not once per measurement', function () {
    DB::enableQueryLog();
    foreach (['5', '12', '25', '30'] as $value) {
        SoilTestClassifier::classify(classifierResult($value));
    }
    SoilTestClassifier::ruleStatuses();

    $reads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "soil_test_standards"'));
    expect($reads)->toHaveCount(1);
});

test('the definition keeps what each status meant, with its light', function () {
    expect(SoilTestClassifier::definition('nitrogen'))->toBe([
        'parameter_code' => 'nitrogen', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'fixture_method', 'region_scope' => 'all',
        'source_title' => null, 'source_reference' => null,
        'classification_ranges' => [
            ['status' => 'low', 'min_value' => '0', 'min_operator' => '>=', 'max_value' => '10', 'max_operator' => '<', 'light' => 'red'],
            ['status' => 'medium', 'min_value' => '10', 'min_operator' => '>=', 'max_value' => '20', 'max_operator' => '<', 'light' => 'amber'],
            ['status' => 'high', 'min_value' => '20', 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null, 'light' => 'green'],
        ],
    ])->and(SoilTestClassifier::definition('zinc_in'))->toBeNull();
});

test('rule statuses are the union of each parameter\'s approved standards, in registry order', function () {
    $state = classifierState('Tamil Nadu');
    useSoilStandards(['nitrogen_in' => soilStandard(), 'nitrogen_tamil_nadu' => classifierStateStandard([$state->id]),
        'soil_ph_in' => soilStandard(['unit_code' => 'unitless', 'reporting_basis' => 'water_suspension', 'compatible_nutrient_codes' => [], 'parameter_code' => 'soil_ph',
            'classification_ranges' => [['status' => 'neutral', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 14, 'max_operator' => '<=']]])]);

    expect(SoilTestClassifier::ruleStatuses())->toBe(['soil_ph' => ['neutral'], 'nitrogen' => ['low', 'medium', 'high']]);
});
