<?php

namespace App\Services\SoilTest\Extraction;

use App\Services\SoilTest\Extraction\Contracts\ExtractionProvider;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;
use Illuminate\Contracts\Container\Container;

/**
 * Resolves a reading provider from config/soil_test_extraction.php. Only listed providers are
 * allowed; the mock only in its environments; a real provider needs its API key. Anything else
 * fails closed with `provider_not_configured`. There is never a fallback to another provider.
 */
final class ExtractionProviderManager
{
    public function __construct(private Container $container) {}

    /** The provider new readings use (`OCR_PROVIDER`). */
    public function activeKey(): string
    {
        return (string) config('soil_test_extraction.provider');
    }

    /** The model a new reading with this provider is pinned to, or null for an unknown provider. */
    public function model(string $key): ?string
    {
        return config("soil_test_extraction.providers.$key.model");
    }

    /** Whether the provider reads several files in one call; otherwise it is called once per file. */
    public function readsManyFiles(string $key): bool
    {
        return (bool) config("soil_test_extraction.providers.$key.multi_file", true);
    }

    /** `ocr` or `ai`: how a result read by this provider is labelled (`ocr_extracted`, `ai_corrected`, …). */
    public function source(string $key): string
    {
        return config("soil_test_extraction.providers.$key.source") === 'ocr' ? 'ocr' : 'ai';
    }

    public function provider(string $key): ExtractionProvider
    {
        $config = config("soil_test_extraction.providers.$key");
        $class = is_array($config) ? ($config['class'] ?? null) : null;
        $allowedHere = ! isset($config['environments']) || app()->environment($config['environments']);
        $hasKey = ($config['base_url'] ?? null) === null || filled($config['api_key'] ?? null);

        if (! is_string($class) || ! is_subclass_of($class, ExtractionProvider::class) || ! $allowedHere || ! $hasKey) {
            throw new ProviderPermanentException('provider_not_configured');
        }

        return $this->container->make($class, ['config' => $config]);
    }
}
