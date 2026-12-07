<?php

return [
    'problem_types' => [
        'physical' => 'Physical', 'chemical' => 'Chemical', 'biological' => 'Biological',
        'nutrient' => 'Nutrient', 'water' => 'Water and moisture', 'erosion' => 'Erosion', 'contamination' => 'Contamination',
    ],
    'priorities' => ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Critical'],
    'verification_statuses' => ['pending' => 'Pending', 'verified' => 'Verified', 'rejected' => 'Rejected', 'outdated' => 'Outdated'],
    'active_statuses' => ['0' => 'Inactive', '1' => 'Active'],
    'messages' => [
        'listed' => 'Soil problems retrieved successfully.', 'retrieved' => 'Soil problem retrieved successfully.',
        'created' => 'Soil problem created successfully.', 'updated' => 'Soil problem updated successfully.',
        'deleted' => 'Soil problem deleted successfully.', 'delete_conflict' => 'Published or referenced soil problems cannot be deleted. Deactivate the problem instead.',
        'status' => 'Soil problem active status updated successfully.', 'verification' => 'Soil problem verification updated successfully.',
        'image_saved' => 'Soil problem image updated successfully.', 'image_removed' => 'Soil problem image removed successfully.',
        'options' => 'Soil problem form options retrieved successfully.',
    ],
    'validation' => [
        'active_verified' => 'Only verified, complete soil problems can be activated.',
        'stable_slug' => 'Existing soil problem slugs are permanent. Update the translated name instead.',
        'complete' => 'A nonempty :field is required for :locale.',
        'unknown_field' => 'The :attribute field is not allowed.',
        'image_conflict' => 'An image cannot be uploaded and removed in the same request.',
        'image_content' => 'Upload a valid, readable image with no more than :max pixels.',
        'slug' => 'The slug must contain lowercase letters, numbers, and single hyphens between words.',
        'unique_slug' => 'This soil problem slug is already in use.',
        'name' => 'A nonempty problem name is required.',
        'description' => 'A nonempty problem description is required.',
        'language' => 'The :locale translation is required.',
        'plain_text' => 'Use plain text without HTML tags.',
    ],
];
