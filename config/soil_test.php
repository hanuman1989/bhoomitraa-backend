<?php

/*
 * The Soil Test registry: the lab parameters, test methods, classification statuses, units and file limits.
 * It also holds the fertilizer nutrient vocabulary (`fertilizers`), shared by soil test standards,
 * fertilizer composition and fertilizer recommendations.
 *
 * `parameters` lists the 12 supported lab parameters in display order. Labels live in
 * lang/{en,hi}/soil_test.php. `group` is `primary` (shown first) or `more` (behind "More
 * parameters"). `units` are the allowed unit codes; pH is unitless and has no choice. The first unit
 * is the fallback default; when an approved state standard or any All India standard exists, its unit
 * is the default (see SoilTestParameters::definitions()). `lab_bases` lists the chemical forms
 * a lab may state on a report (P or P₂O₅, K or K₂O). The card shows an icon (`icon`, a frontend icon
 * key) or a letter badge (`symbol`).
 * `standard_bases` lists the reporting bases a classification standard may use (e.g. available N).
 * A farmer may also choose one of them, so a report that states it can be compared; together with
 * `lab_bases` they are the parameter's basis options. Choosing a basis never converts a value: P is
 * not P₂O₅, K is not K₂O and total is not available.
 *
 * A soil test standard (the soil_test_standards table, managed in the admin) uses this registry:
 * its unit is one of `units`, its basis one of `standard_bases`, its method one of `methods`, its
 * range statuses come from `statuses`. `nutrient_code` is the fertilizer nutrient the parameter
 * usually measures, for the standards admin only: the suggested link, the mismatch warning, and no
 * link at all for a soil property (null: pH, EC, OC). The real link is in
 * `soil_test_standard_nutrients`.
 * Report capture stores what the report says; it never classifies.
 */
$nutrientStatuses = ['low', 'medium', 'high'];
$icarStatuses = ['acute_deficient', 'deficient', 'latent_deficient', 'marginally_sufficient', 'adequate', 'high'];

return [
    'parameters' => [
        'soil_ph' => ['group' => 'primary', 'icon' => 'FlaskConicalIcon', 'units' => ['unitless'], 'max' => 14, 'standard_bases' => ['water_suspension'],
            'methods' => ['ph_water_1_2'], 'nutrient_code' => null,
            'statuses' => ['extremely_acidic', 'strongly_acidic', 'moderately_acidic', 'slightly_acidic', 'neutral', 'moderately_alkaline', 'strongly_alkaline']],
        'electrical_conductivity' => ['group' => 'primary', 'icon' => 'DropletsIcon', 'units' => ['ds_m', 'ms_cm', 'us_cm'], 'standard_bases' => ['water_extract_25c', 'water_extract'],
            'methods' => ['ec_saturated_paste'], 'nutrient_code' => null,
            'statuses' => ['non_saline', 'very_slightly_saline', 'slightly_saline', 'moderately_saline', 'strongly_saline']],
        'organic_carbon' => ['group' => 'primary', 'icon' => 'SproutIcon', 'units' => ['percent', 'g_kg'], 'standard_bases' => ['organic_carbon'],
            'methods' => ['walkley_black'], 'statuses' => $nutrientStatuses, 'nutrient_code' => null],
        'nitrogen' => ['group' => 'primary', 'symbol' => 'N', 'units' => ['kg_ha', 'mg_kg', 'ppm'], 'standard_bases' => ['available_n'],
            'methods' => ['alkaline_permanganate'], 'statuses' => $nutrientStatuses, 'nutrient_code' => 'N'],
        'phosphorus' => ['group' => 'primary', 'symbol' => 'P', 'units' => ['kg_ha', 'mg_kg', 'ppm'], 'lab_bases' => ['p', 'p2o5'], 'standard_bases' => ['available_p'],
            'methods' => ['olsen', 'bray_1'], 'statuses' => $nutrientStatuses, 'nutrient_code' => 'P2O5'],
        'potassium' => ['group' => 'primary', 'symbol' => 'K', 'units' => ['kg_ha', 'mg_kg', 'ppm'], 'lab_bases' => ['k', 'k2o'], 'standard_bases' => ['available_k'],
            'methods' => ['neutral_ammonium_acetate'], 'statuses' => $nutrientStatuses, 'nutrient_code' => 'K2O'],
        'sulphur' => ['group' => 'more', 'symbol' => 'S', 'units' => ['ppm', 'mg_kg', 'kg_ha'], 'standard_bases' => ['extractable_s'],
            'methods' => ['cacl2_0_15_percent'], 'statuses' => $icarStatuses, 'nutrient_code' => 'S'],
        'zinc' => ['group' => 'more', 'symbol' => 'Zn', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_zn'],
            'methods' => ['dtpa'], 'statuses' => $icarStatuses, 'nutrient_code' => 'Zn'],
        'iron' => ['group' => 'more', 'symbol' => 'Fe', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_fe'],
            'methods' => ['dtpa'], 'statuses' => $icarStatuses, 'nutrient_code' => 'Fe'],
        'copper' => ['group' => 'more', 'symbol' => 'Cu', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_cu'],
            'methods' => ['dtpa'], 'statuses' => $icarStatuses, 'nutrient_code' => 'Cu'],
        'manganese' => ['group' => 'more', 'symbol' => 'Mn', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_mn'],
            'methods' => ['dtpa'], 'statuses' => $icarStatuses, 'nutrient_code' => 'Mn'],
        'boron' => ['group' => 'more', 'symbol' => 'B', 'units' => ['ppm', 'mg_kg'], 'standard_bases' => ['extractable_b'],
            'methods' => ['hot_water'], 'statuses' => $icarStatuses, 'nutrient_code' => 'B'],
    ],

    /*
     * Test methods a standard may name. Labels live in lang/{en,hi}/soil_test.php (`methods`).
     * Aliases are other names for the same method, kept for matching lab reports; nothing reads them
     * yet. Never add a different method as an alias.
     */
    'methods' => [
        // Methods Manual 2011, printed pp. 89-90: available N by the alkaline permanganate method (Subbiah and Asija).
        'alkaline_permanganate' => ['aliases' => ['Alkaline permanganate', 'Alkaline permanganate method',
            'Alkaline KMnO4', 'Alkaline KMnO4 method', 'Subbiah and Asija', 'Subbiah & Asija']],
        'olsen' => ['aliases' => ['Olsen method', 'Olsen sodium bicarbonate method']],
        'bray_1' => ['aliases' => ['Bray P1', 'Bray No. 1', 'Bray and Kurtz method', 'Bray method']],
        // Methods Manual 2011, printed pp. 99-100: available K by neutral normal (1 M, pH 7) ammonium acetate extraction.
        'neutral_ammonium_acetate' => ['aliases' => ['Neutral ammonium acetate', 'Neutral normal ammonium acetate',
            'Neutral 1N ammonium acetate', 'Neutral 1 M ammonium acetate', 'Neutral N NH4OAc', 'Neutral 1N NH4OAc']],
        'walkley_black' => ['aliases' => ['Walkley-Black method', 'Walkley and Black method']],
        'cacl2_0_15_percent' => ['aliases' => ['0.15% CaCl2 extraction']],
        'dtpa' => ['aliases' => ['DTPA extraction']],
        'hot_water' => ['aliases' => ['Hot water extraction']],
        'ph_water_1_2' => ['aliases' => ['pH in water (1:2 soil:water)']],
        'ec_saturated_paste' => ['aliases' => ['Saturated paste extract EC', 'ECe']],
    ],

    /*
     * Every status a standard's range may use: the light the farmer sees (a range may override it)
     * and the display order. Names live in lang/{en,hi}/soil_test.php (`statuses`). pH and EC lights
     * show how far a value is from the healthy middle (neutral, non-saline).
     */
    'statuses' => [
        'low' => ['light' => 'red', 'order' => 1],
        'medium' => ['light' => 'amber', 'order' => 2],
        'high' => ['light' => 'green', 'order' => 3],
        'acute_deficient' => ['light' => 'red', 'order' => 10],
        'deficient' => ['light' => 'red', 'order' => 11],
        'latent_deficient' => ['light' => 'amber', 'order' => 12],
        'marginally_sufficient' => ['light' => 'amber', 'order' => 13],
        'adequate' => ['light' => 'green', 'order' => 14],
        'extremely_acidic' => ['light' => 'red', 'order' => 20],
        'strongly_acidic' => ['light' => 'red', 'order' => 21],
        'moderately_acidic' => ['light' => 'amber', 'order' => 22],
        'slightly_acidic' => ['light' => 'green', 'order' => 23],
        'neutral' => ['light' => 'green', 'order' => 24],
        'moderately_alkaline' => ['light' => 'amber', 'order' => 25],
        'strongly_alkaline' => ['light' => 'red', 'order' => 26],
        'non_saline' => ['light' => 'green', 'order' => 30],
        'very_slightly_saline' => ['light' => 'green', 'order' => 31],
        'slightly_saline' => ['light' => 'amber', 'order' => 32],
        'moderately_saline' => ['light' => 'red', 'order' => 33],
        'strongly_saline' => ['light' => 'red', 'order' => 34],
    ],

    // The lights a status or a range may show.
    'lights' => ['red', 'amber', 'green', 'grey'],

    /*
     * Fertilizer nutrients with their group, in display order. Codes are stored in the database:
     * never rename or remove one. Labels live in lang/{en,hi}/fertilizers.php.
     */
    'fertilizers' => [
        'nutrients' => [
            'N' => 'primary', 'P2O5' => 'primary', 'K2O' => 'primary', 'S' => 'secondary',
            'Zn' => 'micronutrient', 'Fe' => 'micronutrient', 'Mn' => 'micronutrient', 'Cu' => 'micronutrient',
            'B' => 'micronutrient', 'Mo' => 'micronutrient', 'Cl' => 'micronutrient', 'Ni' => 'micronutrient',
            'Ca' => 'secondary', 'Mg' => 'secondary', 'OC' => 'organic',
        ],
        'groups' => ['primary', 'secondary', 'micronutrient', 'organic'],
        // Allowed in a product's composition, but not a dose (not in standards or recommendations).
        'non_dose' => ['OC'],
        'content_units' => ['percent_ww', 'percent_wv', 'g_per_l'],
        // A recommended quantity is per area (kg per ha). Labels live in lang/{en,hi}/fertilizer_recommendations.php.
        'recommendation_units' => ['kg'],
        'recommendation_area_units' => ['ha'],
    ],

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

    /*
     * The farmer Soil Report (SoilReportBuilder), built live on every read and never saved.
     *
     * `unit_equivalents`: a reported unit that is the same unit as a standard's (1 ppm = 1 mg/kg). It
     * is a name, never a conversion; any other unit difference makes the value not comparable.
     * `comparable_bases`: per standard basis, the lab bases that state the same form (P is available
     * P; P₂O₅ is not). A result without a basis is compared.
     * `rounding`: decimals of a nutrient quantity (kg/ha) and of a product quantity (kg).
     * `max_products`: products listed per nutrient, highest content first.
     * `material_treatment_types`: treatments that apply a material, so their amount is asked of an
     * expert (no treatment stores a verified amount). A treatment with linked fertilizers is one too.
     */
    'report' => [
        'unit_equivalents' => ['ppm' => 'mg_kg'],
        'comparable_bases' => ['available_p' => ['p'], 'available_k' => ['k']],
        'rounding' => ['nutrient' => 1, 'product' => 0],
        'max_products' => 3,
        'material_treatment_types' => ['organic', 'biological', 'nutrient', 'soil_amendment', 'chemical', 'remediation'],
    ],

    /*
     * Reading values from an uploaded report (SoilTestExtractor): Tesseract only, offline, through
     * mayaram/laravel-ocr. It only proposes candidates; the farmer checks them in the results form.
     * Turn it on once Tesseract and its Hindi data (`hin`) are installed. A scanned PDF also needs
     * Imagick with Ghostscript, and the package reads only its first page.
     *
     * `request_time_limit` (seconds) bounds the read request; the package does not apply its own
     * Tesseract timeout. `max_retries` is the number of extra reads after a failed one.
     *
     * `parameters`: the printed names of each parameter (Hindi and English), matched as whole words,
     * case-insensitive. `symbols` (N, P, K…) match only in brackets "(N)" or at the start of a row
     * before its value, as a lone letter is too common. `bases`: printed text that states a
     * reporting basis; it is kept only when the parameter allows that basis. `units`: printed text
     * for each unit code; a unit is kept only when the parameter allows it.
     * `not_reported` marks a value the lab did not give. Text from a `section_end` marker on (the
     * recommendation area) and lines with a `skip_line` marker (fertilizer products, personal data)
     * are never read. A `range_marker` starts the reference range, which is not a value.
     */
    'extraction' => [
        'enabled' => (bool) env('SOIL_TEST_OCR_ENABLED', false),
        'language' => env('TESSERACT_LANGUAGE', 'hin+eng'),
        'max_files' => 1,
        'max_pages' => 2,
        'max_kb' => 10240,
        'mime_types' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
        'max_retries' => 2,
        // A photo with fewer pixels (width × height) is not read: its text is too small for Tesseract.
        'min_pixels' => 3000000,
        // Photos are converted to grayscale and enlarged by this factor (up to max_width pixels) before reading.
        'upscale' => 2.5,
        'max_width' => 4000,
        // Tesseract page segmentation mode: 6 reads the page as one block of text.
        'psm' => 6,
        // A read where more than this share of the candidates have no recognized unit fails as low_quality.
        'max_unitless_share' => 0.5,
        'request_time_limit' => (int) env('SOIL_TEST_OCR_REQUEST_TIME_LIMIT', 90),
        'lock_seconds' => 120,
        // A report whose first reading shows it is not a clear soil test report is deleted only when
        // it was saved this recently (a fresh upload); older file-only reports are kept.
        'discard_within_minutes' => 30,

        'parameters' => [
            'soil_ph' => ['aliases' => ['Soil pH', 'pH', 'पीएच', 'पी.एच.', 'पी एच', 'मृदा अभिक्रिया']],
            'electrical_conductivity' => ['aliases' => ['Electrical Conductivity', 'EC', 'E.C.', 'विद्युत चालकता', 'ई.सी.', 'ईसी']],
            'organic_carbon' => ['aliases' => ['Organic Carbon', 'OC', 'O.C.', 'जैविक कार्बन', 'कार्बनिक कार्बन']],
            'nitrogen' => ['aliases' => ['Available Nitrogen', 'Nitrogen', 'उपलब्ध नाइट्रोजन', 'नाइट्रोजन', 'नत्रजन'], 'symbols' => ['N']],
            'phosphorus' => ['aliases' => ['Available Phosphorus', 'Phosphorus', 'P2O5', 'उपलब्ध फास्फोरस', 'उपलब्ध फॉस्फोरस', 'फास्फोरस', 'फॉस्फोरस'],
                'symbols' => ['P']],
            'potassium' => ['aliases' => ['Available Potassium', 'Potassium', 'Potash', 'K2O', 'उपलब्ध पोटाश', 'उपलब्ध पोटैशियम', 'पोटाश', 'पोटैशियम', 'पोटेशियम'],
                'symbols' => ['K']],
            'sulphur' => ['aliases' => ['Available Sulphur', 'Sulphur', 'Sulfur', 'गंधक', 'सल्फर'], 'symbols' => ['S']],
            'zinc' => ['aliases' => ['Zinc', 'Zn', 'जस्ता', 'जिंक']],
            'iron' => ['aliases' => ['Iron', 'Fe', 'लोहा', 'आयरन']],
            'copper' => ['aliases' => ['Copper', 'Cu', 'तांबा', 'ताँबा', 'कॉपर']],
            'manganese' => ['aliases' => ['Manganese', 'Mn', 'मैंगनीज', 'मैंगनीज़']],
            'boron' => ['aliases' => ['Boron', 'बोरॉन', 'बोरोन'], 'symbols' => ['B']],
        ],

        'bases' => [
            'p2o5' => ['P2O5'],
            'k2o' => ['K2O'],
        ],

        'units' => [
            'kg_ha' => ['kg/ha', 'kg / ha', 'kg/hectare', 'किग्रा/हेक्टेयर', 'कि.ग्रा./हेक्टेयर', 'किग्रा/हे', 'कि.ग्रा./हे.', 'किलो/हेक्टेयर'],
            'mg_kg' => ['mg/kg', 'मिग्रा/किग्रा', 'मि.ग्रा./कि.ग्रा.'],
            'g_kg' => ['g/kg', 'ग्रा/किग्रा'],
            'ppm' => ['ppm', 'पीपीएम'],
            'percent' => ['%', 'percent', 'प्रतिशत'],
            'ds_m' => ['dS/m', 'ds/m', 'डेसी सीमेंस/मीटर', 'डेसीसीमेंस/मी'],
            'ms_cm' => ['mS/cm', 'mmhos/cm', 'mmho/cm'],
            'us_cm' => ['µS/cm', 'μS/cm', 'uS/cm'],
        ],

        'not_reported' => ['उपलब्ध नहीं है', 'उपलब्ध नहीं', 'N/A', 'NA', 'Not Available', 'Not Tested', '-', '–', '—'],
        'range_markers' => ['श्रेणी', 'सामान्य', 'Normal', 'Range', 'Optimum'],
        'section_end' => ['संस्तुति', 'सिफारिश', 'अनुशंसा', 'Recommendation', 'Recommendations'],
        'skip_line' => ['उर्वरक', 'Fertilizer', 'Fertiliser', 'DAP', 'Urea', 'यूरिया', 'MOP', 'SSP', 'FYM', 'Gypsum', 'जिप्सम', 'गोबर',
            'किसान', 'कृषक', 'Farmer', 'पिता', 'Father', 'मोबाइल', 'Mobile', 'Phone', 'फोन', 'पता', 'Address', 'आधार', 'Aadhaar', 'Aadhar',
            'खसरा', 'Khasra', 'Survey', 'सर्वे', 'GPS', 'अक्षांश', 'देशांतर', 'Latitude', 'Longitude', 'ग्राम', 'Village', 'तहसील', 'Tehsil'],

        // Report details, read as printed. A date in the future is dropped.
        'metadata' => [
            'test_date' => ['परीक्षण की तिथि', 'परीक्षण तिथि', 'परीक्षण दिनांक', 'जांच की तिथि', 'जाँच की तिथि', 'विश्लेषण की तिथि',
                'Date of Testing', 'Date of Analysis', 'Testing Date', 'Test Date', 'Analysis Date'],
            'laboratory_name' => ['प्रयोगशाला का नाम', 'प्रयोगशाला', 'Laboratory Name', 'Name of Laboratory', 'Laboratory', 'Lab Name'],
            'report_number' => ['मृदा स्वास्थ्य कार्ड संख्या', 'कार्ड संख्या', 'रिपोर्ट संख्या', 'रिपोर्ट नं', 'Soil Health Card No', 'Card No',
                'Report Number', 'Report No'],
        ],
        'months' => [
            'जनवरी' => 1, 'फरवरी' => 2, 'मार्च' => 3, 'अप्रैल' => 4, 'मई' => 5, 'जून' => 6, 'जुलाई' => 7, 'अगस्त' => 8,
            'सितंबर' => 9, 'सितम्बर' => 9, 'अक्टूबर' => 10, 'नवंबर' => 11, 'नवम्बर' => 11, 'दिसंबर' => 12, 'दिसम्बर' => 12,
        ],
    ],
];
