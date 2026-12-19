<?php

use App\Models\CropVariety;
use App\Models\FarmCropCycle;
use App\Models\Region;
use App\Models\Season;
use App\Models\SoilTestResult;
use App\Services\SoilReport\FertilizerGuidance;
use App\Services\SoilReport\SoilTestRating;
use App\Services\SoilTest\SoilTestParameters;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilReportFixtures.php';

beforeEach(function () {
    useSoilStandards(['phosphorus_in' => reportPhosphorusStandard()]);
    $this->setup = soilTestSetup($this, ['soil_test']);
    $this->cycle = FarmCropCycle::query()->with('farm')->findOrFail($this->setup['cycle_id']);
    $this->cycle->forceFill(['cultivated_area' => '2', 'area_unit' => 'acre'])->save();
});

/**
 * Guidance for the test cycle with the given results (null: no soil test).
 *
 * @param  list<SoilTestResult>|null  $results
 */
function guidance(FarmCropCycle $cycle, ?array $results): array
{
    $byCode = $results === null ? null : collect($results)->keyBy('parameter_code');
    $ratings = [];
    foreach (SoilTestParameters::codes() as $code) {
        $ratings[$code] = app(SoilTestRating::class)->rate($code, $byCode?->get($code), $cycle->farm->state_id);
    }

    return app(FertilizerGuidance::class)->forCycle($cycle->fresh('farm'), $byCode, $ratings);
}

test('the most specific applicable recommendation wins; inactive, unverified and other ones are ignored', function () {
    $cycle = $this->cycle;
    $otherVariety = CropVariety::factory()->for($cycle->crop)->withNames()->create();
    $otherState = Region::factory()->create();
    $all = reportRecommendation($cycle, ['N' => ['100', []]]);
    reportRecommendation($cycle, ['N' => ['110', []]], ['season_scope' => 'specific'], ['seasons' => [$cycle->season_id]]);
    $variety = reportRecommendation($cycle, ['N' => ['120', []]], ['variety_scope' => 'specific'], ['varieties' => [$cycle->crop_variety_id]]);
    reportRecommendation($cycle, ['N' => ['130', []]], ['variety_scope' => 'specific'], ['varieties' => [$otherVariety->id]]);
    reportRecommendation($cycle, ['N' => ['140', []]], ['region_scope' => 'specific', 'variety_scope' => 'specific'],
        ['regions' => [$otherState->id], 'varieties' => [$cycle->crop_variety_id]]);
    reportRecommendation($cycle, ['N' => ['150', []]], ['irrigation_condition' => 'irrigated', 'variety_scope' => 'specific'], ['varieties' => [$cycle->crop_variety_id]]);
    reportRecommendation($cycle, ['N' => ['160', []]], ['is_active' => false, 'variety_scope' => 'specific', 'season_scope' => 'specific'],
        ['varieties' => [$cycle->crop_variety_id], 'seasons' => [$cycle->season_id]]);
    reportRecommendation($cycle, ['N' => ['170', []]], ['is_verified' => false, 'is_active' => false, 'variety_scope' => 'specific', 'season_scope' => 'specific'],
        ['varieties' => [$cycle->crop_variety_id], 'seasons' => [$cycle->season_id]]);

    expect(guidance($cycle, null))->toMatchArray(['status' => 'ok', 'recommendation_id' => $variety->id]);

    // The state's own recommendation beats All India once variety and season are equal.
    $state = reportRecommendation($cycle, ['N' => ['180', []]], ['region_scope' => 'specific', 'variety_scope' => 'specific'],
        ['regions' => [$cycle->farm->state_id], 'varieties' => [$cycle->crop_variety_id]]);
    expect(guidance($cycle, null)['recommendation_id'])->toBe($state->id)->and($all->id)->toBeInt();
});

test('a remaining tie goes to the recommendation listing fewer values, then the lowest id', function () {
    $cycle = $this->cycle;
    $other = Season::factory()->withNames()->create(['is_active' => true]);
    reportRecommendation($cycle, ['N' => ['100', []]], ['season_scope' => 'specific'], ['seasons' => [$cycle->season_id, $other->id]]);
    $narrow = reportRecommendation($cycle, ['N' => ['110', []]], ['season_scope' => 'specific'], ['seasons' => [$cycle->season_id]]);
    reportRecommendation($cycle, ['N' => ['120', []]], ['season_scope' => 'specific'], ['seasons' => [$cycle->season_id]]);

    expect(guidance($cycle, null)['recommendation_id'])->toBe($narrow->id);
});

test('without an applicable recommendation the state is no_recommendation', function () {
    expect(guidance($this->cycle, null))->toMatchArray(['status' => 'no_recommendation', 'recommendation_id' => null, 'nutrients' => []]);
});

test('the level row of the nutrient\'s linked standard is used, else the General quantity with the reason', function () {
    reportRecommendation($this->cycle, ['P2O5' => ['50', ['low' => '60', 'medium' => '40']]]);
    $basis = fn (?array $results): array => guidance($this->cycle, $results)['nutrients'][0];

    expect($basis([reportResult('phosphorus', '8', 'kg_ha')]))->toMatchArray(['per_ha' => '60.0'])
        ->and($basis([reportResult('phosphorus', '8', 'kg_ha')])['basis'])->toMatchArray(['code' => 'soil_test', 'standard_code' => 'phosphorus_in',
            'level' => ['code' => 'low', 'label' => 'Low', 'light' => 'red', 'range_label' => '< 10'], 'same_standard_as_soil_test' => true,
            'label' => 'Your soil Phosphate is Low'])
        ->and($basis([reportResult('phosphorus', '30', 'kg_ha')]))->toMatchArray(['per_ha' => '50.0'])
        ->and($basis([reportResult('phosphorus', '30', 'kg_ha')])['basis'])->toMatchArray(['code' => 'general', 'reason' => 'no_level_row'])
        ->and($basis([])['basis']['reason'])->toBe('not_tested')
        ->and($basis(null)['basis']['reason'])->toBe('no_soil_test')
        ->and($basis([reportResult('phosphorus', '8', 'kg_ha', 'p2o5')])['basis'])->toMatchArray(['reason' => 'not_rated', 'rating_reason' => 'basis_mismatch']);

    // The standard comes through the nutrient link: without it only General is used.
    updateSoilStandard('phosphorus_in', ['nutrient_codes' => []]);
    expect($basis([reportResult('phosphorus', '8', 'kg_ha')])['basis'])->toMatchArray(['code' => 'general', 'reason' => 'no_standard', 'standard_code' => null]);
});

test('a state standard in the soil test section does not change the quantity standard, and both are named', function () {
    reportRecommendation($this->cycle, ['P2O5' => ['50', ['low' => '60', 'medium' => '40']]]);
    addSoilStandards(['phosphorus_rj' => reportPhosphorusStandard(['region_scope' => 'specific', 'region_ids' => [$this->cycle->farm->state_id],
        'compatible_nutrient_codes' => [], 'classification_ranges' => [
            ['status' => 'high', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
        ]])]);

    $nutrient = guidance($this->cycle, [reportResult('phosphorus', '8', 'kg_ha')])['nutrients'][0];

    expect($nutrient['per_ha'])->toBe('60.0')
        ->and($nutrient['basis'])->toMatchArray(['code' => 'soil_test', 'standard_code' => 'phosphorus_in', 'same_standard_as_soil_test' => false])
        ->and($nutrient['basis']['level']['code'])->toBe('low');
});

test('products: percent_ww maths, liquids ask an expert, other nutrients listed and never subtracted, solids first by content, at most three', function () {
    reportRecommendation($this->cycle, ['N' => ['100', []], 'P2O5' => ['60', []], 'K2O' => ['40', []]]);
    $dap = reportFertilizer('DAP', ['N' => ['18', 'percent_ww'], 'P2O5' => ['46', 'percent_ww']]);
    $ssp = reportFertilizer('SSP', ['P2O5' => ['16', 'percent_ww'], 'S' => ['11', 'percent_ww']]);
    // A liquid with more content still comes after every solid.
    $liquid = reportFertilizer('Liquid P', ['P2O5' => ['60', 'percent_wv']]);
    reportFertilizer('Draft P', ['P2O5' => ['50', 'percent_ww']])->forceFill(['is_active' => false])->save();

    $nutrients = collect(guidance($this->cycle, null)['nutrients'])->keyBy('code');
    $phosphate = $nutrients['P2O5'];

    expect(array_column($phosphate['products'], 'id'))->toBe([$dap->id, $ssp->id, $liquid->id])
        ->and($phosphate['products'][0])->toMatchArray(['name' => 'DAP', 'state' => 'ok', 'per_ha' => '130', 'for_field' => '106',
            'content_unit_label' => '% w/w',
            'also' => [['code' => 'N', 'short_label' => 'Nitrogen', 'content' => '18', 'content_unit' => 'percent_ww', 'content_unit_label' => '% w/w']]])
        ->and($phosphate['products'][2])->toMatchArray(['state' => 'ask_expert', 'per_ha' => null, 'for_field' => null, 'content_unit_label' => '% w/v'])
        ->and($phosphate)->toMatchArray(['per_ha' => '60.0', 'for_field' => '48.6', 'state' => 'ok',
            'unit' => 'kg', 'unit_label' => 'kg', 'area_unit' => 'ha', 'area_unit_label' => 'ha'])
        ->and($phosphate['products'][0])->toMatchArray(['unit' => 'kg', 'unit_label' => 'kg', 'area_unit' => 'ha', 'area_unit_label' => 'ha'])
        // DAP's nitrogen is not subtracted from the nitrogen quantity.
        ->and($nutrients['N'])->toMatchArray(['per_ha' => '100.0', 'state' => 'ok'])
        ->and($nutrients['K2O'])->toMatchArray(['per_ha' => '40.0', 'for_field' => '32.4', 'state' => 'no_product', 'products' => []]);

    // A third solid takes the last slot from the liquid.
    $weak = reportFertilizer('Weak P', ['P2O5' => ['5', 'percent_ww']]);
    expect(array_column(guidance($this->cycle, null)['nutrients'][1]['products'], 'id'))->toBe([$dap->id, $ssp->id, $weak->id]);
});

test('an area unit without a conversion gives per-hectare amounts only', function () {
    reportRecommendation($this->cycle, ['P2O5' => ['60', []]]);
    reportFertilizer('DAP', ['P2O5' => ['46', 'percent_ww']]);
    $this->cycle->forceFill(['area_unit' => 'bigha_regional'])->save();

    $guidance = guidance($this->cycle, null);

    expect($guidance['area'])->toMatchArray(['hectares' => null, 'reason' => 'area_unit_unknown'])
        ->and($guidance['nutrients'][0])->toMatchArray(['per_ha' => '60.0', 'for_field' => null])
        ->and($guidance['nutrients'][0]['products'][0])->toMatchArray(['per_ha' => '130', 'for_field' => null]);
});
