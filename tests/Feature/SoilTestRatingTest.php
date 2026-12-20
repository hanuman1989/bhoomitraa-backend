<?php

use App\Models\Region;
use App\Models\SoilTestResult;
use App\Services\SoilReport\SoilTestRating;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilReportFixtures.php';

function rate(string $code, ?SoilTestResult $result, ?int $stateId = null): array
{
    return app(SoilTestRating::class)->rate($code, $result, $stateId);
}

test('the state standard beats All India, and another state uses All India', function () {
    $state = Region::factory()->create();
    $other = Region::factory()->create();
    useSoilStandards([
        'nitrogen_in' => soilStandard(),
        'nitrogen_rj' => soilStandard(['region_scope' => 'specific', 'region_ids' => [$state->id], 'classification_ranges' => [
            ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 5, 'max_operator' => '<'],
            ['status' => 'high', 'min_value' => 5, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
        ]]),
    ]);
    $result = reportResult('nitrogen', '8', 'kg_ha');

    expect(rate('nitrogen', $result, $state->id))->toMatchArray(['state' => 'rated', 'standard_code' => 'nitrogen_rj',
        'level' => ['code' => 'high', 'label' => 'High', 'light' => 'green', 'range_label' => '≥ 5']])
        ->and(rate('nitrogen', $result, $other->id))->toMatchArray(['state' => 'rated', 'standard_code' => 'nitrogen_in',
            'level' => ['code' => 'low', 'label' => 'Low', 'light' => 'red', 'range_label' => '< 10']]);
});

test('unapproved standards are never used for rating', function () {
    useSoilStandards(['nitrogen_in' => soilStandard(['is_verified' => false, 'is_active' => false])]);

    expect(rate('nitrogen', reportResult('nitrogen', '8', 'kg_ha')))->toMatchArray(['state' => 'no_standard', 'standard_code' => null]);
});

test('unit, basis and method must fit the standard; nothing is converted', function () {
    useSoilStandards(['phosphorus_in' => reportPhosphorusStandard(), 'zinc_in' => soilStandard(['parameter_code' => 'zinc',
        'unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_zn', 'test_method' => 'dtpa', 'compatible_nutrient_codes' => ['Zn']])]);

    expect(rate('phosphorus', reportResult('phosphorus', '8', 'mg_kg')))->toMatchArray(['state' => 'not_comparable', 'reason' => 'unit_mismatch'])
        ->and(rate('phosphorus', reportResult('phosphorus', '8')))->toMatchArray(['state' => 'not_comparable', 'reason' => 'unit_missing'])
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha', 'p2o5')))->toMatchArray(['state' => 'not_comparable', 'reason' => 'basis_mismatch'])
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha', 'p'))['state'])->toBe('rated')
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha', 'available_p'))['state'])->toBe('rated')
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha', null, 'Bray P1')))->toMatchArray(['state' => 'not_comparable', 'reason' => 'method_mismatch'])
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha', null, 'Olsen method'))['state'])->toBe('rated')
        // One standard in the tier: a result without a method is compared.
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha'))['state'])->toBe('rated')
        // ppm is the same unit as mg/kg.
        ->and(rate('zinc', reportResult('zinc', '0.5', 'ppm'))['state'])->toBe('rated');
});

test('with several standards in the tier the method picks one, never the reference standard', function () {
    useSoilStandards([
        'phosphorus_olsen_in' => reportPhosphorusStandard(),
        'phosphorus_bray_in' => reportPhosphorusStandard(['test_method' => 'bray_1', 'classification_ranges' => [
            ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 5, 'max_operator' => '<'],
            ['status' => 'high', 'min_value' => 5, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
        ]]),
    ]);

    expect(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha', null, 'bray_1')))->toMatchArray(['state' => 'rated', 'standard_code' => 'phosphorus_bray_in'])
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha')))->toMatchArray(['state' => 'not_comparable', 'reason' => 'method_missing'])
        ->and(rate('phosphorus', reportResult('phosphorus', '8', 'kg_ha', null, 'Mehlich')))->toMatchArray(['state' => 'not_comparable', 'reason' => 'method_mismatch']);
});

test('gap, qualitative, no standard and not tested', function () {
    useSoilStandards(['nitrogen_in' => soilStandard(['classification_ranges' => [
        ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
        ['status' => 'high', 'min_value' => 20, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]])]);

    expect(rate('nitrogen', reportResult('nitrogen', '15', 'kg_ha'))['state'])->toBe('gap')
        ->and(rate('nitrogen', reportResult('nitrogen', 'BDL', 'kg_ha'))['state'])->toBe('qualitative')
        ->and(rate('nitrogen', reportResult('nitrogen', '< 5', 'kg_ha'))['level']['code'])->toBe('low')
        ->and(rate('nitrogen', reportResult('nitrogen', '< 15', 'kg_ha'))['state'])->toBe('qualitative')
        ->and(rate('nitrogen', reportResult('nitrogen', '> 25', 'kg_ha'))['level']['code'])->toBe('high')
        ->and(rate('zinc', reportResult('zinc', '0.5', 'mg_kg'))['state'])->toBe('no_standard')
        ->and(rate('nitrogen', null))->toMatchArray(['state' => 'not_tested', 'reason' => null, 'level' => null]);
});

test('range edges follow the stored operators', function () {
    useSoilStandards(['nitrogen_in' => soilStandard(['classification_ranges' => [
        ['status' => 'low', 'min_value' => null, 'min_operator' => null, 'max_value' => 10, 'max_operator' => '<='],
        ['status' => 'medium', 'min_value' => 10, 'min_operator' => '>', 'max_value' => 20, 'max_operator' => '<'],
        ['status' => 'high', 'min_value' => 20, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
    ]])]);
    $level = fn (string $value): ?string => rate('nitrogen', reportResult('nitrogen', $value, 'kg_ha'))['level']['code'] ?? null;

    expect($level('10'))->toBe('low')->and($level('10.01'))->toBe('medium')
        ->and($level('19.99'))->toBe('medium')->and($level('20'))->toBe('high');
});
