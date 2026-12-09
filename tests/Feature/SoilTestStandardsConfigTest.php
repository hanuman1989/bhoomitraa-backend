<?php

use App\Models\FertilizerRecommendationNutrient;
use App\Services\SoilTest\SoilTestClassifier;
use App\Services\SoilTest\SoilTestParameters;

/**
 * Checks config/soil_test_standards.php as shipped: one definition per soil test parameter, keyed by
 * the parameter code. Approval flags and scientific content are pinned, so a change to either has to
 * change this test too, and goes through review.
 */
const SHIPPED_STANDARD_CODES = ['nitrogen', 'phosphorus', 'potassium', 'organic_carbon', 'sulphur', 'zinc', 'iron', 'copper',
    'manganese', 'boron', 'soil_ph', 'electrical_conductivity'];

/** Turns a shipped standard on for one test only (in memory); the file itself stays unapproved. */
function approveForTest(string ...$codes): void
{
    foreach ($codes as $code) {
        config()->set("soil_test_standards.standards.$code.is_verified", true);
        config()->set("soil_test_standards.standards.$code.is_active", true);
    }
}

/** A confirmed result measured the way the shipped standard of its parameter expects. */
function shippedResult(string $code, ?string $value, array $overrides = []): array
{
    $standard = config("soil_test_standards.standards.$code");

    return ['parameter_code' => $code, 'reported_value' => $value, 'numeric_value' => $value, 'qualifier' => 'eq',
        'unit_code' => $standard['unit_code'], 'reporting_basis' => $standard['reporting_basis'], 'test_method' => $standard['test_method'],
        'confirmed' => true, ...$overrides];
}

test('there is exactly one standard per soil test parameter, keyed by the parameter code', function () {
    $standards = config('soil_test_standards.standards');

    expect(array_keys($standards))->toBe(SHIPPED_STANDARD_CODES)
        ->and(array_diff(array_keys($standards), SoilTestParameters::codes()))->toBe([])
        ->and(array_filter($standards, fn (array $standard): bool => array_key_exists('parameter_code', $standard)))->toBe([]);
});

test('every shipped definition is complete, uses a registered method and cites a source that resolves', function () {
    foreach (config('soil_test_standards.standards') as $code => $standard) {
        $source = config('soil_test_standards.sources.'.$standard['source']);

        expect(SoilTestClassifier::isValid($code, $standard))->toBeTrue("$code is not a complete definition")
            ->and(config('soil_test_standards.method_aliases'))->toHaveKey($standard['test_method'])
            ->and($source['title'] ?? null)->toBeString()
            ->and($source['url'] ?? null)->toStartWith('https://');
    }
});

test('the approval flags are exactly those of the supplied file: only nitrogen and potassium classify', function () {
    $flags = array_map(fn (array $standard): array => [$standard['is_verified'] ?? null, $standard['is_active'] ?? null], config('soil_test_standards.standards'));

    expect(array_keys(array_filter($flags, fn (array $pair): bool => $pair === [true, true])))->toBe(['nitrogen', 'potassium'])
        ->and(array_keys(array_filter($flags, fn (array $pair): bool => $pair === [false, false])))->toBe(array_values(array_diff(SHIPPED_STANDARD_CODES, ['nitrogen', 'potassium'])))
        ->and(array_keys(SoilTestClassifier::approvedStandards()))->toBe(['nitrogen', 'potassium']);

    foreach (array_diff(SHIPPED_STANDARD_CODES, ['nitrogen', 'potassium']) as $code) {
        expect(SoilTestClassifier::classify(shippedResult($code, '1'))['reason'])->toBe('not_verified');
    }
});

test('dose associations name fertilizer nutrients only, and the ICAR, carbon, pH and EC definitions have none', function () {
    $associations = array_map(fn (array $standard): array => $standard['compatible_nutrient_codes'], config('soil_test_standards.standards'));

    expect(array_filter($associations))->toBe(['nitrogen' => ['N'], 'phosphorus' => ['P2O5'], 'potassium' => ['K2O']])
        ->and(array_keys(FertilizerRecommendationNutrient::availableStandards()))->toBe(['nitrogen', 'potassium'])
        ->and(FertilizerRecommendationNutrient::standardFor('N'))->toBe(['code' => 'nitrogen', 'reason' => null])
        ->and(FertilizerRecommendationNutrient::standardFor('P2O5'))->toBe(['code' => 'phosphorus', 'reason' => 'not_verified'])
        ->and(FertilizerRecommendationNutrient::standardFor('Zn'))->toBe(['code' => null, 'reason' => 'no_association']);
});

test('the scientific content of every definition is pinned until it is reviewed', function () {
    expect(array_map(SoilTestClassifier::fingerprint(...), config('soil_test_standards.standards')))->toBe([
        'nitrogen' => '430956fc003fde25167f45f2ac0af8895bb73b24b45f2ffb92171d5b34e65d99',
        'phosphorus' => 'd7b2d0b6528c7223469b309279f48e03bb493e3bdf9edb071070a3d9b33a1e30',
        'potassium' => '945675256585cf9a1fde38cc9d552f755f1ff0b311be7d9a3c8b96b296cf1a11',
        'organic_carbon' => 'f9c104cd06bfb954e70350b333fa2862b52b9158683f6f6054bf80cdd63c1a68',
        'sulphur' => 'f301e4093ed9f88ebb3e2159224f80b7710552dfa4ee7970ed56b10e69858428',
        'zinc' => '272fea0eb62152cc0f405454668b4282051d4d8cab72afe5fe4c0b47b5d59a28',
        'iron' => 'bf430c4711c985bb12ace4e44d36ebd82bf31ea4bad5f366d5dcf8a2cab841f5',
        'copper' => 'c86321543ee656a4b6b0df7c103bff9f3f89cb0839685dcfc03ac3498b0166cd',
        'manganese' => '6bf81ee344535206a29632a919d335644178ab5d19ea0f9e7461cc33876a8a4d',
        'boron' => '64cbbd9a5237eb35365f55bba19dc14d082695aa55e99c1968fab13438638ffc',
        'soil_ph' => 'f092237cb52c0665c3738a8e3aa0ddf8a7166d8bca025655e20658074030b5bb',
        'electrical_conductivity' => '78e1239e0f05beac31025ed4f833198b340521cd2e67ef83accffdc754f2381e',
    ]);
});

test('approved nitrogen and potassium values are rated at their exact published boundaries', function (string $code, string $value, string $status) {
    expect(SoilTestClassifier::classify(shippedResult($code, $value)))
        ->toBe(['state' => 'classified', 'status' => $status, 'standard_code' => $code, 'reason' => null]);
})->with([
    'N 279.99' => ['nitrogen', '279.99', 'low'],
    'N 280' => ['nitrogen', '280', 'medium'],
    'N 560' => ['nitrogen', '560', 'medium'],
    'N 560.01' => ['nitrogen', '560.01', 'high'],
    'K 107.99' => ['potassium', '107.99', 'low'],
    'K 108' => ['potassium', '108', 'medium'],
    'K 280' => ['potassium', '280', 'medium'],
    'K 280.01' => ['potassium', '280.01', 'high'],
]);

test('ICAR ratings keep all six statuses, and high is only the top rating, not excess', function (string $value, string $status) {
    approveForTest('zinc');

    expect(SoilTestClassifier::classify(shippedResult('zinc', $value))['status'])->toBe($status);
})->with([
    ['0.3', 'acute_deficient'], ['0.31', 'deficient'], ['0.9', 'latent_deficient'], ['1.2', 'marginally_sufficient'],
    ['1.8', 'adequate'], ['1.81', 'high'],
]);

test('a pH in a published gap stays unclassified (once pH is approved)', function (string $value, ?string $status) {
    approveForTest('soil_ph');

    expect(SoilTestClassifier::classify(shippedResult('soil_ph', $value)))->toMatchArray(
        $status === null ? ['state' => 'unclassified', 'reason' => 'outside_ranges', 'standard_code' => 'soil_ph'] : ['state' => 'classified', 'status' => $status]);
})->with([
    ['4.59', 'extremely_acidic'], ['4.6', 'strongly_acidic'], ['5.5', 'strongly_acidic'], ['5.55', null], ['5.6', 'moderately_acidic'],
    ['6.55', null], ['6.95', null], ['7', 'neutral'], ['7.05', null], ['7.1', 'moderately_alkaline'], ['8.5', 'moderately_alkaline'],
    ['8.51', 'strongly_alkaline'], ['14', 'strongly_alkaline'],
]);

test('phosphorus applies only to soil the same sample shows alkaline, never by inference', function (?string $ph, array $expected) {
    approveForTest('phosphorus', 'soil_ph');
    $sample = $ph === null ? [] : [shippedResult('soil_ph', $ph)];

    expect(SoilTestClassifier::classify(shippedResult('phosphorus', '12'), [], $sample))->toMatchArray($expected);
})->with([
    'pH 8.2' => ['8.2', ['state' => 'classified', 'status' => 'medium']],
    'pH 6.0' => ['6.0', ['reason' => 'not_applicable']],
    'pH 7.0 (neutral)' => ['7', ['reason' => 'not_applicable']],
    'pH 7.05 (in a gap)' => ['7.05', ['reason' => 'applicability_unknown']],
    'no pH' => [null, ['reason' => 'applicability_unknown']],
]);

test('EC is ECe from a saturated paste only, and organic carbon is Walkley-Black only', function () {
    approveForTest('electrical_conductivity', 'organic_carbon');

    expect(SoilTestClassifier::classify(shippedResult('electrical_conductivity', '3'))['status'])->toBe('very_slightly_saline')
        ->and(SoilTestClassifier::classify(shippedResult('electrical_conductivity', '3', ['test_method' => 'ec_water_1_2']))['reason'])->toBe('method_mismatch')
        ->and(SoilTestClassifier::classify(shippedResult('electrical_conductivity', '3', ['test_method' => 'ECe']))['status'])->toBe('very_slightly_saline')
        ->and(SoilTestClassifier::classify(shippedResult('organic_carbon', '0.5'))['status'])->toBe('medium')
        ->and(SoilTestClassifier::classify(shippedResult('organic_carbon', '0.5', ['test_method' => 'loss_on_ignition']))['reason'])->toBe('method_mismatch');
});

test('every status, method and source of the shipped standards has a label in English and Hindi', function (string $locale) {
    app()->setLocale($locale);
    $standards = config('soil_test_standards.standards');
    $statuses = array_unique(array_merge(...array_map(fn (array $standard): array => array_column($standard['classification_ranges'], 'status'), array_values($standards))));

    expect(array_diff($statuses, array_keys(trans('fertilizer_recommendations.labels'))))->toBe([])
        ->and(array_diff($statuses, array_keys(trans('soil_report.lab_statuses'))))->toBe([])
        ->and(array_diff(array_keys(config('soil_test_standards.method_aliases')), array_keys(trans('soil_test.methods'))))->toBe([])
        ->and(array_diff(array_column($standards, 'source'), array_keys(trans('fertilizer_recommendations.references'))))->toBe([])
        ->and(array_diff($statuses, FertilizerRecommendationNutrient::SOIL_STATUSES, ['extremely_acidic', 'strongly_acidic', 'moderately_acidic',
            'slightly_acidic', 'neutral', 'moderately_alkaline', 'strongly_alkaline', 'non_saline', 'very_slightly_saline', 'slightly_saline',
            'moderately_saline', 'strongly_saline']))->toBe([]);
})->with(['en', 'hi']);

test('the retired configuration is archived whole, never classifies, and only identical definitions are equivalent', function () {
    $archive = config('soil_test_standards_archive.standards');

    expect($archive)->toHaveCount(24)
        ->and(array_diff(array_column($archive, 'parameter_code'), SoilTestParameters::codes()))->toBe([])
        ->and(array_intersect(array_keys($archive), array_keys(SoilTestClassifier::approvedStandards())))->toBe([])
        ->and(array_map(fn (string $code): ?array => SoilTestClassifier::standard($code), array_keys($archive)))->each->toBeNull()
        ->and(array_values(array_filter(array_keys($archive), SoilTestClassifier::isEquivalentToCurrent(...))))->toBe(['n_v1', 'p_v1', 'k_v1']);
});
