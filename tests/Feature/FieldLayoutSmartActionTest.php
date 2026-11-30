<?php

use App\Models\ActivityCategory;
use App\Models\Crop;
use App\Models\CropActivityTemplate;
use App\Models\CropFieldLayout;
use App\Models\CropVariety;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropLayout;
use App\Models\KnowledgeSource;
use App\Models\SowingMethod;
use App\Models\User;
use App\Services\FieldLayout\FieldLayoutCalculator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/../FarmCropFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026 on 1 hectare (10,000 m²).
    $this->travelTo('2026-11-24 06:00:00');
});

/** A published sowing method for all crops, with English and Hindi text. */
function layoutSowingMethod(string $code, string $title, string $hindi, array $attributes = []): SowingMethod
{
    $method = SowingMethod::factory()->create(['code' => $code, 'slug' => str_replace('_', '-', $code), 'is_active' => true, ...$attributes]);
    $method->translations()->createMany([
        ['locale' => 'en', 'title' => $title, 'short_description' => "$title in short.", 'description' => "All about $title."],
        ['locale' => 'hi', 'title' => $hindi, 'short_description' => "$hindi संक्षेप में।", 'description' => "$hindi का विवरण।"],
    ]);

    return $method;
}

/** An active, finalized layout master for all crops with English and Hindi titles. */
function layoutMaster(string $type, array $configuration, string $title, string $hindi, array $attributes = []): CropFieldLayout
{
    $layout = CropFieldLayout::factory()->active()->create(['layout_type' => $type, 'configuration' => $configuration,
        'crop_scope' => 'all', ...$attributes]);
    $layout->translations()->where('locale', 'en')->update(['title' => $title]);
    $layout->translations()->where('locale', 'hi')->update(['title' => $hindi]);

    return $layout;
}

/**
 * An active crop with a generated timeline. Its "Crop and Sowing Plan" activity offers `$actions`;
 * with `$sowingElsewhere` a second, later activity offers Sowing / Planting Method.
 */
function fieldLayoutSetup(TestCase $test, array $actions = ['sowing_planting_method', 'field_layout_spacing'], bool $sowingElsewhere = false): array
{
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $category = ActivityCategory::factory()->withNames('Sowing', 'बुवाई')->create(['is_active' => true, 'icon' => 'SeedIcon']);
    $template = function (string $title, string $hindi, array $smartActions, int $start) use ($context, $category): CropActivityTemplate {
        $template = CropActivityTemplate::factory()->for($context['crop'], 'crop')->for($category, 'category')->withTitles($title, $hindi)
            ->create(['season_scope' => 'all', 'is_active' => true, 'schedule_type' => 'before_sowing',
                'start_offset_days' => $start, 'end_offset_days' => $start + 2, 'smart_actions' => $smartActions]);
        $template->knowledgeSources()->sync([KnowledgeSource::factory()->active()->create()->id]);

        return $template;
    };
    $plan = $template('Crop and Sowing Plan', 'फसल और बुवाई योजना', $actions, 8);
    $sowing = $sowingElsewhere ? $template('Sowing Choice', 'बुवाई का चुनाव', ['sowing_planting_method'], 4) : null;
    $ready = cropManagerReady($test, $context);
    $test->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();
    $test->postJson("/api/account/farm-crops/{$ready['id']}/timeline/generate")->assertOk();
    $find = fn (CropActivityTemplate $template): FarmCropActivity => FarmCropActivity::query()
        ->where('farm_crop_cycle_id', $ready['id'])->where('crop_activity_template_id', $template->id)->firstOrFail();
    $activity = $find($plan);

    return [...$context, 'cycle_id' => $ready['id'], 'activity' => $activity, 'sowing_activity' => $sowing === null ? null : $find($sowing),
        'url' => "/api/account/crop-activities/{$activity->id}/smart-actions/field-layout-spacing"];
}

/** Saves a sowing method through its own smart action, as the farmer would. */
function chooseSowingMethod(TestCase $test, array $setup, string $code): array
{
    $url = "/api/account/crop-activities/{$setup['activity']->id}/smart-actions/sowing-planting-method";

    return $test->putJson($url, ['sowing_method' => $code, 'revision' => $test->getJson($url)->json('data.revision')])->assertOk()->json('data');
}

test('without a saved sowing method it asks for one first and names the activity that opens it', function () {
    $setup = fieldLayoutSetup($this);
    layoutMaster('continuous_row', ['row_spacing_m' => 0.225], 'Continuous Rows', 'लगातार कतारें');

    $data = $this->getJson($setup['url'])->assertOk()->assertJsonPath('message', 'Field layout retrieved successfully.')->json('data');
    expect($data)->toMatchArray(['requires_sowing_method' => true, 'sowing_method' => null, 'layouts' => [], 'plan' => null,
        'empty_reason' => null, 'sowing_method_activity_id' => $setup['activity']->id]);
    $this->putJson($setup['url'], ['crop_field_layout_id' => 1, 'configuration' => [], 'revision' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['sowing_method' => 'Choose the sowing method first.']);
    $this->assertDatabaseCount('farm_crop_layouts', 0);

    $elsewhere = fieldLayoutSetup($this, ['field_layout_spacing'], sowingElsewhere: true);
    $this->getJson($elsewhere['url'])->assertJsonPath('data.sowing_method_activity_id', $elsewhere['sowing_activity']->id);

    $nowhere = fieldLayoutSetup($this, ['field_layout_spacing']);
    $this->getJson($nowhere['url'])->assertJsonPath('data.sowing_method_activity_id', null);
});

test('lists the active layouts that fit the crop, variety and method, method-specific ones first', function () {
    $setup = fieldLayoutSetup($this);
    $line = layoutSowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    $other = layoutSowingMethod('dibbling', 'Dibbling', 'छेद बनाकर बुवाई');
    chooseSowingMethod($this, $setup, 'line_sowing');
    $generic = layoutMaster('individual_row', ['row_spacing_m' => 0.225, 'plant_spacing_m' => 0.1], 'Individual Plant Rows', 'पौधों की कतारें', ['sort_order' => 1]);
    $forMethod = layoutMaster('continuous_row', ['row_spacing_m' => 0.2], 'Continuous Rows', 'लगातार कतारें', ['sort_order' => 9, 'sowing_method_id' => $line->id]);
    $forCrop = layoutMaster('square', ['planting_distance_m' => 6], 'Square', 'वर्गाकार', ['sort_order' => 5, 'crop_scope' => 'specific']);
    $forCrop->crops()->attach($setup['crop']);
    $polyhouse = layoutMaster('container', ['plants_per_container' => 2], 'Containers', 'कंटेनर', ['sort_order' => 6,
        'farming_type' => 'polyhouse', 'growing_system' => 'hydroponics']);
    layoutMaster('continuous_row', ['row_spacing_m' => 0.3], 'Other method', 'दूसरी विधि', ['sowing_method_id' => $other->id]);
    layoutMaster('continuous_row', ['row_spacing_m' => 0.3], 'Other crop', 'दूसरी फसल', ['crop_scope' => 'specific'])
        ->crops()->attach(Crop::factory()->published('Mustard', 'सरसों')->create());
    layoutMaster('continuous_row', ['row_spacing_m' => 0.3], 'Other variety', 'दूसरी किस्म', ['crop_scope' => 'specific',
        'crop_variety_id' => CropVariety::factory()->for($setup['crop'])->withNames('Other', 'अन्य')->create(['is_active' => true])->id])
        ->crops()->attach($setup['crop']);
    layoutMaster('continuous_row', ['row_spacing_m' => 0.3], 'Retired', 'बंद', ['is_active' => false]);
    CropFieldLayout::factory()->create(['layout_type' => 'continuous_row', 'configuration' => ['row_spacing_m' => 0.3]]);

    $data = $this->getJson($setup['url'])->assertOk()->json('data');

    expect($data['requires_sowing_method'])->toBeFalse()
        ->and($data['sowing_method'])->toBe(['code' => 'line_sowing', 'title' => 'Line Sowing', 'title_alt' => 'कतार बुवाई', 'is_available' => true])
        ->and($data['permissions'])->toBe(['can_edit' => true, 'read_only_message' => null])
        ->and(collect($data['layouts'])->pluck('id')->all())->toBe([$forMethod->id, $generic->id, $forCrop->id, $polyhouse->id])
        ->and($data['layouts'][0])->toMatchArray(['is_method_specific' => true, 'preview_group' => 'rows', 'is_available' => true,
            'summary_label' => 'Row Spacing: 20 cm'])
        ->and($data['layouts'][1])->toMatchArray(['title' => 'Individual Plant Rows', 'title_alt' => 'पौधों की कतारें',
            'environment_label' => null, 'configuration' => ['row_spacing_m' => 0.225, 'plant_spacing_m' => 0.1],
            'summary_label' => 'Row Spacing: 22.5 cm · Plant Spacing: 10 cm'])
        ->and($data['layouts'][1]['fields'][0])->toMatchArray(['key' => 'row_spacing_m', 'label' => 'Row Spacing',
            'label_alt' => 'कतार से कतार की दूरी', 'type' => 'number', 'canonical_unit' => 'm', 'display_unit' => 'cm',
            'unit_label' => 'cm', 'required' => true, 'min' => 0.000001])
        ->and($data['layouts'][2]['preview_group'])->toBe('grid')
        ->and($data['layouts'][3])->toMatchArray(['environment_label' => 'Polyhouse · Hydroponics', 'preview_group' => 'units'])
        ->and($data['plan'])->toBeNull()
        ->and($data['empty_reason'])->toBeNull();

    $this->getJson($setup['url'], ['X-Locale' => 'hi'])->assertOk()
        ->assertJsonPath('data.layouts.1.title', 'पौधों की कतारें')
        ->assertJsonPath('data.layouts.1.title_alt', 'Individual Plant Rows')
        ->assertJsonPath('data.layouts.1.fields.0.label', 'कतार से कतार की दूरी')
        ->assertJsonPath('data.layouts.1.fields.0.unit_label', 'सेमी')
        ->assertJsonPath('data.layouts.3.environment_label', 'पॉलीहाउस · हाइड्रोपोनिक्स');
});

test('a method without a fixed layout, or no fitting layout, gives an empty list with the reason', function () {
    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('broadcasting', 'Broadcasting', 'छिटकवां बुवाई', ['supports_field_layout' => false]);
    layoutMaster('continuous_row', ['row_spacing_m' => 0.225], 'Continuous Rows', 'लगातार कतारें');
    chooseSowingMethod($this, $setup, 'broadcasting');
    $this->getJson($setup['url'])->assertJsonPath('data.layouts', [])
        ->assertJsonPath('data.empty_reason', "This sowing method doesn't use a fixed field layout.");

    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    chooseSowingMethod($this, $setup, 'line_sowing');
    CropFieldLayout::query()->update(['is_active' => false]);
    $this->getJson($setup['url'])->assertJsonPath('data.layouts', [])
        ->assertJsonPath('data.empty_reason', 'No field layouts are set up for this crop and sowing method yet.');
});

test('estimates follow the rough rules and never guess', function (string $type, array $configuration, ?string $area, string $status, array $values, string $label) {
    $calculator = app(FieldLayoutCalculator::class);
    $result = $calculator->calculate($type, $configuration, $area);

    expect([$result['status'], $result['values'], $calculator->estimateLabel($result)])->toBe([$status, $values, $label]);
})->with([
    'square' => ['square', ['planting_distance_m' => 6.0], '10000', 'estimated', ['planting_positions' => 277], '≈ 277 planting positions'],
    'rectangular' => ['rectangular', ['row_spacing_m' => 2.0, 'plant_spacing_m' => 1.0], '100', 'estimated', ['planting_positions' => 50], '≈ 50 planting positions'],
    'continuous row' => ['continuous_row', ['row_spacing_m' => 0.225], '10000', 'estimated', ['row_length_m' => 44444], 'Row length ≈ 44,444 m'],
    'pole' => ['pole_based', ['support_row_spacing_m' => 3.0, 'support_spacing_m' => 3.0, 'plants_per_support' => 4], '900', 'estimated',
        ['supports' => 100, 'plants' => 400], '≈ 100 supports · ≈ 400 plants'],
    'raised bed' => ['raised_bed_multi_row', ['bed_width_m' => 1.0, 'path_width_m' => 0.5, 'rows_per_bed' => 2, 'row_spacing_m' => 0.4,
        'planting_pattern' => 'individual_plants', 'plant_spacing_m' => 0.1], '100', 'estimated',
        ['row_length_m' => 133, 'planting_positions' => 1333], 'Row length ≈ 133 m · ≈ 1,333 planting positions'],
    'floor bed' => ['floor_bed', ['bed_width_m' => 1.0, 'path_width_m' => 0.5], '100', 'estimated', ['growing_area_sqm' => 66], 'Growing area ≈ 66 m²'],
    'random' => ['random_distribution', [], '100', 'manual_required', [], 'Estimate not available for this layout'],
    'growing units' => ['tray', ['cells_per_tray' => 72], '100', 'manual_required', [], 'Estimate not available for this layout'],
    'no area' => ['square', ['planting_distance_m' => 6.0], null, 'insufficient_data', [], 'Add the crop area to see an estimate'],
]);

test('preview checks the values with the layout registry and saves nothing', function () {
    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    chooseSowingMethod($this, $setup, 'line_sowing');
    $square = layoutMaster('square', ['planting_distance_m' => 6], 'Square', 'वर्गाकार');
    $beds = layoutMaster('raised_bed_multi_row', ['bed_width_m' => 1.2, 'path_width_m' => 0.3, 'rows_per_bed' => 2,
        'row_spacing_m' => 0.4, 'plant_spacing_m' => 0.1], 'Beds', 'क्यारियाँ');
    $preview = fn (int $id, array $configuration) => $this->postJson("{$setup['url']}/preview", ['crop_field_layout_id' => $id, 'configuration' => $configuration]);

    $preview($square->id, ['planting_distance_m' => 6])->assertOk()
        ->assertJsonPath('data.calculation_result.status', 'estimated')
        ->assertJsonPath('data.calculation_result.values.planting_positions', 277)
        ->assertJsonPath('data.summary_label', 'Planting Distance: 6 m')
        ->assertJsonPath('data.estimate_label', '≈ 277 planting positions');

    $preview($square->id, ['planting_distance_m' => 6, 'extra' => 1])->assertUnprocessable()->assertJsonValidationErrors('configuration.extra');
    $preview($square->id, [])->assertUnprocessable()->assertJsonValidationErrors('configuration.planting_distance_m');
    $preview($square->id, ['planting_distance_m' => 0])->assertUnprocessable()->assertJsonValidationErrors('configuration.planting_distance_m');
    $preview($beds->id, ['bed_width_m' => 1, 'path_width_m' => 0.3, 'rows_per_bed' => 2.5, 'row_spacing_m' => 0.4, 'plant_spacing_m' => 0.1])
        ->assertUnprocessable()->assertJsonValidationErrors('configuration.rows_per_bed');
    $preview($beds->id, ['bed_width_m' => 0.5, 'path_width_m' => 0.3, 'rows_per_bed' => 3, 'row_spacing_m' => 0.4, 'plant_spacing_m' => 0.1])
        ->assertUnprocessable()->assertJsonValidationErrors(['configuration.row_spacing_m' => 'The configured rows do not fit within the bed width.']);
    $preview(999999, [])->assertUnprocessable()->assertJsonValidationErrors('crop_field_layout_id');

    $this->assertDatabaseCount('farm_crop_layouts', 0);
    expect(FarmCropActivity::query()->find($setup['activity']->id)->smartActionUses()->where('action', 'field_layout_spacing')->exists())->toBeFalse();
});

test('saving keeps one plan per crop with its context, records usage and returns the timeline change', function () {
    $setup = fieldLayoutSetup($this);
    $line = layoutSowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    chooseSowingMethod($this, $setup, 'line_sowing');
    $rows = layoutMaster('individual_row', ['row_spacing_m' => 0.225, 'plant_spacing_m' => 0.1], 'Individual Plant Rows', 'पौधों की कतारें',
        ['sowing_method_id' => $line->id]);

    $data = $this->putJson($setup['url'], ['crop_field_layout_id' => $rows->id,
        'configuration' => ['row_spacing_m' => 0.25, 'plant_spacing_m' => 0.1], 'notes' => 'North half first.', 'revision' => 0])
        ->assertOk()->assertJsonPath('message', 'Field layout saved.')->json('data');

    // Both actions are used now; the activity started and is never completed by a save.
    expect($data['activity'])->toMatchArray(['id' => $setup['activity']->id, 'status' => 'in_progress', 'tools_remaining' => 0])
        ->and(collect($data['activity']['smart_actions'])->firstWhere('key', 'field_layout_spacing')['used_at_label'])->toBe('24 Nov')
        ->and($data)->toHaveKeys(['stats', 'current_stage_id', 'section'])
        ->and($data['field_layout']['plan'])->toMatchArray(['crop_field_layout_id' => $rows->id, 'layout_type' => 'individual_row',
            'layout_title' => 'Individual Plant Rows', 'configuration' => ['row_spacing_m' => 0.25, 'plant_spacing_m' => 0.1],
            'summary_label' => 'Row Spacing: 25 cm · Plant Spacing: 10 cm', 'estimate_label' => '≈ 400,000 planting positions',
            'notes' => 'North half first.', 'revision' => 1, 'is_customized' => true, 'is_stale' => false, 'stale_reasons' => [],
            'template_changed' => false, 'saved_at_label' => '24 Nov 2026']);
    $plan = FarmCropLayout::query()->sole();
    expect($plan->context_snapshot)->toMatchArray(['farm_crop_cycle_id' => $setup['cycle_id'], 'crop_id' => $setup['crop']->id,
        'sowing_method' => 'line_sowing', 'area_sqm' => '10000', 'boundary_hash' => null, 'layout_id' => $rows->id,
        'layout_title' => 'Individual Plant Rows', 'is_customized' => true])
        ->and($plan->calculation_result['values'])->toBe(['planting_positions' => 400000]);

    // A second save updates the same plan; an old revision is a conflict.
    $this->putJson($setup['url'], ['crop_field_layout_id' => $rows->id, 'configuration' => ['row_spacing_m' => 0.225, 'plant_spacing_m' => 0.1],
        'notes' => null, 'revision' => 1])->assertOk()
        ->assertJsonPath('data.field_layout.plan.revision', 2)->assertJsonPath('data.field_layout.plan.is_customized', false);
    $this->putJson($setup['url'], ['crop_field_layout_id' => $rows->id, 'configuration' => ['row_spacing_m' => 0.3, 'plant_spacing_m' => 0.1],
        'revision' => 1])->assertConflict()->assertJsonPath('errors.reload', ['stale_revision'])
        ->assertJsonPath('message', 'The field layout was changed on another screen.');
    $this->assertDatabaseCount('farm_crop_layouts', 1);

    // A later master edit never changes the saved plan; it is only reported.
    $rows->update(['configuration' => ['row_spacing_m' => 0.3, 'plant_spacing_m' => 0.15]]);
    $this->getJson($setup['url'])->assertJsonPath('data.plan.configuration', ['row_spacing_m' => 0.225, 'plant_spacing_m' => 0.1])
        ->assertJsonPath('data.plan.template_changed', true)->assertJsonPath('data.plan.is_stale', false);
});

test('changing the sowing method removes the saved plan, and the farmer saves a new one', function () {
    $setup = fieldLayoutSetup($this);
    $line = layoutSowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    $dibbling = layoutSowingMethod('dibbling', 'Dibbling', 'छेद बनाकर बुवाई');
    chooseSowingMethod($this, $setup, 'line_sowing');
    $rows = layoutMaster('continuous_row', ['row_spacing_m' => 0.225], 'Continuous Rows', 'लगातार कतारें', ['sowing_method_id' => $line->id]);
    $holes = layoutMaster('individual_row', ['row_spacing_m' => 0.3, 'plant_spacing_m' => 0.2], 'Dibbled Rows', 'छेद वाली कतारें',
        ['sowing_method_id' => $dibbling->id]);
    $this->putJson($setup['url'], ['crop_field_layout_id' => $rows->id, 'configuration' => ['row_spacing_m' => 0.225], 'revision' => 0])->assertOk();
    $sowingUrl = "/api/account/crop-activities/{$setup['activity']->id}/smart-actions/sowing-planting-method";

    // The Sowing Method dialog learns which saved plan a different method would remove.
    $this->getJson($sowingUrl)->assertJsonPath('data.dependent_plans', ['Field Layout & Spacing']);
    $this->getJson($sowingUrl, ['X-Locale' => 'hi'])->assertJsonPath('data.dependent_plans', ['खेत की बनावट और दूरी']);
    // Saving the same method again keeps the plan.
    expect(chooseSowingMethod($this, $setup, 'line_sowing')['removed_plans'])->toBe([]);
    $this->assertDatabaseCount('farm_crop_layouts', 1);

    $data = chooseSowingMethod($this, $setup, 'dibbling');

    // The plan and its "used" mark are gone, so the layout tool counts as remaining again.
    expect($data['removed_plans'])->toBe(['Field Layout & Spacing'])
        ->and($data['sowing_method']['dependent_plans'])->toBe([])
        ->and($data['activity']['tools_remaining'])->toBe(1)
        ->and(collect($data['activity']['smart_actions'])->firstWhere('key', 'field_layout_spacing')['used_at_label'])->toBeNull()
        ->and(collect($data['activity']['smart_actions'])->firstWhere('key', 'sowing_planting_method')['used_at_label'])->toBe('24 Nov');
    $this->assertDatabaseCount('farm_crop_layouts', 0);
    $this->assertDatabaseMissing('farm_crop_activity_smart_actions', ['action' => 'field_layout_spacing']);

    // Field Layout now offers the new method's layouts, and a new plan starts at revision 0.
    $layouts = $this->getJson($setup['url'])->assertJsonPath('data.plan', null)->json('data.layouts');
    expect(collect($layouts)->pluck('id')->all())->toBe([$holes->id]);
    $this->putJson($setup['url'], ['crop_field_layout_id' => $holes->id,
        'configuration' => ['row_spacing_m' => 0.3, 'plant_spacing_m' => 0.2], 'revision' => 0])->assertOk()
        ->assertJsonPath('data.field_layout.plan.revision', 1)->assertJsonPath('data.activity.tools_remaining', 0);
});

test('a saved plan needs a review after the crop area changes, and stays as it was saved', function () {
    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    chooseSowingMethod($this, $setup, 'line_sowing');
    $rows = layoutMaster('continuous_row', ['row_spacing_m' => 0.225], 'Continuous Rows', 'लगातार कतारें');
    $this->putJson($setup['url'], ['crop_field_layout_id' => $rows->id, 'configuration' => ['row_spacing_m' => 0.225], 'revision' => 0])->assertOk();

    $cycle = FarmCropCycle::query()->findOrFail($setup['cycle_id']);
    $cycle->forceFill(['planning_snapshot' => [...$cycle->planning_snapshot, 'boundary' => ['square_metres' => '5000']]])->save();

    $this->getJson($setup['url'])->assertJsonPath('data.plan.is_stale', true)
        ->assertJsonPath('data.plan.stale_reasons', ['Crop area changed'])
        ->assertJsonPath('data.plan.configuration', ['row_spacing_m' => 0.225]);
    $this->assertDatabaseCount('farm_crop_layouts', 1);
});

test('completed crops are read-only, and the action is owner-scoped and needs the template', function () {
    $setup = fieldLayoutSetup($this);
    layoutSowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    chooseSowingMethod($this, $setup, 'line_sowing');
    $rows = layoutMaster('continuous_row', ['row_spacing_m' => 0.225], 'Continuous Rows', 'लगातार कतारें');
    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['status' => 'completed']);

    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.permissions.can_edit', false)
        ->assertJsonPath('data.permissions.read_only_message', 'This crop is completed or cancelled, so its field layout can only be viewed.');
    $this->putJson($setup['url'], ['crop_field_layout_id' => $rows->id, 'configuration' => ['row_spacing_m' => 0.225], 'revision' => 0])
        ->assertConflict()->assertJsonPath('errors.reload', ['read_only']);
    $this->assertDatabaseCount('farm_crop_layouts', 0);

    $without = fieldLayoutSetup($this, ['sowing_planting_method']);
    $this->getJson($without['url'])->assertUnprocessable()->assertJsonValidationErrors('action');

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson($setup['url'])->assertNotFound();
    $this->postJson("{$setup['url']}/preview", ['crop_field_layout_id' => $rows->id, 'configuration' => ['row_spacing_m' => 0.2]])->assertNotFound();
    $this->putJson($setup['url'], ['crop_field_layout_id' => $rows->id, 'configuration' => ['row_spacing_m' => 0.2], 'revision' => 0])->assertNotFound();
});
