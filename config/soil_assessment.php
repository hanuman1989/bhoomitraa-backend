<?php

// Fixed questions and UI text live in code/lang; selectable options are managed in the database.
return [
    'images' => ['disk' => 'public'],
    'photos' => [
        'disk' => 'private',
        'directory' => 'soil-assessments',
        'max_files' => 5,
        'max_kb' => 5120,
        'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
    ],
    'notes_max_length' => 1000,
    'history_per_page' => 10,
];
