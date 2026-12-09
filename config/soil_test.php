<?php

/*
 * The Soil Test smart action: the lab parameter registry, units and file limits.
 *
 * `parameters` lists the 12 supported lab parameters in display order. Labels live in
 * lang/{en,hi}/soil_test.php. `group` is `primary` (shown first) or `more` (behind "More
 * parameters"). `units` are the allowed unit codes, the default first; pH is unitless and has no
 * choice. `basis` lists the reporting bases a lab may state (P or P₂O₅, K or K₂O). The card shows
 * an icon (`icon`, a frontend icon key) or a letter badge (`symbol`).
 * `standard_bases` lists the reporting bases the classification standards use (e.g. available N).
 * A farmer may also choose one of them, so a report that states it can be compared; together with
 * `basis` they are the parameter's basis options. Choosing a basis never converts a value: P is not
 * P₂O₅, K is not K₂O and total is not available.
 *
 * The parameter registry stores what the report says. Approved classification standards
 * are maintained in soil_test_standards.php; report capture does not classify results.
 */
return [
    'parameters' => [
        'soil_ph' => ['group' => 'primary', 'icon' => 'FlaskConicalIcon', 'units' => ['unitless'], 'max' => 14, 'standard_bases' => ['water_suspension']],
        'electrical_conductivity' => ['group' => 'primary', 'icon' => 'DropletsIcon', 'units' => ['ds_m', 'ms_cm', 'us_cm'], 'standard_bases' => ['water_extract_25c', 'water_extract']],
        'organic_carbon' => ['group' => 'primary', 'icon' => 'SproutIcon', 'units' => ['percent', 'g_kg'], 'standard_bases' => ['organic_carbon']],
        'nitrogen' => ['group' => 'primary', 'symbol' => 'N', 'units' => ['kg_ha', 'mg_kg', 'ppm'], 'standard_bases' => ['available_n']],
        'phosphorus' => ['group' => 'primary', 'symbol' => 'P', 'units' => ['kg_ha', 'mg_kg', 'ppm'], 'basis' => ['p', 'p2o5'], 'standard_bases' => ['available_p']],
        'potassium' => ['group' => 'primary', 'symbol' => 'K', 'units' => ['kg_ha', 'mg_kg', 'ppm'], 'basis' => ['k', 'k2o'], 'standard_bases' => ['available_k']],
        'sulphur' => ['group' => 'more', 'symbol' => 'S', 'units' => ['ppm', 'mg_kg', 'kg_ha'], 'standard_bases' => ['extractable_s']],
        'zinc' => ['group' => 'more', 'symbol' => 'Zn', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_zn']],
        'iron' => ['group' => 'more', 'symbol' => 'Fe', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_fe']],
        'copper' => ['group' => 'more', 'symbol' => 'Cu', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_cu']],
        'manganese' => ['group' => 'more', 'symbol' => 'Mn', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_mn']],
        'boron' => ['group' => 'more', 'symbol' => 'B', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_b']],
    ],

    // Every unit code a result may carry (SRS §15.2); labels in the lang files.
    'units' => ['unitless', 'percent', 'ds_m', 'ms_cm', 'us_cm', 'kg_ha', 'mg_kg', 'g_kg', 'ppm', 'g_cm3', 'cmol_c_kg', 'meq_100g'],

    // Values are never negative. A parameter's own `max` wins; a percentage is at most 100.
    'max_value' => 1000000,
    'max_decimals' => 6,

    // Report pages: images or PDF on the private disk, delivered only through the authenticated file route.
    'files' => [
        'disk' => 'private',
        'directory' => 'soil-tests',
        'max_files' => 10,
        'max_kb' => 10240,
        'mime_types' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
        'extensions' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
    ],

    'notes_max_length' => 1000,

    'history_per_page' => 10,

    // A repeated Idempotency-Key within this time returns the first result instead of a second report.
    'idempotency_hours' => 24,
];
