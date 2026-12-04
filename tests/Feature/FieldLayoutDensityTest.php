<?php

use App\Helpers\AreaHelper;
use App\Models\AdminUser;
use App\Models\FarmCropCycle;
use App\Models\FarmCropLayout;
use App\Services\CropFieldLayoutOptions;
use App\Services\FieldLayout\FieldLayoutCalculator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

require_once __DIR__.'/../FieldLayoutFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-11-24 06:00:00');
});

test('calculates planting capacity with whole positions and actual structure counts', function (string $type, array $configuration, ?string $area, array $expected) {
    $result = app(FieldLayoutCalculator::class)->calculate($type, $configuration, $area);
    expect($result['status'])->toBe('estimated');
    expect($result['calculation_version'])->toBe(2);
    expect($result['values'])->toMatchArray($expected);
})->with([
    'broadcast' => ['random_distribution', ['units_per_m2' => 396.74], '100', ['planting_units' => 39674]],
    'rows full precision' => ['continuous_row', ['row_spacing_m' => 3, 'units_per_metre' => 3], '100', ['row_length_m' => 33, 'planting_units' => 100]],
    'rectangular' => ['rectangular', ['row_spacing_m' => 2, 'plant_spacing_m' => 1, 'units_per_position' => 2], '100', ['planting_positions' => 50, 'planting_units' => 100]],
    'square' => ['square', ['planting_distance_m' => 6, 'units_per_position' => 2], '100', ['planting_positions' => 2, 'planting_units' => 4]],
    'triangular' => ['triangular', ['planting_distance_m' => 2, 'units_per_position' => 2], '100', ['planting_positions' => 28, 'planting_units' => 56]],
    'paired' => ['paired_row', ['within_group_spacing_m' => 0.5, 'between_group_spacing_m' => 1.5, 'plant_spacing_m' => 0.5, 'units_per_position' => 2], '100', ['planting_units' => 400]],
    'grouped' => ['grouped_row', ['rows_per_group' => 3, 'within_group_spacing_m' => 0.3, 'between_group_spacing_m' => 0.6, 'plant_spacing_m' => 0.5, 'units_per_position' => 2], '100', ['planting_units' => 1000]],
    'flat bed' => ['flat_bed', ['bed_width_m' => 1, 'path_width_m' => 0.25, 'rows_per_bed' => 2, 'plant_spacing_m' => 0.5, 'units_per_position' => 2], '100', ['planting_units' => 640]],
    'single bed' => ['raised_bed_single_row', ['bed_width_m' => 1, 'path_width_m' => 0.25, 'plant_spacing_m' => 0.5, 'units_per_position' => 2], '100', ['planting_units' => 320]],
    'ridge density' => ['ridge_furrow', ['ridge_spacing_m' => 1, 'units_per_metre' => 10], '100', ['planting_units' => 1000]],
    'ridge spacing takes priority' => ['ridge_furrow', ['ridge_spacing_m' => 1, 'plant_spacing_m' => 0.5, 'units_per_position' => 2, 'units_per_metre' => 10], '100', ['planting_units' => 400]],
    'trench' => ['trench', ['trench_spacing_m' => 1, 'units_per_metre' => 10], '100', ['planting_units' => 1000]],
    'bower' => ['bower', ['row_spacing_m' => 2, 'plant_spacing_m' => 1, 'units_per_position' => 2], '100', ['planting_units' => 100]],
    'pole acre' => ['pole_based', ['support_row_spacing_m' => 3, 'support_spacing_m' => 3, 'plants_per_support' => 4], '4046.8564224', ['supports' => 449, 'planting_units' => 1796, 'units_per_acre' => 1796]],
    'pole usable 90%' => ['pole_based', ['support_row_spacing_m' => 3, 'support_spacing_m' => 3, 'plants_per_support' => 4, 'usable_area_pct' => 90], '4046.8564224', ['supports' => 404, 'planting_units' => 1616, 'units_per_acre' => 1796]],
    'grow bags without area' => ['grow_bag', ['container_count' => 1000, 'plants_per_container' => 2], null, ['planting_units' => 2000]],
    'containers' => ['container', ['container_count' => 1000, 'plants_per_container' => 2], null, ['planting_units' => 2000]],
    'racks' => ['rack_shelf', ['rack_count' => 3, 'levels_per_rack' => 4, 'units_per_level' => 20], null, ['planting_units' => 240]],
    'hanging' => ['hanging_bag', ['support_count' => 5, 'units_per_support' => 20], null, ['planting_units' => 100]],
    'raft' => ['floating_raft', ['raft_count' => 3, 'sites_per_raft' => 20, 'units_per_site' => 2], null, ['planting_sites' => 60, 'planting_units' => 120]],
    'channel' => ['channel_based', ['channel_count' => 2, 'sites_per_channel' => 20, 'units_per_site' => 2], null, ['planting_units' => 80]],
    'tower' => ['vertical_tower', ['tower_count' => 2, 'sites_per_tower' => 20, 'units_per_site' => 2], null, ['planting_units' => 80]],
    'tray' => ['tray', ['tray_count' => 10, 'cells_per_tray' => 104, 'units_per_site' => 2], null, ['planting_units' => 2080]],
]);

test('missing density preserves geometry and does not invent a planting count', function () {
    $calculator = app(FieldLayoutCalculator::class);
    $rows = $calculator->calculate('individual_row', ['row_spacing_m' => 2, 'plant_spacing_m' => 1], '100');
    expect($rows['values'])->toMatchArray(['planting_positions' => 50, 'planting_units' => null]);
    expect($rows['warnings'])->toContain('density_not_set');
    $sites = $calculator->calculate('channel_based', ['channel_count' => 2, 'sites_per_channel' => 20], null);
    expect($sites['status'])->toBe('estimated');
    expect($sites['values'])->toMatchArray(['planting_sites' => 40, 'planting_units' => null]);
    expect($calculator->calculate('grow_bag', ['plants_per_container' => 2], '100')['status'])->toBe('manual_required');
    expect($calculator->calculate('random_distribution', [], '100')['values']['planting_units'])->toBeNull();
});

test('usable area and optional extras apply once and counts round down before extra rounds up', function () {
    $result = app(FieldLayoutCalculator::class)->calculate('random_distribution', ['units_per_m2' => 1.9, 'usable_area_pct' => 90, 'gap_filling_pct' => 50], '1');
    expect($result['effective_area_sqm'])->toBe('0.9');
    expect($result['assumptions'])->toContain('usable_area_pct_applied');
    expect($result['values'])->toMatchArray(['planting_units' => 1, 'planting_units_with_extra' => 2]);
    $exact = app(FieldLayoutCalculator::class)->calculate('random_distribution', ['units_per_m2' => 100, 'gap_filling_pct' => 10], '1');
    expect($exact['values']['planting_units_with_extra'])->toBe(110);
});

test('registry validates density and farmer scopes without changing old configurations', function (string $type, array $configuration, string $scope, ?string $error) {
    $errors = CropFieldLayoutOptions::configurationErrors($type, $configuration, $scope);
    if ($error === null) {
        expect($errors)->toBe([]);
    } else {
        expect($errors)->toHaveKey('configuration.'.$error);
    }
})->with([
    'old broadcast' => ['random_distribution', [], 'master', null],
    'broadcast density' => ['random_distribution', ['units_per_m2' => 10, 'gap_filling_pct' => 0], 'master', null],
    'density zero' => ['random_distribution', ['units_per_m2' => 0], 'master', 'units_per_m2'],
    'unknown' => ['random_distribution', ['unknown' => 1], 'master', 'unknown'],
    'wrong type' => ['random_distribution', ['units_per_position' => 2], 'master', 'units_per_position'],
    'master usable rejected' => ['random_distribution', ['usable_area_pct' => 90], 'master', 'usable_area_pct'],
    'farmer usable' => ['random_distribution', ['usable_area_pct' => 90], 'farmer', null],
    'usable zero' => ['random_distribution', ['usable_area_pct' => 0], 'farmer', 'usable_area_pct'],
    'usable above 100' => ['random_distribution', ['usable_area_pct' => 101], 'farmer', 'usable_area_pct'],
    'negative extra' => ['random_distribution', ['gap_filling_pct' => -1], 'master', 'gap_filling_pct'],
    'excess extra' => ['random_distribution', ['gap_filling_pct' => 101], 'master', 'gap_filling_pct'],
    'master count rejected' => ['grow_bag', ['plants_per_container' => 2, 'container_count' => 1000], 'master', 'container_count'],
    'farmer count' => ['grow_bag', ['plants_per_container' => 2, 'container_count' => 1000], 'farmer', null],
    'fractional count' => ['grow_bag', ['plants_per_container' => 2, 'container_count' => 1.5], 'farmer', 'container_count'],
    'zero site multiplier' => ['floating_raft', ['sites_per_raft' => 20, 'units_per_site' => 0], 'master', 'units_per_site'],
    'wrong count type' => ['tray', ['cells_per_tray' => 104, 'tower_count' => 2], 'farmer', 'tower_count'],
]);

test('farmer saves trusted master density and usable area while preview and reads record no usage', function () {
    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('broadcast', 'Broadcast', 'छिटकवां', ['establishment_type' => 'direct_sowing']);
    chooseSowingMethod($this, $setup, 'broadcast');
    $master = layoutMaster('random_distribution', ['units_per_m2' => 10, 'gap_filling_pct' => 5], 'Broadcast', 'छिटकवां');
    $get = $this->getJson($setup['url'])->assertOk();
    $fields = collect($get->json('data.layouts.0.fields'))->keyBy('key');
    expect($fields['units_per_m2'])->toMatchArray(['editable' => false, 'scope' => 'master', 'label' => 'Seeds per m²']);
    expect($fields['usable_area_pct'])->toMatchArray(['editable' => true, 'scope' => 'farmer']);
    $this->postJson($setup['url'].'/preview', ['crop_field_layout_id' => $master->id, 'configuration' => ['usable_area_pct' => 90]])
        ->assertOk()->assertJsonPath('data.calculation_result.values.planting_units', 90000);
    $this->assertDatabaseCount('farm_crop_layouts', 0);
    $this->postJson($setup['url'].'/preview', ['crop_field_layout_id' => $master->id, 'configuration' => ['units_per_m2' => 11]])
        ->assertUnprocessable()->assertJsonValidationErrors('configuration.units_per_m2');
    $this->putJson($setup['url'], ['crop_field_layout_id' => $master->id, 'configuration' => ['usable_area_pct' => 90], 'revision' => 0])
        ->assertOk()->assertJsonPath('data.field_layout.plan.calculation_result.values.planting_units', 90000)
        ->assertJsonPath('data.field_layout.plan.calculation_result.values.planting_units_with_extra', 94500);
    $plan = FarmCropLayout::sole();
    $this->assertDatabaseHas('farm_crop_layouts', ['id' => $plan->id, 'revision' => 1]);
    $this->assertDatabaseHas('farm_crop_activity_smart_actions', ['farm_crop_activity_id' => $setup['activity']->id, 'action' => 'field_layout_spacing']);
    $saved = $plan->calculation_result;
    $master->update(['configuration' => ['units_per_m2' => 20, 'gap_filling_pct' => 5]]);
    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.plan.is_stale', false)->assertJsonPath('data.plan.template_changed', true)
        ->assertJsonPath('data.plan.calculation_result.values.planting_units', 90000);
    expect($plan->fresh()->calculation_result)->toBe($saved);
    $this->postJson($setup['url'].'/preview', ['crop_field_layout_id' => $master->id, 'configuration' => ['usable_area_pct' => 90]])
        ->assertOk()->assertJsonPath('data.calculation_result.values.planting_units', 90000);
    $this->withHeader('X-Locale', 'hi')->getJson($setup['url'])->assertOk()->assertJsonPath('data.layouts.0.fields.0.label', 'बीज प्रति वर्ग मीटर');
});

test('farmer may edit per-container density and actual counts and completed crops remain read only', function () {
    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('planting', 'Planting', 'रोपाई', ['establishment_type' => 'transplanting']);
    chooseSowingMethod($this, $setup, 'planting');
    $master = layoutMaster('grow_bag', ['plants_per_container' => 2], 'Grow Bags', 'ग्रो बैग');
    $this->putJson($setup['url'], ['crop_field_layout_id' => $master->id, 'configuration' => ['plants_per_container' => 3, 'container_count' => 1000], 'revision' => 0])
        ->assertOk()->assertJsonPath('data.field_layout.plan.calculation_result.values.planting_units', 3000);
    FarmCropCycle::whereKey($setup['cycle_id'])->update(['status' => 'completed']);
    $this->putJson($setup['url'], ['crop_field_layout_id' => $master->id, 'configuration' => ['plants_per_container' => 2, 'container_count' => 1000], 'revision' => 1])->assertConflict();
});

test('old saved calculation results retain version one after reads', function () {
    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('line_sowing', 'Rows', 'कतार');
    chooseSowingMethod($this, $setup, 'line_sowing');
    $master = layoutMaster('continuous_row', ['row_spacing_m' => 0.25], 'Rows', 'कतार');
    $this->putJson($setup['url'], ['crop_field_layout_id' => $master->id, 'configuration' => ['row_spacing_m' => 0.25], 'revision' => 0])->assertOk();
    $plan = FarmCropLayout::sole();
    $old = ['status' => 'estimated', 'result_type' => 'row_length', 'values' => ['row_length_m' => 40000], 'area_sqm' => '10000', 'calculation_version' => 1];
    $plan->update(['calculation_result' => $old]);
    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.plan.calculation_result', $old);
    expect($plan->fresh()->calculation_result)->toBe($old);
});

test('admin preview shares the calculator and rejects farmer-only fields with the standard envelope', function () {
    $admin = AdminUser::factory()->create();
    $this->withToken($admin->createToken('test', ['admin'])->plainTextToken);
    $preview = $this->postJson('/api/admin/crop-field-layouts/preview', ['layout_type' => 'pole_based',
        'configuration' => ['support_row_spacing_m' => 3, 'support_spacing_m' => 3, 'plants_per_support' => 4]])
        ->assertOk()->assertJsonPath('data.values.planting_units', 1796)->assertJsonPath('data.values.units_per_acre', 1796);
    expect(array_keys($preview->json()))->toBe(['status', 'data', 'pagination', 'message']);
    $this->postJson('/api/admin/crop-field-layouts/preview', ['layout_type' => 'grow_bag',
        'configuration' => ['plants_per_container' => 2, 'container_count' => 1000]])->assertUnprocessable()->assertJsonValidationErrors('configuration.container_count');
    $this->assertDatabaseCount('crop_field_layouts', 0);
});

test('farmer preview and save expose matching density results for each handoff example', function (string $type, array $masterConfiguration, array $farmerConfiguration, string $area, string $unit, int $expected) {
    $setup = fieldLayoutSetup($this);
    $establishment = $type === 'grow_bag' ? 'transplanting' : 'direct_sowing';
    layoutSowingMethod('example_method', 'Example Method', 'उदाहरण विधि', ['establishment_type' => $establishment]);
    chooseSowingMethod($this, $setup, 'example_method');
    $layout = layoutMaster($type, $masterConfiguration, 'Example Layout', 'उदाहरण व्यवस्था');
    $cycle = FarmCropCycle::findOrFail($setup['cycle_id']);
    $snapshot = $cycle->planning_snapshot;
    $snapshot['boundary']['square_metres'] = AreaHelper::toSquareMeters($area, $unit);
    $cycle->forceFill(['cultivated_area' => $area, 'area_unit' => $unit, 'planning_snapshot' => $snapshot])->save();
    $get = $this->getJson($setup['url'])->assertOk();
    $request = ['crop_field_layout_id' => $layout->id, 'configuration' => $farmerConfiguration];
    $preview = $this->postJson($setup['url'].'/preview', $request)->assertOk()
        ->assertJsonPath('data.calculation_result.values.planting_units', $expected);
    $saved = $this->putJson($setup['url'], [...$request, 'revision' => 0])->assertOk()
        ->assertJsonPath('data.field_layout.plan.calculation_result.values.planting_units', $expected);
    expect($saved->json('data.field_layout.plan.calculation_result'))->toBe($preview->json('data.calculation_result'));
    expect(FarmCropLayout::sole()->calculation_result['values']['planting_units'])->toBe($expected);
})->with([
    'broadcast' => ['random_distribution', ['units_per_m2' => 10, 'gap_filling_pct' => 5], [], '0.01', 'ha', 1000],
    'rows' => ['continuous_row', ['row_spacing_m' => 0.25, 'units_per_metre' => 10], ['row_spacing_m' => 0.25], '0.01', 'ha', 4000],
    'pole' => ['pole_based', ['support_row_spacing_m' => 3, 'support_spacing_m' => 3, 'plants_per_support' => 4],
        ['support_row_spacing_m' => 3, 'support_spacing_m' => 3, 'plants_per_support' => 4], '1', 'acre', 1796],
    'grow bag' => ['grow_bag', ['plants_per_container' => 2], ['plants_per_container' => 2, 'container_count' => 1000], '0.01', 'ha', 2000],
]);
