<?php

return [
    'title' => 'Soil Assessment',
    'subtitle_for' => 'For :activity',
    'step_progress' => 'Step :step of :total',
    'not_answered' => 'Not answered',

    'steps' => [
        'soil_texture' => 'Soil Type',
        'soil_color' => 'Soil Colour',
        'water_behavior' => 'Water Behaviour',
        'crop_performance' => 'Crop Performance',
        'soil_moisture' => 'Soil Moisture',
        'soil_problems' => 'Soil Problems',
        'review' => 'Review & Save',
    ],

    'questions' => [
        'soil_texture' => 'What type of soil do you have on your farm?',
        'soil_color' => 'What colour is your soil?',
        'water_behavior' => 'What happens after watering your field?',
        'crop_performance' => 'How well do crops usually grow on your farm?',
        'soil_moisture' => 'How moist is your soil right now?',
        'soil_problems' => 'What problems do you notice in your soil?',
    ],

    'confirmations' => [
        'soil_moisture' => 'Is the moisture still the same?',
        'soil_problems' => 'Do these problems still apply?',
    ],

    // Offered options in config order. "Retired" codes are no longer offered (see config/soil_assessment.php);
    // their labels stay so saved assessments still show their answers.
    'options' => [
        'soil_texture' => [
            'loamy' => 'Loam', 'silt' => 'Silt', 'silty_clay_loam' => 'Silty Clay Loam', 'silty_clay' => 'Silty Clay',
            'loamy_sand' => 'Loamy Sand', 'clay_loam' => 'Clay Loam', 'clayey' => 'Clay', 'sandy_loam' => 'Sandy Loam',
            'sandy_clay' => 'Sandy Clay', 'sandy_clay_loam' => 'Sandy Clay Loam', 'silt_loam' => 'Silt Loam', 'sandy' => 'Sand',
            'other' => 'Other', 'unknown' => "Don't Know",
        ],
        'soil_color' => [
            'black' => 'Black', 'dark_brown' => 'Dark Brown', 'brown' => 'Brown', 'light_brown' => 'Light Brown',
            'reddish_brown' => 'Reddish Brown', 'red' => 'Red', 'yellowish_brown' => 'Yellowish Brown', 'yellow' => 'Yellow',
            'gray' => 'Gray', 'whitish' => 'Whitish', 'other' => 'Other', 'unknown' => "Don't Know",
            // Retired
            'white_gray' => 'White / Grey',
        ],
        'water_behavior' => [
            'dries_very_fast' => 'Dries Very Quickly', 'dries_quickly' => 'Dries Quickly', 'normal_retention' => 'Retains Moisture Normally',
            'retains_moisture' => 'Retains Moisture Longer', 'surface_runoff' => 'Surface Runoff', 'water_accumulates' => 'Waterlogging',
            'unknown' => "Don't Know",
        ],
        'crop_performance' => [
            'very_good' => 'Excellent', 'good' => 'Good', 'average' => 'Average', 'slow_growth' => 'Slow Growth', 'poor' => 'Poor',
            'uneven_growth' => 'Uneven Growth', 'unknown' => 'Unknown',
            // Retired
            'first_crop' => 'First-time Cultivation',
        ],
        'soil_moisture' => [
            'very_dry' => 'Very Dry', 'dry' => 'Dry', 'slightly_moist' => 'Slightly Moist', 'moist' => 'Moderately Moist',
            'highly_moist' => 'Highly Moist', 'wet' => 'Wet', 'waterlogged' => 'Waterlogged', 'unknown' => 'Unknown',
        ],
        'soil_problems' => [
            'soil_compaction' => 'Hard Soil', 'surface_white_crust' => 'White Surface Deposits', 'waterlogging' => 'Waterlogging',
            'soil_erosion' => 'Soil Erosion', 'stony_soil' => 'Excessive Stones / Gravel', 'surface_crusting' => 'Hard Surface Crust',
            'deep_cracks' => 'Deep Soil Cracks', 'excessive_stickiness' => 'Excessive Stickiness', 'hard_clods' => 'Large Hard Soil Clods',
            'shallow_soil' => 'Shallow Soil Depth', 'subsoil_hardpan' => 'Subsoil Hardpan', 'excessive_dust' => 'Excessive Dustiness',
            'soil_debris' => 'Soil Waste / Debris', 'other' => 'Other', 'no_problem' => 'No Problem', 'unknown' => "Don't Know",
        ],
    ],

    'step_states' => [
        'not_visited' => 'Not answered',
        'answered' => 'Answered',
        'skipped' => 'Skipped',
    ],

    'sources' => [
        'farm' => 'Farm Assessment',
        'crop' => ':crop crop assessment',
        'crop_removed' => 'Crop assessment',
    ],

    'areas' => [
        'farm' => 'Entire farm',
        'crop_area' => 'Crop area',
        'previous_crop_area' => 'Previous crop area',
    ],

    'applicability' => [
        'applicable' => 'Same area',
        'different_area' => 'Different area',
        'uncertain_area' => 'Area not confirmed',
    ],

    'dates' => [
        'assessed_on' => 'Assessed on :date',
        'started_on' => 'Started on :date',
        'saved_on' => 'Saved on :date',
    ],

    'read_only' => 'This crop is no longer active. You can view its soil assessment but cannot change it.',
    'read_only_farm' => 'This farm is inactive. You can view its soil assessment but cannot change it.',
    'context_changed' => 'The crop area changed after this assessment was started. Discard it and start a new assessment.',

    'messages' => [
        'retrieved' => 'Soil assessment retrieved successfully.',
        'draft_started' => 'Soil assessment started.',
        'draft_resumed' => 'Soil assessment resumed.',
        'step_saved' => 'Answer saved.',
        'progress_saved' => 'Progress saved.',
        'photo_added' => 'Photo added.',
        'photo_removed' => 'Photo removed.',
        'finalized' => 'Soil assessment saved.',
        'discarded' => 'Soil assessment discarded.',
        'history_retrieved' => 'Soil assessment history retrieved successfully.',
        'assessment_retrieved' => 'Soil assessment retrieved successfully.',
    ],

    'conflicts' => [
        'read_only' => 'This crop is no longer active, so its soil assessment cannot be changed.',
        'read_only_farm' => 'This farm is inactive, so its soil assessment cannot be changed.',
        'stale_revision' => 'This assessment was changed in another window. Reload to continue.',
        'context_changed' => 'The crop area changed after this assessment was started. Reload to continue.',
        'draft_closed' => 'This assessment is no longer open. Reload to continue.',
    ],

    'validation' => [
        'revision' => 'Reload the assessment and try again.',
        'status' => 'Choose whether to answer or skip this question.',
        'answer_required' => 'Choose an answer or skip this question.',
        'answer_invalid' => 'Choose one of the listed options.',
        'answer_skipped' => 'A skipped question cannot have an answer.',
        'answer_duplicate' => 'Choose each problem only once.',
        'problems_exclusive' => '":option" cannot be combined with other problems.',
        'reuse_skipped' => 'A skipped question cannot reuse a previous answer.',
        'reuse_unavailable' => 'There is no previous answer to reuse for this question.',
        'reuse_mismatch' => 'The answer must match the previous answer to reuse it.',
        'confirmation_required' => 'Confirm that the condition is still the same to reuse the previous answer.',
        'confirmation_not_allowed' => 'This question does not ask for a confirmation.',
        'step_invalid' => 'Choose a step from 1 to 7.',
        'steps_incomplete' => 'Answer or skip every question before the review.',
        'empty' => 'Answer at least one question, or add a note or a photo, before saving.',
        'notes_max' => 'Notes may not be longer than :max characters.',
        'question_invalid' => 'Choose one of the soil assessment questions.',
        'photo_required' => 'Choose a photo to upload.',
        'photo_invalid' => 'Upload a JPG, PNG or WebP image.',
        'photo_size' => 'Each photo may not be larger than :max KB.',
        'photo_limit' => 'You can add up to :max photos.',
    ],
];
