<?php

// Retired soil test standards: the 24 versioned profiles this repository held until the
// parameter-keyed configuration (config/soil_test_standards.php) replaced them. Copied verbatim
// from commit e0adf2d, including each profile's own parameter_code.
//
// Historical reference only. Nothing here is selectable or classifies a result: it keeps saved
// references (e.g. a fertilizer recommendation row that names n_v1) readable, and lets a reviewer
// compare a retired definition with the current one (SoilTestClassifier::isEquivalentToCurrent()).
// The external 35-profile review file (with the *_v3 candidates) was never committed; its selected
// definitions are the current standards. Never edit a definition here.

return [
    'sources' => [
        'goi_2011' => [
            'title' => 'Methods Manual: Soil Testing in India',
            'publisher' => 'Department of Agriculture & Cooperation, Government of India',
            'year' => 2011,
            'url' => 'https://agriculture.uk.gov.in/files/Soil_Testing_Method_by_Govt_of_India.pdf',
        ],
        'goi_school_soil_manual' => [
            'title' => 'Soil Sampling & Testing Manual for Class XI-XII Students',
            'publisher' => 'Ministry of Agriculture and Farmers Welfare, Ministry of Education and CBSE',
            'year' => null,
            'url' => 'https://soilhealth.dac.gov.in/files/Manual/140723_ManualClass11_12.pdf',
        ],
    ],

    'standards' => [
        // Government of India: 2011 Methods Manual.
        'n_v1' => [
            'parameter_code' => 'nitrogen',
            'compatible_nutrient_codes' => ['N'],
            'unit_code' => 'kg_ha',
            'reporting_basis' => 'available_n',
            'test_method' => 'alkaline_permanganate',
            'source' => 'goi_2011',
            'source_reference' => 'Table 1, printed p. 33',
            'is_verified' => true,
            'is_active' => true,
            'review_notes' => 'Reviewed against Table 1 and the mineralizable N method (printed pp. 89-90). Only reported available N in kg/ha by alkaline permanganate; total N and OC-derived estimates are incompatible. Broad national classes; local calibration and independent crop/context dose approval remain necessary. No measurement conversion or generated dose.',
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 280, 'min_operator' => '>=', 'max_value' => 560, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 560, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Broad fertility rating only; review local calibration and soil mass/depth basis.
        ],

        'p_v1' => [
            'parameter_code' => 'phosphorus',
            'compatible_nutrient_codes' => ['P2O5'],
            'unit_code' => 'kg_ha',
            'reporting_basis' => 'available_p',
            'test_method' => 'olsen',
            'source' => 'goi_2011',
            'source_reference' => 'Table 1, printed p. 33',
            'is_verified' => false,
            'is_active' => false,
            'applicability' => ['soil_reaction' => 'alkaline'],
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => 24.6, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 24.6, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Alkaline soils only; confirm elemental P basis. Do not compare P2O5 directly.
        ],

        'k_v1' => [
            'parameter_code' => 'potassium',
            'compatible_nutrient_codes' => ['K2O'],
            'unit_code' => 'kg_ha',
            'reporting_basis' => 'available_k',
            'test_method' => 'neutral_ammonium_acetate',
            'source' => 'goi_2011',
            'source_reference' => 'Table 1, printed p. 33',
            'is_verified' => true,
            'is_active' => true,
            'review_notes' => 'Reviewed against Table 1 and neutral 1 M ammonium acetate extraction (printed pp. 99-100). Classify reported elemental available K in kg/ha. K2O identifies the independently approved dose basis, not the laboratory value. Broad national classes with local limitations; calibration and crop/context dose review remain necessary. No automatic conversion or farmer quantity calculation.',
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 108, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 108, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 280, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Confirm elemental K basis and local calibration. Do not compare K2O directly.
        ],

        'oc_v1' => [
            'parameter_code' => 'organic_carbon',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'percent',
            'reporting_basis' => 'organic_carbon',
            'test_method' => null,
            'source' => 'goi_2011',
            'source_reference' => 'Table 1, printed p. 33',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.5, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 0.5, 'min_operator' => '>=', 'max_value' => 0.75, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 0.75, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Table 1 does not specify the OC method; confirm method before activation. Not a substitute for measured N.
        ],

        's_v1' => [
            'parameter_code' => 'sulphur',
            'compatible_nutrient_codes' => ['S'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_s',
            'test_method' => 'cacl2',
            'source' => 'goi_2011',
            'source_reference' => 'Table 6, printed p. 39',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
            ],
            // Usual critical level, published range 8–30 ppm. Confirm method and local calibration; sufficient means not below the selected deficiency cutoff.
            // published_critical_level: {"usual": 10, "range": [8, 30]}
        ],

        'zn_v1' => [
            'parameter_code' => 'zinc',
            'compatible_nutrient_codes' => ['Zn'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_zn',
            'test_method' => 'dtpa',
            'source' => 'goi_2011',
            'source_reference' => 'Table 6, printed p. 39',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.6, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 0.6, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
            ],
            // Usual critical level varies (0.4–1.2 ppm); confirm applicability and equality convention.
            // published_critical_level: {"usual": 0.6, "range": [0.4, 1.2]}
        ],

        'fe_v1' => [
            'parameter_code' => 'iron',
            'compatible_nutrient_codes' => ['Fe'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_fe',
            'test_method' => 'dtpa',
            'source' => 'goi_2011',
            'source_reference' => 'Table 6, printed p. 39',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [],
            // Published critical level is a range; select an applicable calibrated cutoff through scientific review, not a default guess.
            // published_critical_level: {"range": [2.5, 4.5]}
        ],

        'cu_v1' => [
            'parameter_code' => 'copper',
            'compatible_nutrient_codes' => ['Cu'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_cu',
            'test_method' => 'dtpa',
            'source' => 'goi_2011',
            'source_reference' => 'Table 6, printed p. 39',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.2, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 0.2, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
            ],
            // Confirm crop/soil applicability and equality convention.
            // published_critical_level: 0.2
        ],

        'mn_v1' => [
            'parameter_code' => 'manganese',
            'compatible_nutrient_codes' => ['Mn'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_mn',
            'test_method' => 'dtpa',
            'source' => 'goi_2011',
            'source_reference' => 'Table 6, printed p. 39',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 2, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 2, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
            ],
            // Confirm crop/soil applicability and equality convention.
            // published_critical_level: 2
        ],

        'b_v1' => [
            'parameter_code' => 'boron',
            'compatible_nutrient_codes' => ['B'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_b',
            'test_method' => 'hot_water',
            'source' => 'goi_2011',
            'source_reference' => 'Table 6, printed p. 39',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.5, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 0.5, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null],
            ],
            // Deficiency screening only; does not classify excess or toxicity.
            // published_critical_level: 0.5
        ],

        'ph_v1' => [
            'parameter_code' => 'soil_ph',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'unitless',
            'reporting_basis' => 'water_suspension',
            'test_method' => 'ph_water_1_2',
            'source' => 'goi_2011',
            'source_reference' => 'Table 14, printed p. 78',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [],
            // Published ranges are expressed at one-decimal increments; resolve measurement precision and method compatibility before activation.
            // published_ranges: ["<4.6", "4.6–5.5", "5.6–6.5", "6.6–6.9", "7.0", "7.1–8.5", ">8.5"]
        ],

        'ec_v1' => [
            'parameter_code' => 'electrical_conductivity',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'ds_m',
            'reporting_basis' => 'water_extract_25c',
            'test_method' => 'ec_water_1_2',
            'source' => 'goi_2011',
            'source_reference' => 'Table 18, printed p. 82',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [],
            // Printed table leaves a gap between 2 and 4 and overlaps at 8; review an applicable complete standard. Do not mix with saturated-paste EC.
            // published_ranges: ["0–2", "4–8", "8–15", ">15"]
        ],

        // Government school manual: Digital Soil Testing Mini Lab.
        // Confirm device, method, calibration and reporting basis. For micronutrients,
        // equality at the cutoff is unspecified; STL and meter values are not interchangeable.

        'n_v2' => [
            'parameter_code' => 'nitrogen',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'kg_ha',
            'reporting_basis' => 'available_n',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed p. 28 (PDF page 32)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 280, 'min_operator' => '>=', 'max_value' => 560, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 560, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Confirm soil mass/depth basis and regional calibration.
        ],

        'p_v2' => [
            'parameter_code' => 'phosphorus',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'kg_ha',
            'reporting_basis' => 'available_p',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed p. 28 (PDF page 32)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => 25, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 25, 'min_operator' => '>', 'max_value' => 50, 'max_operator' => '<='],
                ['status' => 'very_high', 'min_value' => 50, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Confirm elemental versus oxide reporting basis; the p. 28 table does not resolve this. Confirm soil mass/depth basis and regional calibration.
        ],

        'k_v2' => [
            'parameter_code' => 'potassium',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'kg_ha',
            'reporting_basis' => 'available_k',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed p. 28 (PDF page 32)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 120, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 120, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 280, 'min_operator' => '>', 'max_value' => 600, 'max_operator' => '<='],
                ['status' => 'very_high', 'min_value' => 600, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Confirm elemental versus oxide reporting basis; the p. 28 table does not resolve this. Confirm soil mass/depth basis and regional calibration.
        ],

        'oc_v2' => [
            'parameter_code' => 'organic_carbon',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'percent',
            'reporting_basis' => 'organic_carbon',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed p. 28 (PDF page 32)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.5, 'max_operator' => '<'],
                ['status' => 'medium', 'min_value' => 0.5, 'min_operator' => '>=', 'max_value' => 0.75, 'max_operator' => '<='],
                ['status' => 'high', 'min_value' => 0.75, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // Diagnostic parameter only; do not use as a fertilizer dose nutrient.
        ],

        's_v2' => [
            'parameter_code' => 'sulphur',
            'compatible_nutrient_codes' => ['S'],
            'unit_code' => 'ppm',
            'reporting_basis' => 'extractable_s',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed pp. 29-30 (PDF pages 33-34)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 10, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // published_critical_level: {"classification_table_ppm": 10, "stl_mg_per_kg": 10, "meter_mg_per_kg": 10}
            // published_method_reference: "cacl2"
        ],

        'zn_v2' => [
            'parameter_code' => 'zinc',
            'compatible_nutrient_codes' => ['Zn'],
            'unit_code' => 'ppm',
            'reporting_basis' => 'extractable_zn',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed pp. 29-30 (PDF pages 33-34)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.6, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 0.6, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // published_critical_level: {"classification_table_ppm": 0.6, "stl_mg_per_kg": 0.6, "meter_mg_per_kg": 1.3}
            // published_method_reference: "dtpa"
        ],

        'fe_v2' => [
            'parameter_code' => 'iron',
            'compatible_nutrient_codes' => ['Fe'],
            'unit_code' => 'ppm',
            'reporting_basis' => 'extractable_fe',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed pp. 29-30 (PDF pages 33-34)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 4.5, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 4.5, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // published_critical_level: {"classification_table_ppm": 4.5, "stl_mg_per_kg": 4.5, "meter_mg_per_kg": 14}
            // published_method_reference: "dtpa"
        ],

        'cu_v2' => [
            'parameter_code' => 'copper',
            'compatible_nutrient_codes' => ['Cu'],
            'unit_code' => 'ppm',
            'reporting_basis' => 'extractable_cu',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed pp. 29-30 (PDF pages 33-34)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.2, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 0.2, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // published_critical_level: {"classification_table_ppm": 0.2, "stl_mg_per_kg": 0.2, "meter_mg_per_kg": 0.72}
            // published_method_reference: "dtpa"
        ],

        'mn_v2' => [
            'parameter_code' => 'manganese',
            'compatible_nutrient_codes' => ['Mn'],
            'unit_code' => 'ppm',
            'reporting_basis' => 'extractable_mn',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed pp. 29-30 (PDF pages 33-34)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [],
            // Conflicting cutoff: p. 29 gives 2.0 ppm; p. 30 gives 2.5 mg/kg for STL and meter. Resolve before defining executable ranges.
            // published_critical_level: {"classification_table_ppm": 2, "stl_mg_per_kg": 2.5, "meter_mg_per_kg": 2.5}
            // published_method_reference: "dtpa"
        ],

        'b_v2' => [
            'parameter_code' => 'boron',
            'compatible_nutrient_codes' => ['B'],
            'unit_code' => 'ppm',
            'reporting_basis' => 'extractable_b',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed pp. 29-30 (PDF pages 33-34)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.5, 'max_operator' => '<'],
                ['status' => 'sufficient', 'min_value' => 0.5, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null],
            ],
            // This table screens deficiency only; it does not establish a toxicity threshold.
            // published_critical_level: {"classification_table_ppm": 0.5, "stl_mg_per_kg": 0.5, "meter_mg_per_kg": 0.5}
            // published_method_reference: "hot_water"
        ],

        'ph_v2' => [
            'parameter_code' => 'soil_ph',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'unitless',
            'reporting_basis' => 'water_suspension',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed p. 26 (PDF page 30)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [],
            // Published classes overlap at boundaries and leave values above 8 through 8.5 unresolved. Do not invent equality conventions or missing ranges.
            // published_ranges: {"extremely_acid": "<4", "strongly_acid": "4-5", "moderately_acid": "5-6", "slightly_acid": "6-7", "neutral": "7", "moderately_alkaline": "7-8", "strongly_alkaline": ">8.5"}
        ],

        'ec_v2' => [
            'parameter_code' => 'electrical_conductivity',
            'compatible_nutrient_codes' => [],
            'unit_code' => 'ds_m',
            'reporting_basis' => 'water_extract',
            'test_method' => null,
            'source' => 'goi_school_soil_manual',
            'source_reference' => 'Chapter 5, printed p. 27 (PDF page 31)',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [],
            // Adjacent printed ranges share boundaries. Confirm extraction ratio, soil type, temperature basis and exact boundary assignment; do not equate with saturated-paste EC.
            // published_ranges: {"non_saline": "0-0.4", "very_slightly_saline": "0.4-0.8", "moderately_saline": "0.8-1.6", "strongly_saline": ">1.6"}
            // published_context: "Manual specifies distinct soil-water contexts for alluvial and black soils; resolve method compatibility before enabling."
        ],

    ],
];
