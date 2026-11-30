<?php

/*
 * Farmer Crop Timeline presentation settings.
 *
 * Icon values are identifiers exported by the frontend's src/icons (the same list as
 * ActivityCategory::SUPPORTED_ICONS). Tones are fixed UI colour keys: green, amber, blue, red, violet.
 */
return [
    // "Today" for due/late states and days-to/after-sowing. The application timezone stays UTC.
    'timezone' => env('CROP_TIMELINE_TIMEZONE', 'Asia/Kolkata'),

    'default_tone' => 'green',

    // Activity categories store an icon key but no colour, so the tone follows the icon.
    'icon_tones' => [
        'DropletsIcon' => 'blue', 'WaterIcon' => 'blue', 'WavesIcon' => 'blue', 'DrainageIcon' => 'blue',
        'CloudSunIcon' => 'blue', 'WeatherIcon' => 'blue', 'CalenderIcon' => 'blue', 'TimeIcon' => 'blue',
        'FlaskConicalIcon' => 'amber', 'FertilizerIcon' => 'amber', 'ShovelIcon' => 'amber', 'TractorIcon' => 'amber',
        'ScissorsIcon' => 'amber', 'HarvestingIcon' => 'amber', 'HarvestingSickleIcon' => 'amber', 'GroupIcon' => 'amber',
        'BugIcon' => 'red', 'ShieldCheckIcon' => 'red',
        'ChartNoAxesColumnIncreasingIcon' => 'violet', 'YieldAssessmentIcon' => 'violet', 'WarehouseIcon' => 'violet',
        'PostHarvestIcon' => 'violet', 'TruckIcon' => 'violet', 'ShoppingCartIcon' => 'violet', 'WalletIcon' => 'violet',
        'BotIcon' => 'violet', 'UserRoundCheckIcon' => 'violet', 'KnowledgeSourcesIcon' => 'violet',
    ],

    // Keys match config('crop_activity_templates.smart_actions'). Labels live in lang/*/crop_timeline.php.
    // `required` actions save a record and count toward an activity's "tools remaining";
    // the others only show information and are never counted.
    // `sort_order` is the order smart actions are listed in everywhere (farmer timeline and admin);
    // keep the numbers unique. See CropActivityTemplate::sortSmartActions().
    'smart_actions' => [
        'crop_details' => ['icon' => 'SproutIcon', 'tone' => 'green', 'required' => false, 'sort_order' => 1],
        'crop_planning' => ['icon' => 'CalenderIcon', 'tone' => 'green', 'required' => false, 'sort_order' => 2],
        'sowing_planting_method' => ['icon' => 'SeedIcon', 'tone' => 'green', 'required' => true, 'sort_order' => 3],
        'field_layout_spacing' => ['icon' => 'ListIcon', 'tone' => 'green', 'required' => true, 'sort_order' => 4],
        'soil_assessment' => ['icon' => 'ShovelIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 5],
        'soil_test' => ['icon' => 'FlaskConicalIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 6],
        'seed_calculator' => ['icon' => 'SeedIcon', 'tone' => 'amber', 'required' => false, 'sort_order' => 7],
        'seed_record' => ['icon' => 'SeedIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 8],
        'sowing_record' => ['icon' => 'ClipboardListIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 9],
        'choose_seed' => ['icon' => 'SeedIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 10],
        'fertilizer_recommendation' => ['icon' => 'FertilizerIcon', 'tone' => 'blue', 'required' => false, 'sort_order' => 11],
        'fertilizer_record' => ['icon' => 'FertilizerIcon', 'tone' => 'blue', 'required' => true, 'sort_order' => 12],
        'irrigation_recommendation' => ['icon' => 'DropletsIcon', 'tone' => 'blue', 'required' => false, 'sort_order' => 13],
        'irrigation_record' => ['icon' => 'WaterIcon', 'tone' => 'blue', 'required' => true, 'sort_order' => 14],
        'water_management' => ['icon' => 'WavesIcon', 'tone' => 'blue', 'required' => false, 'sort_order' => 15],
        'weather_forecast' => ['icon' => 'CloudSunIcon', 'tone' => 'blue', 'required' => false, 'sort_order' => 16],
        'weather_alerts' => ['icon' => 'WeatherIcon', 'tone' => 'blue', 'required' => false, 'sort_order' => 17],
        'crop_observation' => ['icon' => 'ScanEyeIcon', 'tone' => 'green', 'required' => true, 'sort_order' => 18],
        'growth_stage_tracking' => ['icon' => 'SproutIcon', 'tone' => 'green', 'required' => true, 'sort_order' => 19],
        'ai_crop_doctor' => ['icon' => 'BotIcon', 'tone' => 'violet', 'required' => false, 'sort_order' => 20],
        'ask_agricultural_expert' => ['icon' => 'UserRoundCheckIcon', 'tone' => 'violet', 'required' => false, 'sort_order' => 21],
        'pest_monitoring' => ['icon' => 'BugIcon', 'tone' => 'red', 'required' => true, 'sort_order' => 22],
        'disease_monitoring' => ['icon' => 'ShieldCheckIcon', 'tone' => 'red', 'required' => true, 'sort_order' => 23],
        'yield_estimation' => ['icon' => 'YieldAssessmentIcon', 'tone' => 'violet', 'required' => true, 'sort_order' => 24],
        'actual_yield_record' => ['icon' => 'ChartNoAxesColumnIncreasingIcon', 'tone' => 'violet', 'required' => true, 'sort_order' => 25],
        'harvest_record' => ['icon' => 'HarvestingSickleIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 26],
        'produce_quality' => ['icon' => 'ClipboardCheckIcon', 'tone' => 'violet', 'required' => true, 'sort_order' => 27],
        'storage_record' => ['icon' => 'WarehouseIcon', 'tone' => 'violet', 'required' => true, 'sort_order' => 28],
        'transport_record' => ['icon' => 'TruckIcon', 'tone' => 'violet', 'required' => true, 'sort_order' => 29],
        'market_prices' => ['icon' => 'ShoppingCartIcon', 'tone' => 'blue', 'required' => false, 'sort_order' => 30],
        'produce_sale' => ['icon' => 'WalletIcon', 'tone' => 'green', 'required' => true, 'sort_order' => 31],
        'income_estimation' => ['icon' => 'WalletIcon', 'tone' => 'green', 'required' => false, 'sort_order' => 32],
        'financial_summary' => ['icon' => 'WalletIcon', 'tone' => 'green', 'required' => false, 'sort_order' => 33],
        'expense_summary' => ['icon' => 'WalletIcon', 'tone' => 'green', 'required' => false, 'sort_order' => 34],
        'crop_profitability' => ['icon' => 'ChartNoAxesColumnIncreasingIcon', 'tone' => 'green', 'required' => false, 'sort_order' => 35],
        'machinery_usage' => ['icon' => 'TractorIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 36],
        'labour_assignment' => ['icon' => 'GroupIcon', 'tone' => 'amber', 'required' => true, 'sort_order' => 37],
        'crop_completion' => ['icon' => 'ClipboardCheckIcon', 'tone' => 'green', 'required' => true, 'sort_order' => 38],
        'knowledge_reference' => ['icon' => 'KnowledgeSourcesIcon', 'tone' => 'violet', 'required' => false, 'sort_order' => 39],
    ],
];
