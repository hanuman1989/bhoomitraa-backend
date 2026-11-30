<?php

/*
 * The Soil Assessment smart action: the single option registry and its limits.
 *
 * `questions` lists the six wizard questions in step order (step 1 first). Step 7 is Review & Save.
 * Option labels, question texts and step names live in lang/{en,hi}/soil_assessment.php; the image
 * key of an option is "<field>_<code>" (for example soil_texture_sandy). The frontend keeps no list
 * of its own: it renders what the read endpoint returns.
 *
 * Soil Problems is the only multiple-choice question. Its "no_problem" code is shown in the UI but
 * stored as an empty list; "no_problem" and "unknown" cannot be combined with other problems.
 *
 * Codes are stored in saved assessments. An option whose meaning stays the same keeps its code when
 * its label changes (sandy is "Sand", loamy "Loam", clayey "Clay", very_good "Excellent", moist
 * "Moderately Moist", dries_quickly "Dries Quickly", retains_moisture "Retains Moisture Longer",
 * water_accumulates "Waterlogging"). An option that is no longer offered is removed from `options`
 * but keeps its labels, so saved answers still read: soil_color white_gray and crop_performance
 * first_crop.
 */
return [
    'questions' => [
        'soil_texture' => ['mode' => 'single', 'options' => [
            'loamy', 'silt', 'silty_clay_loam', 'silty_clay', 'loamy_sand', 'clay_loam',
            'clayey', 'sandy_loam', 'sandy_clay', 'sandy_clay_loam', 'silt_loam', 'sandy', 'other', 'unknown',
        ]],
        'soil_color' => ['mode' => 'single', 'options' => [
            'black', 'dark_brown', 'brown', 'light_brown', 'reddish_brown', 'red', 'yellowish_brown', 'yellow', 'gray', 'whitish',
            'other', 'unknown',
        ]],
        'water_behavior' => ['mode' => 'single', 'options' => [
            'dries_very_fast', 'dries_quickly', 'normal_retention', 'retains_moisture', 'surface_runoff', 'water_accumulates', 'unknown',
        ]],
        'crop_performance' => ['mode' => 'single', 'options' => [
            'very_good', 'good', 'average', 'slow_growth', 'poor', 'uneven_growth', 'unknown',
        ]],
        'soil_moisture' => ['mode' => 'single', 'options' => [
            'very_dry', 'dry', 'slightly_moist', 'moist', 'highly_moist', 'wet', 'waterlogged', 'unknown',
        ]],
        'soil_problems' => ['mode' => 'multiple', 'options' => [
            'soil_compaction', 'surface_white_crust', 'waterlogging', 'soil_erosion', 'stony_soil', 'surface_crusting',
            'deep_cracks', 'excessive_stickiness', 'hard_clods', 'shallow_soil', 'subsoil_hardpan', 'excessive_dust', 'soil_debris',
            'other', 'no_problem', 'unknown',
        ]],
    ],

    // Photos are staged on the draft and attached to the assessment on Finalize. Private disk only;
    // they are delivered through the authenticated photo endpoints, never by path or public URL.
    'photos' => [
        'disk' => 'private',
        'directory' => 'soil-assessments',
        'max_files' => 5,
        'max_kb' => 5120,
        'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
    ],

    'notes_max_length' => 1000,

    'history_per_page' => 10,
];
