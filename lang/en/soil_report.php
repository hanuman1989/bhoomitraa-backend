<?php

// The farmer Soil Report (SoilReportBuilder): built live from the current data, never saved.
return [
    'messages' => [
        'retrieved' => 'Soil report retrieved successfully.',
    ],
    'bases' => ['both' => 'Soil test and field assessment', 'test' => 'Soil test only', 'assessment' => 'Field assessment only', 'none' => 'No soil data yet'],
    'basis_sentences' => [
        'both' => 'This report is based on your soil lab test and what you told us about the field.',
        'test' => 'This report is based on your soil lab test. The field assessment is not filled in yet.',
        'assessment' => 'This report is based on what you told us about the field. There is no lab test, so fertilizer amounts are general, not specific to your field.',
        'none' => 'No soil test and no field assessment yet. The fertilizer amounts below are general. Fill in both to get a report for your field.',
    ],
    'summary_basis' => [
        'both' => 'Built from your soil test and field assessment.',
        'test' => 'Built from your lab test. Add the field assessment to see problems too.',
        'assessment' => 'Built from your field assessment. Fertilizer amounts are general.',
        'none' => 'General report for now. Fill in Soil Assessment or Soil Test.',
    ],
    'todo' => [
        'assessment' => ['title' => 'Tell us about the field', 'subtitle' => 'Then we can find soil problems'],
        'soil_test' => ['title' => 'Get a soil test', 'subtitle' => 'Then you get the right amount'],
        'no_recommendation' => ['title' => 'Ask an expert for fertilizer amounts', 'subtitle' => 'Not set for this crop yet'],
        'apply' => ['title' => 'Apply :nutrients fertilizer', 'subtitle' => 'Amounts for each are below'],
        'no_product' => ['title' => 'No product listed for :nutrient', 'subtitle' => 'The amount is below; ask an expert which product'],
    ],
    // Soil test values.
    'states' => [
        'rated' => 'Rated', 'not_comparable' => 'Could not compare', 'gap' => 'Between ranges',
        'qualitative' => 'Could not compare', 'no_standard' => 'Could not compare', 'not_tested' => 'Not tested',
    ],
    'reasons' => [
        'unit_missing' => 'The report does not give a unit for this value.',
        'unit_mismatch' => 'The unit differs from the standard, so it cannot be compared.',
        'basis_mismatch' => 'The value is reported in another form (for example P₂O₅ instead of P), so it cannot be compared.',
        'method_missing' => 'The report does not name the test method, so the standard cannot be chosen.',
        'method_mismatch' => 'The test method differs from the standard, so it cannot be compared.',
    ],
    // Problems.
    'problem_from' => 'You said: :answers',
    'evidence' => [
        'from_assessment' => 'From what you told', 'needs_check' => 'Needs checking',
        'confirmed_by_test' => 'Confirmed by test', 'ruled_out_by_test' => 'Not found in test',
    ],
    'problem_reasons' => [
        'ruled_out' => 'Your soil test shows :values, so this problem was not found.',
        'confirmed' => 'Your soil test shows :values.',
        'needs_check' => 'This is not certain from your answers. A soil test or an expert can confirm it.',
    ],
    'treatment_roles' => [
        'primary' => 'Main step', 'supportive' => 'Also helps', 'alternative' => 'Alternative',
        'preventive' => 'Prevention', 'confirmation' => 'Check first',
    ],
    'ask_expert_amount' => 'Ask an agriculture expert for the amount',
    // Fertilizer.
    'no_recommendation' => 'No fertilizer amount is set for this crop yet. Ask an agriculture expert.',
    'no_product' => 'No fertilizer with this nutrient is listed with us yet. Ask your dealer or an agriculture expert.',
    'quantity_from_test' => 'Your soil :nutrient is :level',
    'general_amount' => 'General amount',
    'quantity_reasons' => [
        'no_soil_test' => 'There is no soil test, so the general amount is shown.',
        'no_standard' => 'No approved soil test standard is linked to this nutrient, so the general amount is shown.',
        'not_tested' => 'This was not tested, so the general amount is shown.',
        'not_rated' => 'The test value could not be rated, so the general amount is shown.',
        'no_level_row' => 'No amount is set for this soil level, so the general amount is shown.',
    ],
    'area_reasons' => [
        'area_missing' => 'The crop area is not known, so amounts are per hectare only.',
        'area_unit_unknown' => 'The area unit cannot be converted to hectares, so amounts are per hectare only.',
    ],
];
