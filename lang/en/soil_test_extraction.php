<?php

return [
    // Shown on the upload screen while reading is on.
    'notice' => 'We will read the values from your report automatically. You can check them before saving.',
    'confirmation_label' => 'Checked by you',
    'could_not_read' => 'We could not read this report.',

    'statuses' => [
        'not_requested' => 'Not read',
        'pending' => 'Waiting to read',
        'processing' => 'Reading your report',
        'review_required' => 'Review the values',
        'completed' => 'Values saved',
        'failed' => 'Could not read',
    ],

    // Why a report is not read, why reading failed, or why it cannot start.
    'reasons' => [
        'disabled' => 'Reading reports is turned off. Please enter the values yourself.',
        'manual_entry' => 'The values of this report were entered by hand.',
        'too_many_pages' => 'This PDF has more than :max pages, so it will not be read. Please enter the values yourself.',
        'too_many_images' => 'Only :max photos can be read. Please enter the values yourself.',
        'file_too_large' => 'This file is larger than :max MB, so it will not be read. Please enter the values yourself.',
        'unsupported_file' => 'This file cannot be read automatically. Please enter the values yourself.',
        'no_values_found' => 'No soil test values were found in this report.',
        'not_a_soil_report' => 'This does not look like a soil test report.',
        'unreadable' => 'The report is not clear enough to read.',
        'timeout' => 'Reading took too long. Please try again.',
        'provider_unavailable' => 'We could not read this report right now. Please try again later.',
        'provider_not_configured' => 'Reading reports is not available right now.',
        'retry_limit' => 'This report cannot be read again. Please enter the values yourself.',
        'already_completed' => 'The values of this report are already saved.',
        'no_files' => 'This report has no file to read.',
    ],

    // About the whole report, shown above the values.
    'warnings' => [
        'multiple_samples_detected' => 'This report seems to have more than one sample. Check that the values belong to one sample.',
        'unknown_parameter' => 'A value for a test we do not support was left out.',
        'date_invalid' => 'A date on the report could not be read.',
    ],

    // About one value, shown under its field.
    'issues' => [
        'conflicting_values' => 'Different values were found on the report.',
        'unit_unrecognized' => 'The unit was not recognised. Please choose it.',
        'out_of_limits' => 'This value looks too large.',
        'range_like' => 'A range was found, not one value.',
        'value_unclear' => 'The value could not be read clearly.',
    ],

    'conflicts' => [
        'stale_attempt' => 'These values are no longer current. Reload to see the latest.',
        'stale_revision' => 'This report has changed. Reload to see the latest.',
        'wrong_state' => 'These values cannot be saved now. Reload to see the latest.',
    ],

    'validation' => [
        'confirmed' => 'Confirm that you checked the values.',
        'attempt_id' => 'Reload the values and try again.',
        'results_required' => 'Keep at least one value.',
    ],

    'messages' => [
        'status_retrieved' => 'Report reading status retrieved successfully.',
        'started' => 'Reading your report.',
        'confirmed' => 'Soil test results saved.',
    ],
];
