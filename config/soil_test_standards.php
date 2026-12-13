<?php

// Bhoomitraa: one current classification definition for each of the 12 soil test parameters.
// Structural revision of soil_test_standards(4).php; not a new scientific approval.
// The standards array key is the parameter code. No duplicate parameter_code field.
// Selected definitions preserve their original ranges, methods, dose associations and flags.
// Only nitrogen and potassium retain the input file's verified/active flags.
// All other profiles require scientific and integration approval before activation.
// Classify each confirmed result independently using compatible unit, basis, method and context.
// Unknown metadata is not a wildcard. Preserve valid measurements and report unavailable ratings.
// Range operators are explicit; null bounds are unbounded. Do not round, extrapolate or guess.
// Intentional source gaps remain unclassified. Classification does not establish fertilizer doses.
// compatible_nutrient_codes identifies independent dose-record associations, not measurement equivalence.
// Method aliases identify the same procedure only; do not infer methods or approve aliases automatically.
// IMPORTANT: this is a proposed replacement contract, not a drop-in legacy config.
// Archive the original 35-profile configuration for historical reports and recommendation references.
// Migrate only references with identical scientific definitions after checking their historical meaning.
// Never map discarded profiles to a different definition simply because the parameter is the same.
// Persist the exact definition/revision in report snapshots before future scientific changes.
// Update classifier/config consumers to read the parameter code from the array key.
// Review pH precision, phosphorus applicability, EC method coverage and new nutrient statuses.
// Six ICAR diagnostic profiles retain empty dose associations pending independent approval.

return [
    'sources' => [
        'goi_2011' => [
            'title' => 'Methods Manual: Soil Testing in India',
            'publisher' => 'Department of Agriculture & Cooperation, Government of India',
            'year' => 2011,
            'url' => 'https://agriculture.uk.gov.in/files/Soil_Testing_Method_by_Govt_of_India.pdf',
        ],
        'icar_aicrp_2021' => [
            'title' => 'Deficiency of phyto-available sulphur, zinc, boron, iron, copper and manganese in soils of India',
            'publisher' => 'Shukla et al., Scientific Reports; ICAR-AICRP on MSPE',
            'year' => 2021,
            'url' => 'https://www.nature.com/articles/s41598-021-99040-2',
        ],
        'usda_nrcs_2024' => [
            'title' => 'Field Book for Describing and Sampling Soils, Version 4.0',
            'publisher' => 'USDA Natural Resources Conservation Service',
            'year' => 2024,
            'url' => 'https://www.nrcs.usda.gov/sites/default/files/2025-04/Field-Book-for-Describing-and-Sampling-Soils-v4.pdf',
        ],
    ],

    'method_aliases' => [
        // Methods Manual 2011, printed pp. 89-90: available N by the alkaline permanganate method (Subbiah and Asija).
        'alkaline_permanganate' => ['Alkaline permanganate', 'Alkaline permanganate method', 'Alkaline KMnO4', 'Alkaline KMnO4 method',
            'Subbiah and Asija', 'Subbiah & Asija'],
        // Methods Manual 2011, printed pp. 99-100: available K by neutral normal (1 M, pH 7) ammonium acetate extraction.
        'neutral_ammonium_acetate' => ['Neutral ammonium acetate', 'Neutral normal ammonium acetate', 'Neutral 1N ammonium acetate',
            'Neutral 1 M ammonium acetate', 'Neutral N NH4OAc', 'Neutral 1N NH4OAc'],
        'olsen' => ['Olsen method', 'Olsen sodium bicarbonate method'],
        'dtpa' => ['DTPA extraction'],
        'hot_water' => ['Hot water extraction'],
        'cacl2_0_15_percent' => ['0.15% CaCl2 extraction'],
        'walkley_black' => ['Walkley-Black method', 'Walkley and Black method'],
        'ph_water_1_2' => ['pH in water (1:2 soil:water)'],
        'ec_saturated_paste' => ['Saturated paste extract EC', 'ECe'],
    ],

    'standards' => [
        // Selected source profile: n_v1.
        'nitrogen' => [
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
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<'], // Example: 140 => low
                ['status' => 'medium', 'min_value' => 280, 'min_operator' => '>=', 'max_value' => 560, 'max_operator' => '<='], // Example: 420 => medium
                ['status' => 'high', 'min_value' => 560, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 700 => high
            ],
            // Broad fertility rating only; review local calibration and soil mass/depth basis.
        ],

        // Selected source profile: p_v1.
        'phosphorus' => [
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
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<'], // Example: 5 => low
                ['status' => 'medium', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => 24.6, 'max_operator' => '<='], // Example: 17.3 => medium
                ['status' => 'high', 'min_value' => 24.6, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 30.75 => high
            ],
            // Alkaline soils only; confirm elemental P basis. Do not compare P2O5 directly.
        ],

        // Selected source profile: k_v1.
        'potassium' => [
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
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 108, 'max_operator' => '<'], // Example: 54 => low
                ['status' => 'medium', 'min_value' => 108, 'min_operator' => '>=', 'max_value' => 280, 'max_operator' => '<='], // Example: 194 => medium
                ['status' => 'high', 'min_value' => 280, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 350 => high
            ],
            // Confirm elemental K basis and local calibration. Do not compare K2O directly.
        ],

        // Selected source profile: oc_v3.
        'organic_carbon' => [
            'compatible_nutrient_codes' => [],
            'unit_code' => 'percent',
            'reporting_basis' => 'organic_carbon',
            'test_method' => 'walkley_black',
            'source' => 'goi_2011',
            'source_reference' => 'Table 1, p. 33; volumetric method, pp. 84–85',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => 'Candidate linkage only: Table 1 does not explicitly identify the OC assay. Walkley-Black method is documented separately. Confirm calibration and correction factor before use. Not total organic matter or available nitrogen.',
            'classification_ranges' => [
                ['status' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.5, 'max_operator' => '<'], // Example: 0.25 => low
                ['status' => 'medium', 'min_value' => 0.5, 'min_operator' => '>=', 'max_value' => 0.75, 'max_operator' => '<='], // Example: 0.625 => medium
                ['status' => 'high', 'min_value' => 0.75, 'min_operator' => '>', 'max_value' => 100, 'max_operator' => '<='], // Example: 50.375 => high
            ],
        ],

        // Selected source profile: s_v3.
        'sulphur' => [
            'compatible_nutrient_codes' => ['S'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_s',
            'test_method' => 'cacl2_0_15_percent',
            'source' => 'icar_aicrp_2021',
            'source_reference' => 'Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => '0.15% calcium chloride extract; spectrophotometric determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
            'classification_ranges' => [
                ['status' => 'acute_deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 7.5, 'max_operator' => '<='], // Example: 3.75 => acute_deficient
                ['status' => 'deficient', 'min_value' => 7.5, 'min_operator' => '>', 'max_value' => 15, 'max_operator' => '<='], // Example: 11.25 => deficient
                ['status' => 'latent_deficient', 'min_value' => 15, 'min_operator' => '>', 'max_value' => 22.5, 'max_operator' => '<='], // Example: 18.75 => latent_deficient
                ['status' => 'marginally_sufficient', 'min_value' => 22.5, 'min_operator' => '>', 'max_value' => 30, 'max_operator' => '<='], // Example: 26.25 => marginally_sufficient
                ['status' => 'adequate', 'min_value' => 30, 'min_operator' => '>', 'max_value' => 40, 'max_operator' => '<='], // Example: 35 => adequate
                ['status' => 'high', 'min_value' => 40, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 50 => high
            ],
        ],

        // Selected source profile: zn_v3.
        'zinc' => [
            'compatible_nutrient_codes' => ['Zn'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_zn',
            'test_method' => 'dtpa',
            'source' => 'icar_aicrp_2021',
            'source_reference' => 'Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => 'DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
            'classification_ranges' => [
                ['status' => 'acute_deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.3, 'max_operator' => '<='], // Example: 0.15 => acute_deficient
                ['status' => 'deficient', 'min_value' => 0.3, 'min_operator' => '>', 'max_value' => 0.6, 'max_operator' => '<='], // Example: 0.45 => deficient
                ['status' => 'latent_deficient', 'min_value' => 0.6, 'min_operator' => '>', 'max_value' => 0.9, 'max_operator' => '<='], // Example: 0.75 => latent_deficient
                ['status' => 'marginally_sufficient', 'min_value' => 0.9, 'min_operator' => '>', 'max_value' => 1.2, 'max_operator' => '<='], // Example: 1.05 => marginally_sufficient
                ['status' => 'adequate', 'min_value' => 1.2, 'min_operator' => '>', 'max_value' => 1.8, 'max_operator' => '<='], // Example: 1.5 => adequate
                ['status' => 'high', 'min_value' => 1.8, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 2.25 => high
            ],
        ],

        // Selected source profile: fe_v3.
        'iron' => [
            'compatible_nutrient_codes' => ['Fe'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_fe',
            'test_method' => 'dtpa',
            'source' => 'icar_aicrp_2021',
            'source_reference' => 'Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => 'DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
            'classification_ranges' => [
                ['status' => 'acute_deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 2.5, 'max_operator' => '<='], // Example: 1.25 => acute_deficient
                ['status' => 'deficient', 'min_value' => 2.5, 'min_operator' => '>', 'max_value' => 4.5, 'max_operator' => '<='], // Example: 3.5 => deficient
                ['status' => 'latent_deficient', 'min_value' => 4.5, 'min_operator' => '>', 'max_value' => 6.5, 'max_operator' => '<='], // Example: 5.5 => latent_deficient
                ['status' => 'marginally_sufficient', 'min_value' => 6.5, 'min_operator' => '>', 'max_value' => 8.5, 'max_operator' => '<='], // Example: 7.5 => marginally_sufficient
                ['status' => 'adequate', 'min_value' => 8.5, 'min_operator' => '>', 'max_value' => 10.5, 'max_operator' => '<='], // Example: 9.5 => adequate
                ['status' => 'high', 'min_value' => 10.5, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 13.125 => high
            ],
        ],

        // Selected source profile: cu_v3.
        'copper' => [
            'compatible_nutrient_codes' => ['Cu'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_cu',
            'test_method' => 'dtpa',
            'source' => 'icar_aicrp_2021',
            'source_reference' => 'Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => 'DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
            'classification_ranges' => [
                ['status' => 'acute_deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.2, 'max_operator' => '<='], // Example: 0.1 => acute_deficient
                ['status' => 'deficient', 'min_value' => 0.2, 'min_operator' => '>', 'max_value' => 0.4, 'max_operator' => '<='], // Example: 0.3 => deficient
                ['status' => 'latent_deficient', 'min_value' => 0.4, 'min_operator' => '>', 'max_value' => 0.6, 'max_operator' => '<='], // Example: 0.5 => latent_deficient
                ['status' => 'marginally_sufficient', 'min_value' => 0.6, 'min_operator' => '>', 'max_value' => 0.8, 'max_operator' => '<='], // Example: 0.7 => marginally_sufficient
                ['status' => 'adequate', 'min_value' => 0.8, 'min_operator' => '>', 'max_value' => 1, 'max_operator' => '<='], // Example: 0.9 => adequate
                ['status' => 'high', 'min_value' => 1, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 1.25 => high
            ],
        ],

        // Selected source profile: mn_v3.
        'manganese' => [
            'compatible_nutrient_codes' => ['Mn'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_mn',
            'test_method' => 'dtpa',
            'source' => 'icar_aicrp_2021',
            'source_reference' => 'Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => 'DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
            'classification_ranges' => [
                ['status' => 'acute_deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 1, 'max_operator' => '<='], // Example: 0.5 => acute_deficient
                ['status' => 'deficient', 'min_value' => 1, 'min_operator' => '>', 'max_value' => 3, 'max_operator' => '<='], // Example: 2 => deficient
                ['status' => 'latent_deficient', 'min_value' => 3, 'min_operator' => '>', 'max_value' => 5, 'max_operator' => '<='], // Example: 4 => latent_deficient
                ['status' => 'marginally_sufficient', 'min_value' => 5, 'min_operator' => '>', 'max_value' => 7, 'max_operator' => '<='], // Example: 6 => marginally_sufficient
                ['status' => 'adequate', 'min_value' => 7, 'min_operator' => '>', 'max_value' => 9, 'max_operator' => '<='], // Example: 8 => adequate
                ['status' => 'high', 'min_value' => 9, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 11.25 => high
            ],
        ],

        // Selected source profile: b_v3.
        'boron' => [
            'compatible_nutrient_codes' => ['B'],
            'unit_code' => 'mg_kg',
            'reporting_basis' => 'extractable_b',
            'test_method' => 'hot_water',
            'source' => 'icar_aicrp_2021',
            'source_reference' => 'Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => 'Hot-water extract; azomethine-H colorimetric determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
            'classification_ranges' => [
                ['status' => 'acute_deficient', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 0.2, 'max_operator' => '<='], // Example: 0.1 => acute_deficient
                ['status' => 'deficient', 'min_value' => 0.2, 'min_operator' => '>', 'max_value' => 0.5, 'max_operator' => '<='], // Example: 0.35 => deficient
                ['status' => 'latent_deficient', 'min_value' => 0.5, 'min_operator' => '>', 'max_value' => 0.7, 'max_operator' => '<='], // Example: 0.6 => latent_deficient
                ['status' => 'marginally_sufficient', 'min_value' => 0.7, 'min_operator' => '>', 'max_value' => 0.9, 'max_operator' => '<='], // Example: 0.8 => marginally_sufficient
                ['status' => 'adequate', 'min_value' => 0.9, 'min_operator' => '>', 'max_value' => 1.1, 'max_operator' => '<='], // Example: 1 => adequate
                ['status' => 'high', 'min_value' => 1.1, 'min_operator' => '>', 'max_value' => null, 'max_operator' => null], // Example: 1.375 => high
            ],
        ],

        // Selected source profile: ph_v1; method-specific candidate, precision gaps unresolved.
        'soil_ph' => [
            'compatible_nutrient_codes' => [],
            'unit_code' => 'unitless',
            'reporting_basis' => 'water_suspension',
            'test_method' => 'ph_water_1_2',
            'source' => 'goi_2011',
            'source_reference' => 'Table 14, printed p. 78',
            'is_verified' => false,
            'is_active' => false,
            'classification_ranges' => [
                ['status' => 'extremely_acidic', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 4.6, 'max_operator' => '<'], // Example: 2.3 => extremely_acidic
                ['status' => 'strongly_acidic', 'min_value' => 4.6, 'min_operator' => '>=', 'max_value' => 5.5, 'max_operator' => '<='], // Example: 5.05 => strongly_acidic
                ['status' => 'moderately_acidic', 'min_value' => 5.6, 'min_operator' => '>=', 'max_value' => 6.5, 'max_operator' => '<='], // Example: 6.05 => moderately_acidic
                ['status' => 'slightly_acidic', 'min_value' => 6.6, 'min_operator' => '>=', 'max_value' => 6.9, 'max_operator' => '<='], // Example: 6.75 => slightly_acidic
                ['status' => 'neutral', 'min_value' => 7, 'min_operator' => '>=', 'max_value' => 7, 'max_operator' => '<='], // Example: 7 => neutral
                ['status' => 'moderately_alkaline', 'min_value' => 7.1, 'min_operator' => '>=', 'max_value' => 8.5, 'max_operator' => '<='], // Example: 7.8 => moderately_alkaline
                ['status' => 'strongly_alkaline', 'min_value' => 8.5, 'min_operator' => '>', 'max_value' => 14, 'max_operator' => '<='], // Example: 11.25 => strongly_alkaline
            ],
            // Literal Table 14 values; no rounding. Examples 5.55, 6.55, 6.95 and 7.05 are unclassified. 0–14 is the instrument domain.
            // Published ranges are expressed at one-decimal increments; resolve measurement precision and method compatibility before activation.
            // published_ranges: ["<4.6", "4.6–5.5", "5.6–6.5", "6.6–6.9", "7.0", "7.1–8.5", ">8.5"]
        ],

        // Selected source profile: ec_v3; ECe only, not routine 1:2 or 1:5 extracts.
        'electrical_conductivity' => [
            'compatible_nutrient_codes' => [],
            'unit_code' => 'ds_m',
            'reporting_basis' => 'water_extract_25c',
            'test_method' => 'ec_saturated_paste',
            'source' => 'usda_nrcs_2024',
            'source_reference' => 'p. 2-91 (PDF page 141), Salinity Class',
            'is_verified' => false,
            'is_active' => false,
            'review_notes' => 'ECe only, measured on saturated paste extract and reported at 25 C. Do not apply to 1:2, 1:5, apparent field EC, or irrigation water. New method identifier; integration approval required.',
            'classification_ranges' => [
                ['status' => 'non_saline', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 2, 'max_operator' => '<'], // Example: 1 => non_saline
                ['status' => 'very_slightly_saline', 'min_value' => 2, 'min_operator' => '>=', 'max_value' => 4, 'max_operator' => '<'], // Example: 3 => very_slightly_saline
                ['status' => 'slightly_saline', 'min_value' => 4, 'min_operator' => '>=', 'max_value' => 8, 'max_operator' => '<'], // Example: 6 => slightly_saline
                ['status' => 'moderately_saline', 'min_value' => 8, 'min_operator' => '>=', 'max_value' => 16, 'max_operator' => '<'], // Example: 12 => moderately_saline
                ['status' => 'strongly_saline', 'min_value' => 16, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null], // Example: 20 => strongly_saline
            ],
        ],
    ],
];
