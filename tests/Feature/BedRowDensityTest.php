<?php

use App\Models\AdminUser;
use App\Models\CropFieldLayout;
use App\Services\CropFieldLayoutOptions;
use App\Services\FieldLayout\FieldLayoutCalculator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

const BED_ACRE_SQM = '4046.8564224';

/** A continuous-row multi-row raised bed: bed 0.375 m, path 0.3 m, 2 rows (as crop_field_layouts id 3, wheat). */
function continuousBed(array $overrides = []): array
{
    return ['bed_width_m' => 0.375, 'path_width_m' => 0.3, 'rows_per_bed' => 2, 'row_spacing_m' => 0.2,
        'planting_pattern' => 'continuous_row', ...$overrides];
}

test('a continuous-row bed without plant spacing uses full-precision row length × units per metre', function () {
    $result = app(FieldLayoutCalculator::class)->calculate('raised_bed_multi_row', continuousBed(['units_per_metre' => 60, 'gap_filling_pct' => 5]), BED_ACRE_SQM);

    // 4046.8564224 × 2 ÷ 0.675 = 11,990.69 m of row; × 60 = 719,441.17 → 719,441 (the floored 11,990 m would give 719,400).
    expect($result['values'])->toMatchArray(['row_length_m' => 11990, 'planting_units' => 719441, 'planting_units_with_extra' => 755414]);
    expect($result['status'])->toBe('estimated');
    expect($result['warnings'])->not->toContain('density_not_set');
});

test('a bed with plant spacing still uses positions × units per position', function () {
    $result = app(FieldLayoutCalculator::class)->calculate('raised_bed_multi_row',
        continuousBed(['planting_pattern' => 'individual_plants', 'plant_spacing_m' => 0.1, 'units_per_position' => 2, 'units_per_metre' => 60]), BED_ACRE_SQM);

    // 11,990.69 m ÷ 0.1 = 119,906 positions × 2.
    expect($result['values'])->toMatchArray(['planting_positions' => 119906, 'planting_units' => 239812]);
});

test('a bed without any density returns density_not_set', function () {
    $result = app(FieldLayoutCalculator::class)->calculate('raised_bed_multi_row', continuousBed(), BED_ACRE_SQM);

    expect($result['values']['planting_units'])->toBeNull();
    expect($result['warnings'])->toContain('density_not_set');
});

test('flat and single-row raised beds without plant spacing use units per metre', function (string $type, array $configuration, int $units) {
    expect(app(FieldLayoutCalculator::class)->calculate($type, $configuration, BED_ACRE_SQM)['values']['planting_units'])->toBe($units);
})->with([
    // 4046.8564224 × 3 ÷ 1.5 = 8,093.71 m × 40.
    'flat bed' => ['flat_bed', ['bed_width_m' => 1, 'path_width_m' => 0.5, 'rows_per_bed' => 3, 'units_per_metre' => 40], 323748],
    // 4046.8564224 ÷ 1.2 = 3,372.38 m × 5.
    'single-row raised bed' => ['raised_bed_single_row', ['bed_width_m' => 0.9, 'path_width_m' => 0.3, 'units_per_metre' => 5], 16861],
]);

test('the three bed types offer units per metre as an optional, master-only field', function (string $type) {
    $field = collect(CropFieldLayoutOptions::definition($type)['fields'])->firstWhere('key', 'units_per_metre');

    expect($field)->toMatchArray(['required' => false, 'farmer_editable' => false, 'storage_unit' => 'count/m']);
})->with(['flat_bed', 'raised_bed_single_row', 'raised_bed_multi_row']);

test('a continuous-row bed becomes calculator ready once units per metre is set', function () {
    $token = AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken;
    $layout = CropFieldLayout::factory()->active()->create(['layout_type' => 'raised_bed_multi_row', 'configuration' => continuousBed()]);
    $this->withToken($token)->getJson('/api/admin/crop-field-layouts/'.$layout->id)->assertOk()
        ->assertJsonPath('data.calculator_ready', false)->assertJsonPath('data.calculator_issues', ['density_missing']);

    $layout->forceFill(['configuration' => continuousBed(['units_per_metre' => 60])])->save();

    $this->getJson('/api/admin/crop-field-layouts/'.$layout->id)->assertOk()
        ->assertJsonPath('data.calculator_ready', true)->assertJsonPath('data.calculator_issues', []);
    $this->postJson('/api/admin/crop-field-layouts/preview', ['layout_type' => 'raised_bed_multi_row', 'configuration' => continuousBed(['units_per_metre' => 60])])
        ->assertOk()->assertJsonPath('data.values.planting_units', 719441);
});

test('preview and review carry the same calculator readiness as the list', function () {
    $this->withToken(AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken);

    // A structure layout is ready once its per-structure density is set, though the preview has no farmer count.
    $this->postJson('/api/admin/crop-field-layouts/preview', ['layout_type' => 'grow_bag', 'configuration' => ['plants_per_container' => 2]])
        ->assertOk()->assertJsonPath('data.values.planting_units', null)
        ->assertJsonPath('data.calculator_ready', true)->assertJsonPath('data.calculator_issues', [])->assertJsonPath('data.calculator_issue_labels', []);
    $this->postJson('/api/admin/crop-field-layouts/preview', ['layout_type' => 'raised_bed_multi_row', 'configuration' => continuousBed()])
        ->assertOk()->assertJsonPath('data.calculator_ready', false)->assertJsonPath('data.calculator_issues', ['density_missing'])
        ->assertJsonPath('data.calculator_issue_labels.density_missing', 'Planting density is not set');

    $layout = CropFieldLayout::factory()->create(['is_active' => false, 'layout_type' => 'raised_bed_multi_row', 'configuration' => continuousBed(['units_per_metre' => 60])]);
    $review = $this->getJson('/api/admin/crop-field-layouts/'.$layout->id.'/review')->assertOk()->json('data.layout_configuration');
    expect($review)->toMatchArray(['calculator_ready' => false, 'calculator_issues' => ['inactive']]);
    expect($review['density_preview']['values']['planting_units'])->toBe(719441);
});
