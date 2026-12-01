<?php

use App\Services\SoilTest\Extraction\Providers\ClaudeProvider;
use App\Services\SoilTest\Extraction\Providers\GeminiProvider;
use App\Services\SoilTest\Extraction\Providers\MistralProvider;
use App\Services\SoilTest\Extraction\Providers\MockProvider;
use App\Services\SoilTest\Extraction\Providers\OpenAIProvider;

/*
 * Soil Test report extraction: reading the values of an uploaded report so the farmer can check
 * them before saving. Off by default until the project has a real API account, billing and
 * approved provider terms.
 *
 * Switching the provider: edit OCR_PROVIDER (and its model) in .env, then run
 * `php artisan config:cache` and `php artisan queue:restart`. New readings use the new provider;
 * readings already started keep the provider they were started with.
 */
return [
    'enabled' => (bool) env('SOIL_TEST_OCR_ENABLED', false),
    'provider' => env('OCR_PROVIDER', 'mock'),
    'queue' => env('OCR_QUEUE', 'soil-extraction'),
    'notice_policy_version' => env('OCR_NOTICE_POLICY_VERSION', 'v1'),

    // Only these files are read: one PDF of at most `max_pages` pages, or at most `max_images` photos.
    'supported_mime_types' => ['application/pdf', 'image/jpeg', 'image/png'],

    'limits' => [
        'max_pages' => (int) env('OCR_MAX_PAGES', 2),
        'max_images' => (int) env('OCR_MAX_IMAGES', 2),
        'max_file_size_mb' => (int) env('OCR_MAX_FILE_SIZE_MB', 10),
        'max_attempts' => (int) env('OCR_MAX_ATTEMPTS', 3),
        'max_manual_retries' => (int) env('OCR_MAX_MANUAL_RETRIES', 2),
        'lease_seconds' => (int) env('OCR_LEASE_SECONDS', 300),
        'max_output_tokens' => 4096,
        'image_max_edge' => 2000,
    ],

    'timeouts' => [
        'connect' => (int) env('OCR_CONNECT_TIMEOUT', 10),
        'request' => (int) env('OCR_REQUEST_TIMEOUT', 90),
    ],

    /*
     | Provider registry (allowlist). To add a provider: create its class in
     | app/Services/SoilTest/Extraction/Providers and add ONE entry here (see
     | docs/soil-test-extraction-providers.md). `source` decides results.entry_source:
     | 'ocr' => ocr_*, 'ai' => ai_*. `multi_file: false` providers read one file per call.
     */
    'providers' => [
        'gemini' => [
            'class' => GeminiProvider::class,
            'model' => env('GEMINI_OCR_MODEL', 'gemini-3.1-flash-lite'),
            'api_key' => env('GEMINI_API_KEY'),
            'base_url' => 'https://generativelanguage.googleapis.com',
            'source' => 'ai',
            'multi_file' => true,
        ],
        'mistral' => [
            'class' => MistralProvider::class,
            'model' => env('MISTRAL_OCR_MODEL', 'mistral-ocr-2512'),
            'api_key' => env('MISTRAL_API_KEY'),
            'base_url' => 'https://api.mistral.ai',
            'source' => 'ocr',
            'multi_file' => false,
        ],
        'openai' => [
            'class' => OpenAIProvider::class,
            'model' => env('OPENAI_OCR_MODEL', 'gpt-5.4-mini'),
            'api_key' => env('OPENAI_API_KEY'),
            'base_url' => 'https://api.openai.com',
            'source' => 'ai',
            'multi_file' => true,
        ],
        'claude' => [
            'class' => ClaudeProvider::class,
            'model' => env('CLAUDE_OCR_MODEL', 'claude-haiku-4-5-20251001'),
            'api_key' => env('ANTHROPIC_API_KEY'),
            'base_url' => 'https://api.anthropic.com',
            'source' => 'ai',
            'multi_file' => true,
        ],
        'mock' => [
            'class' => MockProvider::class,
            'model' => 'mock-fixture',
            'api_key' => null,
            'base_url' => null,
            'source' => 'ai',
            'multi_file' => true,
            // success | partial | unreadable | conflict | transient | permanent
            'fixture' => env('OCR_MOCK_FIXTURE', 'success'),
            'environments' => ['local', 'testing'],
        ],
    ],
];
