<?php

return [
    'seed_sources' => ['catalogue', 'farm_saved', 'local', 'other', 'unknown'],
    'boundary_sources' => ['farm_boundary', 'manual', 'gps', 'manual_area'],
    'soil_assessment' => [
        'fertile_capacity' => ['very_good', 'good', 'average', 'poor', 'unknown'],
        'soil_moisture' => ['dry', 'normal', 'wet', 'unknown'],
        'drainage_condition' => ['good', 'average', 'poor', 'unknown'],
        'water_availability' => ['sufficient', 'moderate', 'limited', 'unknown'],
    ],
    // Where old Add Crop drafts kept a soil report file. Soil Test reports use config/soil_test.php.
    'soil_reports_disk' => 'private',
    'quantity_units' => [
        'g' => ['dimension' => 'mass', 'factor' => '0.001'], 'kg' => ['dimension' => 'mass', 'factor' => '1'],
        'quintal' => ['dimension' => 'mass', 'factor' => '100'],
        'ml' => ['dimension' => 'volume', 'factor' => '0.001'], 'l' => ['dimension' => 'volume', 'factor' => '1'],
        'piece' => ['dimension' => 'piece', 'factor' => '1'], 'plant' => ['dimension' => 'plant', 'factor' => '1'],
    ],
];
