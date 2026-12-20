<?php

return [
    'title' => 'Soil Test',
    'subtitle_for' => 'For :activity',

    'parameters' => [
        'soil_ph' => ['label' => 'Soil pH', 'short' => 'pH'],
        'electrical_conductivity' => ['label' => 'Electrical Conductivity (EC)', 'short' => 'EC'],
        'organic_carbon' => ['label' => 'Organic Carbon (OC)', 'short' => 'Organic Carbon'],
        'nitrogen' => ['label' => 'Nitrogen (N)', 'short' => 'Nitrogen (N)'],
        'phosphorus' => ['label' => 'Phosphorus (P)', 'short' => 'Phosphorus (P)'],
        'potassium' => ['label' => 'Potassium (K)', 'short' => 'Potassium (K)'],
        'sulphur' => ['label' => 'Sulphur (S)', 'short' => 'Sulphur (S)'],
        'zinc' => ['label' => 'Zinc (Zn)', 'short' => 'Zinc (Zn)'],
        'iron' => ['label' => 'Iron (Fe)', 'short' => 'Iron (Fe)'],
        'copper' => ['label' => 'Copper (Cu)', 'short' => 'Copper (Cu)'],
        'manganese' => ['label' => 'Manganese (Mn)', 'short' => 'Manganese (Mn)'],
        'boron' => ['label' => 'Boron (B)', 'short' => 'Boron (B)'],
    ],

    'units' => [
        'unitless' => 'No unit', 'percent' => '%', 'ds_m' => 'dS/m', 'ms_cm' => 'mS/cm', 'us_cm' => 'µS/cm',
        'kg_ha' => 'kg/ha', 'mg_kg' => 'mg/kg', 'g_kg' => 'g/kg', 'ppm' => 'ppm', 'g_cm3' => 'g/cm³',
        'cmol_c_kg' => 'cmol(c)/kg', 'meq_100g' => 'meq/100 g',
    ],

    'basis' => [
        'p' => 'P (elemental)', 'p2o5' => 'P₂O₅', 'k' => 'K (elemental)', 'k2o' => 'K₂O',
        'available_n' => 'Available N', 'available_p' => 'Available P', 'available_k' => 'Available K',
        'extractable_s' => 'Extractable S', 'extractable_zn' => 'Extractable Zn', 'extractable_fe' => 'Extractable Fe',
        'extractable_cu' => 'Extractable Cu', 'extractable_mn' => 'Extractable Mn', 'extractable_b' => 'Extractable B',
        'water_suspension' => 'In water', 'water_extract_25c' => 'Water extract at 25 °C', 'water_extract' => 'Water extract',
        'organic_carbon' => 'Organic carbon (not organic matter)',
    ],

    // Test method names for the farmer's method choice; the registry is config/soil_test.php (`methods`).
    'methods' => [
        'alkaline_permanganate' => 'Alkaline permanganate',
        'olsen' => 'Olsen (sodium bicarbonate)',
        'bray_1' => 'Bray and Kurtz No. 1',
        'neutral_ammonium_acetate' => 'Neutral ammonium acetate',
        'dtpa' => 'DTPA',
        'hot_water' => 'Hot water',
        'ph_water_1_2' => 'Soil : water 1:2',
        'walkley_black' => 'Walkley-Black (wet oxidation)',
        'cacl2_0_15_percent' => '0.15% calcium chloride (CaCl₂)',
        'ec_saturated_paste' => 'Saturated paste extract (ECe)',
    ],

    // Classification status names (config/soil_test.php `statuses`), as the admin standards show them.
    'statuses' => [
        'low' => 'Low', 'medium' => 'Medium', 'high' => 'High',
        'acute_deficient' => 'Acute deficient', 'deficient' => 'Deficient', 'latent_deficient' => 'Latent deficient',
        'marginally_sufficient' => 'Marginally sufficient', 'adequate' => 'Adequate',
        'extremely_acidic' => 'Extremely acidic', 'strongly_acidic' => 'Strongly acidic', 'moderately_acidic' => 'Moderately acidic',
        'slightly_acidic' => 'Slightly acidic', 'neutral' => 'Neutral', 'moderately_alkaline' => 'Moderately alkaline', 'strongly_alkaline' => 'Strongly alkaline',
        'non_saline' => 'Non-saline', 'very_slightly_saline' => 'Very slightly saline', 'slightly_saline' => 'Slightly saline',
        'moderately_saline' => 'Moderately saline', 'strongly_saline' => 'Strongly saline',
    ],

    'sources' => [
        'current_crop' => 'Current Crop Soil Test Report',
        'farm' => 'Farm Soil Test Report',
        'previous_crop' => 'Previous Crop Soil Test Report',
    ],

    'areas' => [
        'farm' => 'Entire farm',
        'crop_area' => 'Crop area',
        'unknown' => 'Sample area not known',
    ],

    'applicability' => [
        'applicable' => 'This report covers this crop’s field.',
        'area_unknown' => 'The sample area of this report is not known.',
        'different_area' => 'This report is for a different part of the farm.',
    ],

    'banners' => [
        'current_crop' => 'A soil test report is saved for this crop.',
        'shared' => 'A soil test report is available for your farm.',
    ],

    'saved_on' => 'Saved on :date',
    'read_only' => 'This crop is no longer active. You can view its soil test reports but cannot change them.',

    'messages' => [
        'retrieved' => 'Soil test retrieved successfully.',
        'options_retrieved' => 'Soil test options retrieved successfully.',
        'created' => 'Soil test report saved.',
        'results_saved' => 'Test results saved.',
        'files_added' => 'Report files added.',
        'history_retrieved' => 'Soil test history retrieved successfully.',
        'report_retrieved' => 'Soil test report retrieved successfully.',
        'extraction_read' => 'Values read from the report. Check them before saving.',
        'extraction_already_read' => 'This report was already read. Check the values before saving.',
        'extraction_failed' => 'We could not read the values from this report.',
        'deleted' => 'Soil test report deleted.',
        'discarded' => 'This file does not look like a clear soil test report, so it was not saved.',
    ],

    'conflicts' => [
        'read_only' => 'This crop is no longer active, so its soil test reports cannot be changed.',
        'stale_revision' => 'This report was changed. Reload to see the latest.',
        'idempotency' => 'This request was already sent with different details. Reload and try again.',
        'extraction_busy' => 'This report is being read. Wait a moment and try again.',
        'stale_extraction' => 'These values were read from an older version of the report. Reload and check them again.',
        'historical_crop' => 'This report belongs to a completed or cancelled crop, so it cannot be deleted.',
        'other_crop' => 'Delete it from that crop\'s timeline.',
    ],

    // Why a report cannot be deleted from this crop (SoilTestService::deleteBlocker()).
    'delete_blockers' => [
        'historical_crop' => 'This report belongs to a completed or cancelled crop, so it cannot be deleted.',
        'other_crop' => 'Delete it from that crop\'s timeline.',
        'read_only' => 'This crop is no longer active, so its soil test reports cannot be deleted.',
    ],
    'delete_warning' => 'This report is also used by :count other crop on this farm.|This report is also used by :count other crops on this farm.',

    'validation' => [
        'required' => 'Add a report file or at least one test result.',
        'parameter_invalid' => 'Choose one of the listed soil test parameters.',
        'value_required' => 'Enter the value written in the report.',
        'value_invalid' => 'Enter a number such as 7.4 or < 0.1, or Trace or Not detected.',
        'value_decimals' => 'Use at most :max digits after the decimal point.',
        'value_range' => 'Enter a value from :min to :max.',
        'value_max' => 'The value may not be longer than :max characters.',
        'unit_invalid' => 'Choose one of the listed units.',
        'basis_invalid' => 'Choose one of the listed reporting bases.',
        'method_max' => 'The test method may not be longer than :max characters.',
        'test_date' => 'Enter a test date that is not in the future.',
        'sample_date' => 'The sample date must not be in the future or after the test date.',
        'laboratory_max' => 'The laboratory name may not be longer than :max characters.',
        'notes_max' => 'Notes may not be longer than :max characters.',
        'files_required' => 'Choose at least one report file.',
        'file_invalid' => 'Upload a JPG, PNG or WebP photo, or a PDF.',
        'file_size' => 'Each file may not be larger than :max MB.',
        'file_limit' => 'A report can have up to :max files.',
        'shared_confirmation' => 'This report is also shown for other crops on your farm. Confirm the change to save it.',
        'results_required' => 'Change at least one test result.',
        'expected_updated_at' => 'Reload the report and try again.',
        'extraction_attempt_id' => 'Reload the report and try again.',
        'filter' => 'Choose All, Farm or Crop reports.',
        'idempotency_key' => 'Send an Idempotency-Key header containing a UUID.',
    ],

    // Reading values from an uploaded report (SoilTestExtractor).
    'extraction' => [
        'statuses' => [
            'not_requested' => 'Not read',
            'review_required' => 'Check the values',
            'failed' => 'Could not read',
            'completed' => 'Values confirmed',
        ],
        'reasons' => [
            'disabled' => 'Reading reports is not available right now.',
            'no_file' => 'This report has no file to read.',
            'too_many_files' => 'Only a report with one photo or one PDF can be read.',
            'unsupported_file' => 'Only a JPG, PNG or WebP photo or a PDF can be read.',
            'file_too_large' => 'The file is too large to read.',
            'too_many_pages' => 'Only a PDF of up to 2 pages can be read.',
            'image_too_small' => 'The photo is too small to read. Take a closer, sharper photo of the report.',
            'already_read' => 'This report was already read.',
            'retries_exhausted' => 'This report could not be read. Enter the values yourself.',
        ],
        'errors' => [
            'ocr_unavailable' => 'Reading this file is not available right now.',
            'unreadable' => 'The text in this file could not be read.',
            'no_values_found' => 'No test values were found in this file.',
            'timeout' => 'Reading this file took too long.',
            'unsupported_file' => 'This file type cannot be read.',
            'low_quality' => 'The photo is not clear enough. Please fill in the values yourself.',
        ],
        'warnings' => [
            'unit_unrecognized' => 'The unit could not be read. Choose the unit shown in the report.',
            'value_range' => 'The report shows a range here. Enter the measured value.',
            'value_out_of_range' => 'This value looks too high. Check it against the report.',
            'value_conflict' => 'The report shows different values for this parameter. Enter the right one.',
            'files_changed' => 'The report files changed, so the values read earlier were removed.',
        ],
        'failed_message' => 'We could not read the values. Enter them from the report yourself.',
    ],
];
