<?php

namespace Database\Seeders;

use App\Models\SoilAssessmentType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SoilAssessmentTypeSeeder extends Seeder
{
    /** Initial catalog only; runtime options are read from the database. */
    public const OPTIONS = [
        'soil_texture' => ['loamy', 'silt', 'silty_clay_loam', 'silty_clay', 'loamy_sand', 'clay_loam',
            'clayey', 'sandy_loam', 'sandy_clay', 'sandy_clay_loam', 'silt_loam', 'sandy', 'other', 'unknown'],
        'soil_color' => ['black', 'dark_brown', 'brown', 'light_brown', 'reddish_brown', 'red', 'yellowish_brown',
            'yellow', 'gray', 'whitish', 'other', 'unknown'],
        'water_behavior' => ['dries_very_fast', 'dries_quickly', 'normal_retention', 'retains_moisture', 'surface_runoff', 'water_accumulates', 'unknown'],
        'crop_performance' => ['very_good', 'good', 'average', 'slow_growth', 'poor', 'uneven_growth', 'unknown'],
        'soil_moisture' => ['very_dry', 'dry', 'slightly_moist', 'moist', 'highly_moist', 'wet', 'waterlogged', 'unknown'],
        'soil_problems' => ['soil_compaction', 'surface_white_crust', 'waterlogging', 'soil_erosion', 'stony_soil', 'surface_crusting',
            'deep_cracks', 'excessive_stickiness', 'hard_clods', 'shallow_soil', 'subsoil_hardpan', 'excessive_dust', 'soil_debris',
            'other', 'no_problem', 'unknown'],
    ];

    /** Asset references verified against the existing frontend; special cards retain their icon keys. */
    private const IMAGES = [
        'soil_texture_loamy' => '/images/soil-assessment/soil-types/loamy-soil-field.png',
        'soil_texture_silt' => '/images/soil-assessment/soil-types/silt-soil.jpg',
        'soil_texture_silty_clay_loam' => '/images/soil-assessment/soil-types/silty-clay-loam.jpg',
        'soil_texture_silty_clay' => '/images/soil-assessment/soil-types/silty-clay.jpg',
        'soil_texture_loamy_sand' => '/images/soil-assessment/soil-types/loamy-sand.jpg',
        'soil_texture_clay_loam' => '/images/soil-assessment/soil-types/clay -loam.jpg',
        'soil_texture_clayey' => '/images/soil-assessment/soil-types/clay-soil.jpg',
        'soil_texture_sandy_loam' => '/images/soil-assessment/soil-types/sandy-loam.jpg',
        'soil_texture_sandy_clay' => '/images/soil-assessment/soil-types/sandy-clay-soil.png',
        'soil_texture_sandy_clay_loam' => '/images/soil-assessment/soil-types/sandy-clay-loam soil.png',
        'soil_texture_silt_loam' => '/images/soil-assessment/soil-types/silty-loam-soil.png',
        'soil_texture_sandy' => '/images/soil-assessment/soil-types/sandy-field-soil.png',
        'soil_color_black' => '/images/soil-assessment/soil-colors/black-soil.png',
        'soil_color_dark_brown' => '/images/soil-assessment/soil-colors/dark-brown-soil.png',
        'soil_color_brown' => '/images/soil-assessment/soil-colors/brown-soil.png',
        'soil_color_light_brown' => '/images/soil-assessment/soil-colors/light-brown-soil.png',
        'soil_color_reddish_brown' => '/images/soil-assessment/soil-colors/reddish-brown-soil.png',
        'soil_color_red' => '/images/soil-assessment/soil-colors/red-soil.png',
        'soil_color_yellowish_brown' => '/images/soil-assessment/soil-colors/yellowish-brown-soil.png',
        'soil_color_yellow' => '/images/soil-assessment/soil-colors/yellow-soil.png',
        'soil_color_gray' => '/images/soil-assessment/soil-colors/gray-soil.png',
        'soil_color_whitish' => '/images/soil-assessment/soil-colors/whitish-soil.png',
        'water_behavior_dries_very_fast' => '/images/soil-assessment/water-behaviour/dries_very_fast.png',
        'water_behavior_dries_quickly' => '/images/soil-assessment/water-behaviour/dries_fast.png',
        'water_behavior_normal_retention' => '/images/soil-assessment/water-behaviour/normal_retention.png',
        'water_behavior_retains_moisture' => '/images/soil-assessment/water-behaviour/long_retention.png',
        'water_behavior_surface_runoff' => '/images/soil-assessment/water-behaviour/surface_runoff.png',
        'water_behavior_water_accumulates' => '/images/soil-assessment/water-behaviour/water_stagnation.png',
        'crop_performance_very_good' => '/images/soil-assessment/crop-performance/excellent.png',
        'crop_performance_good' => '/images/soil-assessment/crop-performance/good.png',
        'crop_performance_average' => '/images/soil-assessment/crop-performance/average.png',
        'crop_performance_slow_growth' => '/images/soil-assessment/crop-performance/slow-growth.png',
        'crop_performance_poor' => '/images/soil-assessment/crop-performance/poor.png',
        'crop_performance_uneven_growth' => '/images/soil-assessment/crop-performance/uneven-growth.png',
        'crop_performance_unknown' => '/images/soil-assessment/crop-performance/unknown.png',
        'soil_moisture_very_dry' => '/images/soil-assessment/soil-moisture/very_dry.png',
        'soil_moisture_dry' => '/images/soil-assessment/soil-moisture/dry.png',
        'soil_moisture_slightly_moist' => '/images/soil-assessment/soil-moisture/slightly_moist.png',
        'soil_moisture_moist' => '/images/soil-assessment/soil-moisture/moderately_moist.png',
        'soil_moisture_highly_moist' => '/images/soil-assessment/soil-moisture/highly_moist.png',
        'soil_moisture_wet' => '/images/soil-assessment/soil-moisture/wet.png',
        'soil_moisture_waterlogged' => '/images/soil-assessment/soil-moisture/waterlogged.png',
        'soil_moisture_unknown' => '/images/soil-assessment/soil-moisture/unknown.png',
        'soil_problems_soil_compaction' => '/images/soil-assessment/soil-problems/hard-soil.jpg',
        'soil_problems_surface_white_crust' => '/images/soil-assessment/soil-problems/white-surface-deposits.jpg',
        'soil_problems_waterlogging' => '/images/soil-assessment/soil-problems/waterlogging.webp',
        'soil_problems_soil_erosion' => '/images/soil-assessment/soil-problems/soil-erosion.jpg',
        'soil_problems_stony_soil' => '/images/soil-assessment/soil-problems/excessive-stones-gravel.jpg',
        'soil_problems_surface_crusting' => '/images/soil-assessment/soil-problems/hard-surface-crust.webp',
        'soil_problems_deep_cracks' => '/images/soil-assessment/soil-problems/deep-soil-cracks.jpeg',
        'soil_problems_excessive_stickiness' => '/images/soil-assessment/soil-problems/excessive-stickiness.jpg',
        'soil_problems_hard_clods' => '/images/soil-assessment/soil-problems/large-hard-soil-clods.jpeg',
        'soil_problems_shallow_soil' => '/images/soil-assessment/soil-problems/shallow-soil-depth.webp',
        'soil_problems_subsoil_hardpan' => '/images/soil-assessment/soil-problems/subsoil-hardpan.jpeg',
        'soil_problems_excessive_dust' => '/images/soil-assessment/soil-problems/excessive-dustiness.jpg',
        'soil_problems_soil_debris' => '/images/soil-assessment/soil-problems/soil-waste-debris.webp',
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::OPTIONS as $category => $slugs) {
                foreach ($slugs as $position => $slug) {
                    $key = $category.'_'.$slug;
                    $option = SoilAssessmentType::query()->firstOrCreate(
                        ['assessment_type' => $category, 'slug' => $slug],
                        ['image' => self::IMAGES[$key] ?? $key, 'sort_order' => $position + 1, 'status' => true],
                    );
                    foreach (['en', 'hi'] as $locale) {
                        $option->translations()->firstOrCreate(['locale' => $locale], [
                            'title' => __("soil_assessment.options.$category.$slug", [], $locale),
                            'short_description' => null, 'description' => null,
                        ]);
                    }
                }
            }
        });
    }
}
