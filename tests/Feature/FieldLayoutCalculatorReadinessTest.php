<?php

use App\Models\AdminUser;
use App\Models\CropFieldLayout;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

function readinessAdminToken(): string
{
    return AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken;
}

test('layout calculator readiness follows the 1-acre calculation and the structure density registry', function (string $type, array $configuration, bool $ready, array $issues) {
    $layout = CropFieldLayout::factory()->active()->create(['layout_type' => $type, 'configuration' => $configuration]);
    $response = $this->withToken(readinessAdminToken())->getJson('/api/admin/crop-field-layouts/'.$layout->id)->assertOk()
        ->assertJsonPath('data.calculator_ready', $ready)->assertJsonPath('data.calculator_issues', $issues);
    expect(array_keys($response->json('data.calculator_issue_labels') ?? []))->toBe($issues);
    $this->getJson('/api/admin/crop-field-layouts')->assertOk()->assertJsonPath('data.0.calculator_ready', $ready)
        ->assertJsonPath('data.0.calculator_issues', $issues);
})->with([
    'continuous row with units per metre' => ['continuous_row', ['row_spacing_m' => 0.225, 'units_per_metre' => 50], true, []],
    'continuous row without density' => ['continuous_row', ['row_spacing_m' => 0.225], false, ['density_missing']],
    'random distribution with units per m2' => ['random_distribution', ['units_per_m2' => 120], true, []],
    'random distribution without density' => ['random_distribution', [], false, ['density_missing']],
    'individual rows with units per position' => ['individual_row', ['row_spacing_m' => 0.6, 'plant_spacing_m' => 0.3, 'units_per_position' => 2], true, []],
    'individual rows without units per position' => ['individual_row', ['row_spacing_m' => 0.6, 'plant_spacing_m' => 0.3], false, ['density_missing']],
    'pole based' => ['pole_based', ['support_row_spacing_m' => 2, 'support_spacing_m' => 2, 'plants_per_support' => 2], true, []],
    'grow bag' => ['grow_bag', ['plants_per_container' => 1], true, []],
    'rack shelf' => ['rack_shelf', ['growing_unit_type' => 'bag', 'levels_per_rack' => 4, 'units_per_level' => 10], true, []],
    'channel without units per site' => ['channel_based', ['sites_per_channel' => 20], false, ['density_missing']],
    'channel with units per site' => ['channel_based', ['sites_per_channel' => 20, 'units_per_site' => 1], true, []],
    'continuous-row bed without plant spacing' => ['raised_bed_multi_row', ['bed_width_m' => 0.375, 'path_width_m' => 0.3,
        'rows_per_bed' => 2, 'row_spacing_m' => 0.2, 'planting_pattern' => 'continuous_row'], false, ['density_missing']],
    'floor bed' => ['floor_bed', ['bed_width_m' => 1, 'path_width_m' => 0.5], false, ['not_supported']],
    'quincunx' => ['quincunx', [], false, ['not_supported']],
    'incomplete draft configuration' => ['individual_row', ['row_spacing_m' => 0.6], false, ['density_missing']],
]);

test('an inactive layout reports inactive together with its density issue', function () {
    $layout = CropFieldLayout::factory()->finalized()->create(['layout_type' => 'continuous_row', 'configuration' => ['row_spacing_m' => 0.225]]);
    $this->withToken(readinessAdminToken())->getJson('/api/admin/crop-field-layouts/'.$layout->id)->assertOk()
        ->assertJsonPath('data.calculator_ready', false)->assertJsonPath('data.calculator_issues', ['inactive', 'density_missing'])
        ->assertJsonPath('data.calculator_issue_labels.inactive', 'Layout is inactive');
    $ready = CropFieldLayout::factory()->finalized()->create(['layout_type' => 'grow_bag', 'configuration' => ['plants_per_container' => 1]]);
    $this->getJson('/api/admin/crop-field-layouts/'.$ready->id)->assertOk()->assertJsonPath('data.calculator_issues', ['inactive']);
});

test('layout readiness adds no queries per listed layout', function () {
    $token = readinessAdminToken();
    $count = function () use ($token): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($token)->getJson('/api/admin/crop-field-layouts')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    CropFieldLayout::factory()->active()->create(['layout_type' => 'continuous_row', 'configuration' => ['row_spacing_m' => 0.225, 'units_per_metre' => 50]]);
    $count(); // The first request also resolves the token.
    $one = $count();
    CropFieldLayout::factory()->active()->count(4)->create(['layout_type' => 'grow_bag', 'configuration' => ['plants_per_container' => 1]]);
    expect($count())->toBe($one);
});
