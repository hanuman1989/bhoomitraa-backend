<?php

return [
    'title' => 'मिट्टी का आकलन',
    'subtitle_for' => ':activity के लिए',
    'step_progress' => 'चरण :step / :total',
    'not_answered' => 'उत्तर नहीं दिया',

    'steps' => [
        'soil_texture' => 'मिट्टी का प्रकार',
        'soil_color' => 'मिट्टी का रंग',
        'water_behavior' => 'मिट्टी में पानी का व्यवहार',
        'crop_performance' => 'फसल की बढ़वार',
        'soil_moisture' => 'मिट्टी की नमी',
        'soil_problems' => 'मिट्टी की समस्याएँ',
        'review' => 'समीक्षा करें और सहेजें',
    ],

    'questions' => [
        'soil_texture' => 'आपके खेत की मिट्टी कैसी है?',
        'soil_color' => 'मिट्टी का रंग कैसा है?',
        'water_behavior' => 'पानी देने के बाद क्या होता है?',
        'crop_performance' => 'सामान्यतः फसल कैसी होती है?',
        'soil_moisture' => 'अभी मिट्टी में कितनी नमी है?',
        'soil_problems' => 'मिट्टी में क्या समस्या दिखाई देती है?',
    ],

    'confirmations' => [
        'soil_moisture' => 'क्या अभी भी मिट्टी में इतनी ही नमी है?',
        'soil_problems' => 'क्या ये समस्याएं अभी भी आपके खेत में हैं?',
    ],

    // Offered options in config order. "Retired" codes are no longer offered (see config/soil_assessment.php);
    // their labels stay so saved assessments still show their answers.
    'options' => [
        'soil_texture' => [
            'loamy' => 'दोमट मिट्टी', 'silt' => 'गादयुक्त मिट्टी', 'silty_clay_loam' => 'गादयुक्त चिकनी दोमट मिट्टी',
            'silty_clay' => 'गादयुक्त चिकनी मिट्टी', 'loamy_sand' => 'दोमट रेत', 'clay_loam' => 'चिकनी दोमट मिट्टी',
            'clayey' => 'चिकनी मिट्टी', 'sandy_loam' => 'बलुई दोमट मिट्टी', 'sandy_clay' => 'बलुई चिकनी मिट्टी',
            'sandy_clay_loam' => 'बलुई चिकनी दोमट मिट्टी', 'silt_loam' => 'गादयुक्त दोमट मिट्टी', 'sandy' => 'रेतीली मिट्टी',
            'other' => 'अन्य', 'unknown' => 'पता नहीं',
        ],
        'soil_color' => [
            'black' => 'काली मिट्टी', 'dark_brown' => 'गहरी भूरी मिट्टी', 'brown' => 'भूरी मिट्टी', 'light_brown' => 'हल्की भूरी मिट्टी',
            'reddish_brown' => 'लाल-भूरी मिट्टी', 'red' => 'लाल मिट्टी', 'yellowish_brown' => 'पीली-भूरी मिट्टी', 'yellow' => 'पीली मिट्टी',
            'gray' => 'धूसर मिट्टी', 'whitish' => 'सफेद रंग की मिट्टी', 'other' => 'अन्य', 'unknown' => 'पता नहीं',
            // Retired
            'white_gray' => 'सफेद / धूसर',
        ],
        'water_behavior' => [
            'dries_very_fast' => 'मिट्टी बहुत जल्दी सूख जाती है', 'dries_quickly' => 'मिट्टी जल्दी सूख जाती है',
            'normal_retention' => 'मिट्टी सामान्य समय तक नमी रखती है', 'retains_moisture' => 'मिट्टी लंबे समय तक नमी रखती है',
            'surface_runoff' => 'पानी सतह पर बह जाता है', 'water_accumulates' => 'खेत में पानी जमा रहता है', 'unknown' => 'जानकारी नहीं',
        ],
        'crop_performance' => [
            'very_good' => 'बहुत अच्छी', 'good' => 'अच्छी', 'average' => 'सामान्य', 'slow_growth' => 'धीमी बढ़वार', 'poor' => 'खराब',
            'uneven_growth' => 'असमान बढ़वार', 'unknown' => 'जानकारी नहीं',
            // Retired
            'first_crop' => 'पहली बार खेती',
        ],
        'soil_moisture' => [
            'very_dry' => 'बहुत सूखी मिट्टी', 'dry' => 'सूखी मिट्टी', 'slightly_moist' => 'हल्की नम मिट्टी', 'moist' => 'सामान्य नम मिट्टी',
            'highly_moist' => 'अधिक नम मिट्टी', 'wet' => 'गीली मिट्टी', 'waterlogged' => 'जलभराव वाली मिट्टी', 'unknown' => 'जानकारी नहीं',
        ],
        'soil_problems' => [
            'soil_compaction' => 'कठोर मिट्टी', 'surface_white_crust' => 'मिट्टी पर सफेद परत', 'waterlogging' => 'जलभराव',
            'soil_erosion' => 'मिट्टी का कटाव', 'stony_soil' => 'अधिक कंकड़-पत्थर', 'surface_crusting' => 'सतह पर कठोर परत',
            'deep_cracks' => 'मिट्टी में गहरी दरारें', 'excessive_stickiness' => 'अत्यधिक चिपचिपी मिट्टी',
            'hard_clods' => 'मिट्टी के बड़े कठोर ढेले', 'shallow_soil' => 'मिट्टी की कम गहराई', 'subsoil_hardpan' => 'मिट्टी के नीचे कठोर परत',
            'excessive_dust' => 'मिट्टी से अधिक धूल उड़ना', 'soil_debris' => 'मिट्टी में कचरा या प्लास्टिक',
            'other' => 'अन्य', 'no_problem' => 'कोई समस्या नहीं', 'unknown' => 'जानकारी नहीं',
        ],
    ],

    'step_states' => [
        'not_visited' => 'उत्तर नहीं दिया',
        'answered' => 'उत्तर दिया',
        'skipped' => 'छोड़ा गया',
    ],

    'sources' => [
        'farm' => 'खेत का आकलन',
        'crop' => ':crop फसल का आकलन',
        'crop_removed' => 'फसल का आकलन',
    ],

    'areas' => [
        'farm' => 'पूरा खेत',
        'crop_area' => 'फसल क्षेत्र',
        'previous_crop_area' => 'पिछली फसल का क्षेत्र',
    ],

    'applicability' => [
        'applicable' => 'यही क्षेत्र',
        'different_area' => 'अलग क्षेत्र',
        'uncertain_area' => 'क्षेत्र की पुष्टि नहीं',
    ],

    'dates' => [
        'assessed_on' => ':date को आकलन किया',
        'started_on' => ':date को शुरू किया',
        'saved_on' => ':date को सहेजा',
    ],

    'read_only' => 'यह फसल अब सक्रिय नहीं है। आप इसका मिट्टी आकलन देख सकते हैं, पर बदल नहीं सकते।',
    'read_only_farm' => 'यह खेत निष्क्रिय है। आप इसका मिट्टी आकलन देख सकते हैं, पर बदल नहीं सकते।',
    'context_changed' => 'यह आकलन शुरू होने के बाद फसल का क्षेत्र बदल गया है। इसे हटाकर नया आकलन शुरू करें।',

    'messages' => [
        'retrieved' => 'मिट्टी का आकलन प्राप्त हुआ।',
        'draft_started' => 'मिट्टी का आकलन शुरू हुआ।',
        'draft_resumed' => 'मिट्टी का आकलन फिर से शुरू हुआ।',
        'step_saved' => 'उत्तर सहेजा गया।',
        'progress_saved' => 'प्रगति सहेजी गई।',
        'photo_added' => 'फोटो जोड़ी गई।',
        'photo_removed' => 'फोटो हटाई गई।',
        'finalized' => 'मिट्टी का आकलन सहेजा गया।',
        'discarded' => 'मिट्टी का आकलन हटाया गया।',
        'history_retrieved' => 'मिट्टी आकलन का इतिहास प्राप्त हुआ।',
        'assessment_retrieved' => 'मिट्टी का आकलन प्राप्त हुआ।',
    ],

    'conflicts' => [
        'read_only' => 'यह फसल अब सक्रिय नहीं है, इसलिए इसका मिट्टी आकलन नहीं बदला जा सकता।',
        'read_only_farm' => 'यह खेत निष्क्रिय है, इसलिए इसका मिट्टी आकलन नहीं बदला जा सकता।',
        'stale_revision' => 'यह आकलन किसी दूसरी विंडो में बदला गया है। जारी रखने के लिए फिर से लोड करें।',
        'context_changed' => 'यह आकलन शुरू होने के बाद फसल का क्षेत्र बदल गया है। जारी रखने के लिए फिर से लोड करें।',
        'draft_closed' => 'यह आकलन अब खुला नहीं है। जारी रखने के लिए फिर से लोड करें।',
    ],

    'validation' => [
        'revision' => 'आकलन फिर से लोड करें और दोबारा प्रयास करें।',
        'status' => 'चुनें कि इस प्रश्न का उत्तर देना है या इसे छोड़ना है।',
        'answer_required' => 'कोई उत्तर चुनें या इस प्रश्न को छोड़ें।',
        'answer_invalid' => 'सूची में से कोई विकल्प चुनें।',
        'answer_skipped' => 'छोड़े गए प्रश्न का उत्तर नहीं हो सकता।',
        'answer_duplicate' => 'हर समस्या केवल एक बार चुनें।',
        'problems_exclusive' => '":option" को अन्य समस्याओं के साथ नहीं चुना जा सकता।',
        'reuse_skipped' => 'छोड़े गए प्रश्न में पिछला उत्तर दोबारा उपयोग नहीं किया जा सकता।',
        'reuse_unavailable' => 'इस प्रश्न के लिए दोबारा उपयोग करने लायक कोई पिछला उत्तर नहीं है।',
        'reuse_mismatch' => 'पिछला उत्तर दोबारा उपयोग करने के लिए उत्तर उसी के समान होना चाहिए।',
        'confirmation_required' => 'पिछला उत्तर दोबारा उपयोग करने के लिए पुष्टि करें कि स्थिति अभी भी वैसी ही है।',
        'confirmation_not_allowed' => 'यह प्रश्न पुष्टि नहीं मांगता।',
        'step_invalid' => '1 से 7 तक कोई चरण चुनें।',
        'steps_incomplete' => 'समीक्षा से पहले हर प्रश्न का उत्तर दें या उसे छोड़ें।',
        'empty' => 'सहेजने से पहले कम से कम एक प्रश्न का उत्तर दें, या कोई नोट या फोटो जोड़ें।',
        'notes_max' => 'नोट :max अक्षरों से लंबा नहीं हो सकता।',
        'question_invalid' => 'मिट्टी आकलन का कोई प्रश्न चुनें।',
        'photo_required' => 'अपलोड करने के लिए कोई फोटो चुनें।',
        'photo_invalid' => 'JPG, PNG या WebP फोटो अपलोड करें।',
        'photo_size' => 'हर फोटो :max KB से बड़ी नहीं हो सकती।',
        'photo_limit' => 'आप अधिकतम :max फोटो जोड़ सकते हैं।',
    ],
];
