<?php

return [
    'materials' => ['seed' => 'बीज', 'seedling' => 'पौध', 'sapling' => 'पौधा', 'grafted_sapling' => 'कलमी पौधा',
        'tissue_culture_plant' => 'टिशू कल्चर पौधा', 'cutting' => 'कटिंग', 'rooted_cutting' => 'जड़युक्त कटिंग',
        'sucker' => 'सकर', 'runner' => 'रनर', 'slip' => 'स्लिप', 'vine_cutting' => 'बेल कटिंग',
        'tuber' => 'कंद', 'bulb' => 'बल्ब (गांठ)', 'corm' => 'घनकंद', 'clove' => 'कली', 'rhizome' => 'प्रकंद', 'sett' => 'सेट (टुकड़ा)', 'spawn' => 'स्पॉन'],
    'treatments' => ['untreated' => 'अनुपचारित', 'treated' => 'उपचारित', 'unknown' => 'पता नहीं'],
    'units' => ['g' => 'ग्राम', 'kg' => 'किलोग्राम', 'quintal' => 'क्विंटल', 'count' => 'संख्या'],
    'viability' => ['germination' => 'अंकुरण %', 'sprouting' => 'अंकुर फूटने का %', 'survival' => 'जीवित रहने का %'],
    'validation' => ['unit' => 'इकाई रोपण सामग्री की मात्रा के आधार से मेल खानी चाहिए।',
        'weight' => '1000 इकाई का वजन केवल वजन से मापी जाने वाली सामग्री के लिए मान्य है।',
        'variety' => 'चुनी गई फसल की किस्म चुनें।',
        'name' => 'हर नए अनुवाद के लिए नाम आवश्यक है।'],
    'calculator_issues' => ['inactive' => 'बीज निष्क्रिय है', 'crop_unpublished' => 'फसल, फसल श्रेणी या किस्म निष्क्रिय है',
        'weight_missing' => '1000 इकाई का वजन नहीं भरा है', 'viability_missing' => 'अंकुरण / अंकुर फूटने का % नहीं भरा है'],
];
