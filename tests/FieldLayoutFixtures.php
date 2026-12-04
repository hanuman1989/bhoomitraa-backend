<?php

use App\Models\ActivityCategory;
use App\Models\Crop;
use App\Models\CropActivityTemplate;
use App\Models\CropFieldLayout;
use App\Models\FarmCropActivity;
use App\Models\KnowledgeSource;
use App\Models\SowingMethod;
use Tests\TestCase;

require_once __DIR__.'/FarmCropFixtures.php';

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
