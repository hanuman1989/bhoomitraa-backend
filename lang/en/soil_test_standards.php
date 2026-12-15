<?php

return [
    'listed' => 'Soil test standards retrieved successfully.',
    'retrieved' => 'Soil test standard retrieved successfully.',
    'options' => 'Soil test standard options retrieved successfully.',
    'created' => 'Soil test standard created successfully. It stays unverified and inactive until reviewed.',
    'updated' => 'Soil test standard updated successfully.',
    'deleted' => 'Soil test standard deleted successfully.',
    'verified' => 'Soil test standard verified successfully.',
    'unverified' => 'Soil test standard marked as unverified and inactive.',
    'activated' => 'Soil test standard activated successfully.',
    'deactivated' => 'Soil test standard deactivated successfully.',
    'impact' => 'Soil test standard impact retrieved successfully.',
    'range_label' => ':min and :max',

    'validation' => [
        'unexpected_field' => 'This field is not accepted.',
        'parameter' => 'Choose a supported parameter. The parameter cannot change after the standard is created.',
        'regions_required' => 'Choose at least one state for a state-specific standard.',
        'regions_not_allowed' => 'An All India standard has no states.',
        'state_required' => 'Choose an existing state.',
        'nutrients_not_allowed' => 'This parameter is a soil property and cannot be linked to fertilizer nutrients.',
        'status' => 'This status is not allowed for the parameter.',
        'operator_pair' => 'Enter the value and its operator together.',
        'bound_required' => 'Enter a minimum, a maximum or both.',
        'min_below_max' => 'The minimum must be below the maximum. They may be equal only with >= and <=.',
        'overlap' => 'This range overlaps range :row.',
        'method_required' => 'Choose the test method before verifying.',
        'ranges_required' => 'Add at least one range before verifying.',
        'verification_required' => 'Verify the standard before activating it.',
        'active_conflict' => 'Active standard :code already covers this parameter, method and region. Deactivate it first.',
        'delete_active' => 'Deactivate the standard before deleting it.',
        'delete_referenced' => 'Fertilizer recommendations use this standard, so it cannot be deleted.',
    ],

    'warnings' => [
        'gap' => 'Gap between :from and :to: a value there stays unclassified.',
        'nutrient_mismatch' => 'Nutrient :code is not this parameter\'s own nutrient (:expected).',
        'active_scope' => 'Active standard :code covers the same parameter, method and region. Only one can be active.',
        'levels_removed' => 'Levels removed that recommendations still use: :levels. Their rows will show as stale.',
        'level_usage' => '{1} :level (:count recommendation)|[2,*] :level (:count recommendations)',
    ],
];
