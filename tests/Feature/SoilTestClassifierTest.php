<?php

use App\Services\SoilTest\SoilTestClassifier;

require_once __DIR__.'/../SoilTestFixtures.php';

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

/** A synthetic pH standard with a published gap (6.5 < pH < 6.6): acidic below, neutral, alkaline above. */
function classifierPhStandard(array $overrides = []): array
{
    return soilStandard(['unit_code' => 'unitless', 'reporting_basis' => 'water_suspension', 'compatible_nutrient_codes' => [],
        'classification_ranges' => [
            ['status' => 'strongly_acidic', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 6.5, 'max_operator' => '<='],
            ['status' => 'neutral', 'min_value' => 6.6, 'min_operator' => '>=', 'max_value' => 7.5, 'max_operator' => '<='],
            ['status' => 'moderately_alkaline', 'min_value' => 7.5, 'min_operator' => '>', 'max_value' => 14, 'max_operator' => '<='],
        ], ...$overrides]);
}

/** A synthetic phosphorus standard that applies only to alkaline soil, as the 2011 Olsen ratings do. */
function classifierAlkalinePhosphorus(): array
{
    return soilStandard(['reporting_basis' => 'available_p', 'compatible_nutrient_codes' => ['P2O5'], 'applicability' => ['soil_reaction' => 'alkaline']]);
}

/** @return array<string, mixed> a result of the same sample, confirmed unless said otherwise */
function classifierSampleResult(string $code, ?string $value, array $overrides = []): array
{
    $result = match ($code) {
        'soil_ph' => ['unit_code' => 'unitless', 'reporting_basis' => 'water_suspension'],
        'phosphorus' => ['unit_code' => 'kg_ha', 'reporting_basis' => 'available_p'],
        default => [],
    };

    return [...classifierResult($value), 'parameter_code' => $code, ...$result, 'confirmed' => true, ...$overrides];
}

test('a value is rated by its parameter\'s one standard, boundaries included as the standard says', function (string $value, string $status) {
    expect(SoilTestClassifier::classify(classifierResult($value)))
        ->toBe(['state' => 'classified', 'status' => $status, 'standard_code' => 'nitrogen', 'reason' => null]);
})->with([
    'zero' => ['0', 'low'],
    'just below 10' => ['9.999999', 'low'],
    'exactly 10' => ['10', 'medium'],
    'just below 20' => ['19.999999', 'medium'],
    'exactly 20' => ['20', 'high'],
    'far above' => ['5000', 'high'],
]);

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
        ->toBe(['state' => 'unclassified', 'status' => null, 'standard_code' => 'nitrogen', 'reason' => 'no_number']);
});

test('unit, basis and method must match exactly; a missing one is unknown, never a wildcard', function (array $overrides, string $reason) {
    expect(SoilTestClassifier::classify(classifierResult('8', 'eq', $overrides)))
        ->toBe(['state' => 'unclassified', 'status' => null, 'standard_code' => 'nitrogen', 'reason' => $reason]);
})->with([
    'unit missing' => [['unit_code' => null], 'unit_unknown'],
    'other unit' => [['unit_code' => 'ppm'], 'unit_mismatch'],
    'basis missing' => [['reporting_basis' => null], 'basis_unknown'],
    'other basis' => [['reporting_basis' => 'total_n'], 'basis_mismatch'],
    'method missing' => [['test_method' => null], 'method_unknown'],
    'other method' => [['test_method' => 'kjeldahl'], 'method_mismatch'],
]);

test('a printed method matches its standard by code or an approved alias, ignoring case and spacing; nothing else is equal', function (string $method, string $state) {
    config()->set('soil_test_standards.method_aliases.fixture_method', ['Fixture KMnO4']);

    expect(SoilTestClassifier::classify(classifierResult('8', 'eq', ['test_method' => $method]))['state'])->toBe($state);
})->with([
    'the code' => ['fixture_method', 'classified'],
    'the code in capitals' => ['FIXTURE_METHOD', 'classified'],
    'an alias with other case and spacing' => ['  fixture   kmno4 ', 'classified'],
    'part of an alias' => ['KMnO4', 'unclassified'],
    'another method' => ['Kjeldahl', 'unclassified'],
]);

test('the aliases of a method never make another reporting basis equal', function () {
    config()->set('soil_test_standards.method_aliases.fixture_method', ['Fixture KMnO4']);

    expect(SoilTestClassifier::classify(classifierResult('8', 'eq', ['test_method' => 'Fixture KMnO4', 'reporting_basis' => 'total_n']))['reason'])
        ->toBe('basis_mismatch');
});

test('a standard that cannot classify says why, and its parameter is left out of rules and approvals', function (array $standards, string $reason) {
    useSoilStandards($standards);

    expect(SoilTestClassifier::classify(classifierResult('8')))
        ->toBe(['state' => 'unclassified', 'status' => null, 'standard_code' => null, 'reason' => $reason])
        ->and(SoilTestClassifier::unavailableReason('nitrogen'))->toBe($reason)
        ->and(SoilTestClassifier::approvedStandards())->toBe([])
        ->and(SoilTestClassifier::ruleStatuses())->toBe([]);
})->with([
    'none configured' => [[], 'no_standard'],
    'not verified' => [['nitrogen' => soilStandard(['is_verified' => false])], 'not_verified'],
    'verified but inactive' => [['nitrogen' => soilStandard(['is_active' => false])], 'inactive'],
    'flags missing' => [['nitrogen' => array_diff_key(soilStandard(), ['is_verified' => true, 'is_active' => true])], 'not_verified'],
    'overlapping ranges' => [['nitrogen' => soilStandard(['classification_ranges' => [
        ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<='],
        ['status' => 'high', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]])], 'no_standard'],
    'not starting at zero' => [['nitrogen' => soilStandard(['classification_ranges' => [
        ['status' => 'high', 'min_value' => 1, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]])], 'no_standard'],
    'not reaching the largest value' => [['nitrogen' => soilStandard(['classification_ranges' => [
        ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
    ]])], 'no_standard'],
]);

test('an incomplete or misplaced definition is never approved, whatever its flags say', function (string $key, array $standard) {
    useSoilStandards([$key => $standard]);

    expect(SoilTestClassifier::approvedStandards())->toBe([])
        ->and(SoilTestClassifier::isValid($key, $standard))->toBeFalse();
})->with([
    'a versioned key' => ['n_v1', soilStandard()],
    'a parameter_code field' => ['nitrogen', soilStandard(['parameter_code' => 'nitrogen'])],
    'an unknown field' => ['nitrogen', soilStandard(['standard_code' => 'n_v1'])],
    'a unit the parameter does not use' => ['nitrogen', soilStandard(['unit_code' => 'percent'])],
    'a basis the parameter does not use' => ['nitrogen', soilStandard(['reporting_basis' => 'available_p'])],
    'an unknown source' => ['nitrogen', soilStandard(['source' => 'somewhere'])],
    'a status that is not a code' => ['nitrogen', soilStandard(['classification_ranges' => [
        ['status' => 'Low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]])],
    'an unknown soil reaction' => ['nitrogen', soilStandard(['applicability' => ['soil_reaction' => 'sodic']])],
    'a nutrient that is not a dose code' => ['nitrogen', soilStandard(['compatible_nutrient_codes' => ['nitrogen']])],
]);

test('a method outside the method registry is never approved', function () {
    config()->set('soil_test_standards.standards', ['nitrogen' => soilStandard(['test_method' => 'unregistered_method'])]);

    expect(SoilTestClassifier::unavailableReason('nitrogen'))->toBe('no_standard');
});

test('a value in a published gap between ranges stays unclassified; the standard stays approved', function (string $value, string $qualifier, array $expected) {
    useSoilStandards(['nitrogen' => soilStandard(), 'soil_ph' => classifierPhStandard()]);

    expect(SoilTestClassifier::approvedStandards())->toHaveKeys(['nitrogen', 'soil_ph'])
        ->and(SoilTestClassifier::classify(classifierSampleResult('soil_ph', $value, ['qualifier' => $qualifier])))->toMatchArray($expected);
})->with([
    'top of the lower range' => ['6.5', 'eq', ['state' => 'classified', 'status' => 'strongly_acidic']],
    'inside the gap' => ['6.55', 'eq', ['state' => 'unclassified', 'reason' => 'outside_ranges', 'standard_code' => 'soil_ph']],
    'bottom of the upper range' => ['6.6', 'eq', ['state' => 'classified', 'status' => 'neutral']],
    'a qualified value reaching into the gap' => ['6.55', 'lt', ['state' => 'unclassified', 'reason' => 'crosses_boundary']],
]);

test('a crop, variety, season, region or irrigation restriction must be known to hold', function (array $applicability, array $crop, array $expected) {
    useSoilStandards(['nitrogen' => soilStandard(['applicability' => $applicability])]);

    expect(SoilTestClassifier::classify(classifierResult('8'), $crop))->toMatchArray($expected);
})->with([
    'the crop' => [['crop_ids' => [7]], ['crop_id' => 7], ['state' => 'classified', 'status' => 'low', 'standard_code' => 'nitrogen']],
    'another crop' => [['crop_ids' => [7]], ['crop_id' => 8], ['state' => 'unclassified', 'reason' => 'not_applicable', 'standard_code' => 'nitrogen']],
    'no crop (whole farm)' => [['crop_ids' => [7]], [], ['reason' => 'not_applicable']],
    'one of the regions' => [['region_ids' => [3, 4]], ['region_ids' => [1, 4]], ['state' => 'classified']],
    'another region' => [['region_ids' => [3]], ['region_ids' => [1]], ['reason' => 'not_applicable']],
    'rainfed only, irrigated crop' => [['irrigation_conditions' => ['rainfed']], ['irrigation_condition' => 'irrigated'], ['reason' => 'not_applicable']],
]);

test('phosphorus restricted to alkaline soil is rated only when the same sample\'s confirmed pH is alkaline', function (array $sample, array $expected) {
    useSoilStandards(['phosphorus' => classifierAlkalinePhosphorus(), 'soil_ph' => classifierPhStandard()]);

    expect(SoilTestClassifier::classify(classifierSampleResult('phosphorus', '8'), [], $sample))->toMatchArray($expected);
})->with([
    'alkaline pH' => [[classifierSampleResult('soil_ph', '8.2')], ['state' => 'classified', 'status' => 'low', 'standard_code' => 'phosphorus']],
    'acidic pH' => [[classifierSampleResult('soil_ph', '5.2')], ['state' => 'unclassified', 'reason' => 'not_applicable', 'standard_code' => 'phosphorus']],
    'neutral pH' => [[classifierSampleResult('soil_ph', '7')], ['reason' => 'not_applicable']],
    'pH in a published gap' => [[classifierSampleResult('soil_ph', '6.55')], ['reason' => 'applicability_unknown']],
    'pH not confirmed' => [[classifierSampleResult('soil_ph', '8.2', ['confirmed' => false])], ['reason' => 'applicability_unknown']],
    'pH without a number' => [[classifierSampleResult('soil_ph', null, ['reported_value' => 'NA'])], ['reason' => 'applicability_unknown']],
    'pH by another method' => [[classifierSampleResult('soil_ph', '8.2', ['test_method' => 'kcl'])], ['reason' => 'applicability_unknown']],
    'pH not tested' => [[], ['state' => 'unclassified', 'reason' => 'applicability_unknown', 'standard_code' => 'phosphorus']],
]);

test('soil reaction is never inferred when the pH standard itself is not approved', function () {
    useSoilStandards(['phosphorus' => classifierAlkalinePhosphorus(), 'soil_ph' => classifierPhStandard(['is_verified' => false])]);

    expect(SoilTestClassifier::classify(classifierSampleResult('phosphorus', '8'), [], [classifierSampleResult('soil_ph', '8.2')])['reason'])
        ->toBe('applicability_unknown');
});

test('the definition keeps what a status meant, and its fingerprint changes only with its scientific meaning', function () {
    $definition = SoilTestClassifier::definition('nitrogen');
    $fingerprint = SoilTestClassifier::fingerprint(soilStandard());

    expect($definition)->toMatchArray(['unit_code' => 'kg_ha', 'reporting_basis' => 'available_n', 'test_method' => 'fixture_method',
        'source' => 'fixture', 'source_title' => 'Synthetic test fixture', 'applicability' => [], 'fingerprint' => $fingerprint])
        ->and($definition['classification_ranges'])->toBe(soilStandard()['classification_ranges'])
        ->and($fingerprint)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and(SoilTestClassifier::definition('zinc'))->toBeNull();

    $ranges = soilStandard()['classification_ranges'];
    $ranges[1]['min_value'] = 10.0;
    expect(SoilTestClassifier::fingerprint(soilStandard(['is_verified' => false, 'is_active' => false, 'labels' => ['en' => 'Renamed'],
        'review_notes' => 'Reviewed again.', 'source_reference' => 'Another page', 'classification_ranges' => $ranges])))->toBe($fingerprint);

    $ranges[1]['min_value'] = 11;
    foreach ([['classification_ranges' => $ranges], ['test_method' => 'other_method'], ['unit_code' => 'mg_kg'],
        ['applicability' => ['crop_ids' => [7]]], ['compatible_nutrient_codes' => []]] as $change) {
        expect(SoilTestClassifier::fingerprint(soilStandard($change)))->not->toBe($fingerprint);
    }
});

test('a retired standard is readable but never classifies, and is equivalent only when its definition is identical', function () {
    config()->set('soil_test_standards_archive.standards', [
        'n_v1' => ['parameter_code' => 'nitrogen', ...soilStandard()],
        'n_v2' => ['parameter_code' => 'nitrogen', ...soilStandard(['test_method' => 'other_method'])],
        'zn_v1' => ['parameter_code' => 'zinc', ...soilStandard()],
    ]);

    expect(SoilTestClassifier::retiredStandard('n_v1'))->toMatchArray(['parameter_code' => 'nitrogen'])
        ->and(SoilTestClassifier::standard('n_v1'))->toBeNull()
        ->and(SoilTestClassifier::approvedStandards())->toHaveKeys(['nitrogen'])->not->toHaveKey('n_v1')
        ->and(SoilTestClassifier::isEquivalentToCurrent('n_v1'))->toBeTrue()
        ->and(SoilTestClassifier::isEquivalentToCurrent('n_v2'))->toBeFalse()
        ->and(SoilTestClassifier::isEquivalentToCurrent('zn_v1'))->toBeFalse()
        ->and(SoilTestClassifier::isEquivalentToCurrent('missing_v1'))->toBeFalse()
        ->and(SoilTestClassifier::retiredStandard('missing_v1'))->toBeNull();
});
