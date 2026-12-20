<?php

return [
    'materials' => ['seed' => 'Seed', 'seedling' => 'Seedling', 'sapling' => 'Sapling', 'grafted_sapling' => 'Grafted sapling',
        'tissue_culture_plant' => 'Tissue culture plant', 'cutting' => 'Cutting', 'rooted_cutting' => 'Rooted cutting',
        'sucker' => 'Sucker', 'runner' => 'Runner', 'slip' => 'Slip', 'vine_cutting' => 'Vine cutting',
        'tuber' => 'Tuber', 'bulb' => 'Bulb', 'corm' => 'Corm', 'clove' => 'Clove', 'rhizome' => 'Rhizome', 'sett' => 'Sett', 'spawn' => 'Spawn'],
    'treatments' => ['untreated' => 'Untreated', 'treated' => 'Treated', 'unknown' => 'Unknown'],
    'units' => ['g' => 'Gram', 'kg' => 'Kilogram', 'quintal' => 'Quintal', 'count' => 'Number'],
    'viability' => ['germination' => 'Germination %', 'sprouting' => 'Sprouting %', 'survival' => 'Survival %'],
    'validation' => ['unit' => 'The unit must match the planting material quantity basis.',
        'weight' => '1000-unit weight is only allowed for materials measured by weight.',
        'variety' => 'Select a variety belonging to the selected crop.',
        'name' => 'A name is required for each new translation.'],
    'calculator_issues' => ['inactive' => 'Seed is inactive', 'crop_unpublished' => 'Crop, crop category or variety is inactive',
        'weight_missing' => '1000-unit weight is missing', 'viability_missing' => 'Germination / sprouting % is missing'],
];
