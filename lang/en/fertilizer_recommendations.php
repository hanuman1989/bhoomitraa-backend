<?php

return [
    'listed' => 'Fertilizer recommendations retrieved successfully.',
    'retrieved' => 'Fertilizer recommendation retrieved successfully.',
    'options' => 'Fertilizer recommendation options retrieved successfully.',
    'created' => 'Fertilizer recommendation created successfully. It stays unverified and inactive until reviewed.',
    'updated' => 'Fertilizer recommendation updated successfully.',
    'deleted' => 'Fertilizer recommendation deleted successfully.',
    'duplicated' => 'Fertilizer recommendation duplicated successfully. The copy is unverified and inactive.',
    'verified' => 'Fertilizer recommendation verified successfully.',
    'unverified' => 'Fertilizer recommendation marked as unverified and inactive.',
    'activated' => 'Fertilizer recommendation activated successfully.',
    'deactivated' => 'Fertilizer recommendation deactivated successfully.',

    'units' => ['kg' => 'kg'],
    'area_units' => ['ha' => 'ha'],
    'irrigation_conditions' => ['irrigated' => 'Irrigated', 'rainfed' => 'Rainfed'],

    'applicability' => [
        'varieties' => 'All varieties',
        'seasons' => 'All seasons',
        'regions' => 'All India',
        'irrigation' => 'Any irrigation',
        'more' => ':names +:count more',
    ],

    'coverage' => [
        'general_only' => 'General only',
        'general_plus' => 'General + :filled/:total',
        'summary' => ':with_levels with soil test levels, :general_only General only',
    ],

    'soil_test_unavailable' => [
        'not_linked' => 'No soil test standard is linked to :nutrient.',
        'not_active' => 'No active soil test standard for :nutrient. Use the General quantity only.',
        'ambiguous' => 'More than one All India standard is linked to :nutrient. Use the General quantity only.',
    ],

    'validation' => [
        'unexpected_field' => 'This field is not accepted.',
        'crop' => 'Choose an available crop.',
        'varieties_required' => 'Choose at least one variety, or apply to all varieties.',
        'varieties_not_allowed' => 'Remove the varieties, or apply to specific varieties.',
        'variety' => 'Choose an active variety of the selected crop.',
        'seasons_required' => 'Choose at least one season, or apply to all seasons.',
        'seasons_not_allowed' => 'Remove the seasons, or apply to specific seasons.',
        'season' => 'Choose an active season.',
        'regions_required' => 'Choose at least one state, or apply to All India.',
        'regions_not_allowed' => 'Remove the states, or apply to specific states.',
        'state' => 'Choose an active state.',
        'nutrients_required' => 'Add at least one nutrient.',
        'duplicate_nutrient' => 'Each nutrient can be added only once.',
        'general_required' => 'Enter the General quantity.',
        'level' => 'This level is not in the current soil test standard of :nutrient.',
        'verification_required' => 'Verify the recommendation before activating it.',
        'active_duplicate' => 'Active recommendation #:id already has exactly the same crop, varieties, seasons, regions and irrigation condition. Deactivate it first.',
        'delete_active' => 'Deactivate the recommendation before deleting it.',
        'delete_referenced' => 'A farmer plan uses this recommendation, so it cannot be deleted.',
    ],

    'warnings' => [
        'overlap' => 'Active recommendation #:id also covers part of the same varieties, seasons, regions and irrigation condition.',
    ],
];
