<?php

namespace App\Services\SoilTest\Extraction\Providers;

use App\Services\SoilTest\Extraction\Contracts\ExtractionProvider;
use App\Services\SoilTest\Extraction\Data\ExtractionFile;
use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;
use App\Services\SoilTest\Extraction\Exceptions\ProviderTransientException;

/**
 * A provider without network for local work and tests. It answers with a fixed document from
 * tests/Fixtures/soil-test-extraction/mock/{fixture}.json (`OCR_MOCK_FIXTURE`), or fails on purpose
 * with `transient` / `permanent`. The manager refuses it outside local and testing.
 */
final class MockProvider implements ExtractionProvider
{
    /** @param  array{model: string, fixture: string}  $config */
    public function __construct(private array $config) {}

    public function key(): string
    {
        return 'mock';
    }

    public function extract(ExtractionInput $input): ExtractionOutput
    {
        $fixture = $this->config['fixture'];
        if ($fixture === 'transient') {
            throw new ProviderTransientException('provider_unavailable');
        }
        if ($fixture === 'permanent') {
            throw new ProviderPermanentException('bad_request');
        }

        return new ExtractionOutput(
            provider: $this->key(),
            model: $this->config['model'],
            document: self::fixture($fixture),
            usage: [
                'pages' => array_sum(array_map(fn (ExtractionFile $file): int => $file->pageCount, $input->files)),
                'input_tokens' => null,
                'output_tokens' => null,
                'duration_ms' => 0,
            ],
        );
    }

    /** @return array<string, mixed> */
    public static function fixture(string $name): array
    {
        $path = base_path("tests/Fixtures/soil-test-extraction/mock/$name.json");
        if (! preg_match('/^[a-z_]+$/', $name) || ! is_file($path)) {
            throw new ProviderPermanentException('provider_not_configured');
        }

        return json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    }
}
