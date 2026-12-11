<?php

return [
    'enabled' => (bool) env('SOIL_TEST_EXTRACTION_ENABLED', true),
    'max_manual_retries' => 2,
    'limits' => [
        'max_files' => 5,
        'max_pages' => 5,
        'max_file_size_mb' => 10,
        'max_text_chars' => 60000,
        'tesseract_timeout' => (int) env('SOIL_TEST_OCR_TIMEOUT', 10),
        'job_timeout' => 80,
    ],
];
