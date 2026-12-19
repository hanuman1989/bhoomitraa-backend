<?php

return [
    'title' => 'मिट्टी जांच',
    'subtitle_for' => ':activity के लिए',

    'parameters' => [
        'soil_ph' => ['label' => 'मिट्टी का पीएच', 'short' => 'पीएच'],
        'electrical_conductivity' => ['label' => 'विद्युत चालकता', 'short' => 'विद्युत चालकता'],
        'organic_carbon' => ['label' => 'जैविक कार्बन', 'short' => 'जैविक कार्बन'],
        'nitrogen' => ['label' => 'नाइट्रोजन', 'short' => 'नाइट्रोजन'],
        'phosphorus' => ['label' => 'फास्फोरस', 'short' => 'फास्फोरस'],
        'potassium' => ['label' => 'पोटैशियम', 'short' => 'पोटैशियम'],
        'sulphur' => ['label' => 'गंधक', 'short' => 'गंधक'],
        'zinc' => ['label' => 'जस्ता', 'short' => 'जस्ता'],
        'iron' => ['label' => 'लोहा', 'short' => 'लोहा'],
        'copper' => ['label' => 'तांबा', 'short' => 'तांबा'],
        'manganese' => ['label' => 'मैंगनीज', 'short' => 'मैंगनीज'],
        'boron' => ['label' => 'बोरॉन', 'short' => 'बोरॉन'],
    ],

    'units' => [
        'unitless' => 'कोई इकाई नहीं', 'percent' => '%', 'ds_m' => 'dS/m', 'ms_cm' => 'mS/cm', 'us_cm' => 'µS/cm',
        'kg_ha' => 'kg/ha', 'mg_kg' => 'mg/kg', 'g_kg' => 'g/kg', 'ppm' => 'ppm', 'g_cm3' => 'g/cm³',
        'cmol_c_kg' => 'cmol(c)/kg', 'meq_100g' => 'meq/100 g',
    ],

    'basis' => [
        'p' => 'P (तत्व)', 'p2o5' => 'P₂O₅', 'k' => 'K (तत्व)', 'k2o' => 'K₂O',
        'available_n' => 'उपलब्ध N', 'available_p' => 'उपलब्ध P', 'available_k' => 'उपलब्ध K',
        'extractable_s' => 'निष्कर्षणीय S', 'extractable_zn' => 'निष्कर्षणीय Zn', 'extractable_fe' => 'निष्कर्षणीय Fe',
        'extractable_cu' => 'निष्कर्षणीय Cu', 'extractable_mn' => 'निष्कर्षणीय Mn', 'extractable_b' => 'निष्कर्षणीय B',
        'water_suspension' => 'पानी में', 'water_extract_25c' => '25 °C पर पानी का अर्क', 'water_extract' => 'पानी का अर्क',
        'organic_carbon' => 'जैविक कार्बन (जैविक पदार्थ नहीं)',
    ],

    'methods' => [
        'alkaline_permanganate' => 'क्षारीय परमैंगनेट',
        'olsen' => 'ओल्सेन (सोडियम बाइकार्बोनेट)',
        'bray_1' => 'ब्रे और कुर्ट्ज़ नंबर 1',
        'neutral_ammonium_acetate' => 'उदासीन अमोनियम एसीटेट',
        'dtpa' => 'DTPA',
        'hot_water' => 'गर्म पानी',
        'ph_water_1_2' => 'मिट्टी : पानी 1:2',
        'walkley_black' => 'वॉकली-ब्लैक (आर्द्र ऑक्सीकरण)',
        'cacl2_0_15_percent' => '0.15% कैल्शियम क्लोराइड (CaCl₂)',
        'ec_saturated_paste' => 'संतृप्त पेस्ट का अर्क (ECe)',
    ],

    'statuses' => [
        'low' => 'कम', 'medium' => 'मध्यम', 'high' => 'अधिक',
        'acute_deficient' => 'गंभीर कमी', 'deficient' => 'कमी', 'latent_deficient' => 'छिपी कमी',
        'marginally_sufficient' => 'सीमांत पर्याप्त', 'adequate' => 'पर्याप्त',
        'extremely_acidic' => 'अत्यधिक अम्लीय', 'strongly_acidic' => 'प्रबल अम्लीय', 'moderately_acidic' => 'मध्यम अम्लीय',
        'slightly_acidic' => 'हल्का अम्लीय', 'neutral' => 'उदासीन', 'moderately_alkaline' => 'मध्यम क्षारीय', 'strongly_alkaline' => 'प्रबल क्षारीय',
        'non_saline' => 'अलवणीय', 'very_slightly_saline' => 'बहुत हल्का लवणीय', 'slightly_saline' => 'हल्का लवणीय',
        'moderately_saline' => 'मध्यम लवणीय', 'strongly_saline' => 'प्रबल लवणीय',
    ],

    'sources' => [
        'current_crop' => 'वर्तमान फसल की मिट्टी जांच रिपोर्ट',
        'farm' => 'खेत की मिट्टी जांच रिपोर्ट',
        'previous_crop' => 'पिछली फसल की मिट्टी जांच रिपोर्ट',
    ],

    'areas' => [
        'farm' => 'पूरा खेत',
        'crop_area' => 'फसल क्षेत्र',
        'unknown' => 'नमूने का क्षेत्र पता नहीं',
    ],

    'applicability' => [
        'applicable' => 'यह रिपोर्ट इस फसल के खेत की है।',
        'area_unknown' => 'इस रिपोर्ट के नमूने का क्षेत्र पता नहीं है।',
        'different_area' => 'यह रिपोर्ट खेत के किसी दूसरे हिस्से की है।',
    ],

    'banners' => [
        'current_crop' => 'इस फसल की मिट्टी जांच रिपोर्ट सहेजी गई है।',
        'shared' => 'आपके खेत की मिट्टी जांच रिपोर्ट उपलब्ध है।',
    ],

    'saved_on' => ':date को सहेजी गई',
    'read_only' => 'यह फसल अब सक्रिय नहीं है। आप इसकी मिट्टी जांच रिपोर्ट देख सकते हैं, पर बदल नहीं सकते।',

    'messages' => [
        'retrieved' => 'मिट्टी जांच की जानकारी मिल गई।',
        'options_retrieved' => 'मिट्टी जांच के विकल्प मिल गए।',
        'created' => 'मिट्टी जांच रिपोर्ट सहेजी गई।',
        'results_saved' => 'जांच के परिणाम सहेजे गए।',
        'files_added' => 'रिपोर्ट की फाइलें जोड़ी गईं।',
        'history_retrieved' => 'मिट्टी जांच का इतिहास मिल गया।',
        'report_retrieved' => 'मिट्टी जांच रिपोर्ट मिल गई।',
        'extraction_read' => 'रिपोर्ट से मान पढ़ लिए गए हैं। सहेजने से पहले इन्हें जांच लें।',
        'extraction_already_read' => 'यह रिपोर्ट पहले ही पढ़ी जा चुकी है। सहेजने से पहले मान जांच लें।',
        'extraction_failed' => 'इस रिपोर्ट से मान नहीं पढ़े जा सके।',
    ],

    'conflicts' => [
        'read_only' => 'यह फसल अब सक्रिय नहीं है, इसलिए इसकी मिट्टी जांच रिपोर्ट नहीं बदली जा सकती।',
        'stale_revision' => 'यह रिपोर्ट बदल गई है। नई जानकारी देखने के लिए दोबारा लोड करें।',
        'idempotency' => 'यह अनुरोध पहले अलग जानकारी के साथ भेजा जा चुका है। दोबारा लोड करके फिर से कोशिश करें।',
        'extraction_busy' => 'यह रिपोर्ट अभी पढ़ी जा रही है। थोड़ी देर बाद फिर से कोशिश करें।',
        'stale_extraction' => 'ये मान रिपोर्ट के पुराने रूप से पढ़े गए थे। दोबारा लोड करके फिर से जांचें।',
    ],

    'validation' => [
        'required' => 'रिपोर्ट की फाइल या कम से कम एक जांच परिणाम जोड़ें।',
        'parameter_invalid' => 'सूची में से मिट्टी जांच का कोई पैरामीटर चुनें।',
        'value_required' => 'रिपोर्ट में लिखा मान भरें।',
        'value_invalid' => '7.4 या < 0.1 जैसी संख्या, या Trace या Not detected लिखें।',
        'value_decimals' => 'दशमलव के बाद अधिकतम :max अंक लिखें।',
        'value_range' => ':min से :max तक का मान लिखें।',
        'value_max' => 'मान :max अक्षरों से लंबा नहीं हो सकता।',
        'unit_invalid' => 'सूची में से कोई इकाई चुनें।',
        'basis_invalid' => 'सूची में से कोई आधार चुनें।',
        'method_max' => 'जांच विधि :max अक्षरों से लंबी नहीं हो सकती।',
        'test_date' => 'जांच की ऐसी तारीख लिखें जो भविष्य की न हो।',
        'sample_date' => 'नमूने की तारीख भविष्य की या जांच की तारीख के बाद की नहीं हो सकती।',
        'laboratory_max' => 'जांच केंद्र का नाम :max अक्षरों से लंबा नहीं हो सकता।',
        'notes_max' => 'टिप्पणी :max अक्षरों से लंबी नहीं हो सकती।',
        'files_required' => 'रिपोर्ट की कम से कम एक फाइल चुनें।',
        'file_invalid' => 'JPG, PNG या WebP फोटो, या PDF अपलोड करें।',
        'file_size' => 'हर फाइल :max MB से बड़ी नहीं हो सकती।',
        'file_limit' => 'एक रिपोर्ट में अधिकतम :max फाइलें हो सकती हैं।',
        'shared_confirmation' => 'यह रिपोर्ट आपके खेत की दूसरी फसलों के लिए भी दिखती है। बदलाव सहेजने के लिए पुष्टि करें।',
        'results_required' => 'कम से कम एक जांच परिणाम बदलें।',
        'expected_updated_at' => 'रिपोर्ट दोबारा लोड करके फिर से कोशिश करें।',
        'extraction_attempt_id' => 'रिपोर्ट दोबारा लोड करके फिर से कोशिश करें।',
        'filter' => 'सभी, खेत या फसल की रिपोर्ट चुनें।',
        'idempotency_key' => 'UUID वाला Idempotency-Key हेडर भेजें।',
    ],

    // अपलोड की गई रिपोर्ट से मान पढ़ना (SoilTestExtractor)।
    'extraction' => [
        'statuses' => [
            'not_requested' => 'नहीं पढ़ी गई',
            'review_required' => 'मान जांचें',
            'failed' => 'पढ़ी नहीं जा सकी',
            'completed' => 'मान पक्के किए गए',
        ],
        'reasons' => [
            'disabled' => 'रिपोर्ट पढ़ने की सुविधा अभी उपलब्ध नहीं है।',
            'no_file' => 'इस रिपोर्ट में पढ़ने के लिए कोई फ़ाइल नहीं है।',
            'too_many_files' => 'केवल एक फ़ोटो या एक PDF वाली रिपोर्ट पढ़ी जा सकती है।',
            'unsupported_file' => 'केवल JPG या PNG फ़ोटो या PDF पढ़ी जा सकती है।',
            'file_too_large' => 'फ़ाइल पढ़ने के लिए बहुत बड़ी है।',
            'too_many_pages' => 'केवल 2 पेज तक की PDF पढ़ी जा सकती है।',
            'image_too_small' => 'फ़ोटो पढ़ने के लिए बहुत छोटी है। रिपोर्ट की पास से और साफ़ फ़ोटो लें।',
            'already_read' => 'यह रिपोर्ट पहले ही पढ़ी जा चुकी है।',
            'retries_exhausted' => 'यह रिपोर्ट पढ़ी नहीं जा सकी। मान खुद भरें।',
        ],
        'errors' => [
            'ocr_unavailable' => 'इस फ़ाइल को पढ़ने की सुविधा अभी उपलब्ध नहीं है।',
            'unreadable' => 'इस फ़ाइल का लेख पढ़ा नहीं जा सका।',
            'no_values_found' => 'इस फ़ाइल में जांच के मान नहीं मिले।',
            'timeout' => 'इस फ़ाइल को पढ़ने में बहुत समय लगा।',
            'unsupported_file' => 'इस प्रकार की फ़ाइल पढ़ी नहीं जा सकती।',
            'low_quality' => 'फ़ोटो पर्याप्त साफ़ नहीं है। कृपया मान खुद भरें।',
        ],
        'warnings' => [
            'unit_unrecognized' => 'इकाई पढ़ी नहीं जा सकी। रिपोर्ट में दी गई इकाई चुनें।',
            'value_range' => 'रिपोर्ट में यहाँ एक सीमा दी गई है। मापा गया मान भरें।',
            'value_out_of_range' => 'यह मान बहुत अधिक लग रहा है। रिपोर्ट से मिलान करें।',
            'value_conflict' => 'रिपोर्ट में इस पैरामीटर के अलग-अलग मान हैं। सही मान भरें।',
            'files_changed' => 'रिपोर्ट की फ़ाइलें बदल गईं, इसलिए पहले पढ़े गए मान हटा दिए गए।',
        ],
        'failed_message' => 'हम मान नहीं पढ़ सके। रिपोर्ट से मान खुद भरें।',
    ],
];
