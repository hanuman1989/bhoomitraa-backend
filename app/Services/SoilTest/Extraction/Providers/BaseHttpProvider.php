<?php

namespace App\Services\SoilTest\Extraction\Providers;

use App\Services\SoilTest\Extraction\Contracts\ExtractionProvider;
use App\Services\SoilTest\Extraction\Data\ExtractionFile;
use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;
use App\Services\SoilTest\Extraction\Exceptions\ProviderTransientException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * Shared helpers so each provider only builds its request and reads its answer: the HTTP call
 * with timeouts, data URIs, JSON decoding and the status → error mapping.
 */
abstract class BaseHttpProvider implements ExtractionProvider
{
    /** @param  array{model: string, api_key: ?string, base_url: ?string, source: string, multi_file: bool}  $config  the provider's config entry */
    public function __construct(protected array $config) {}

    /**
     * Posts JSON to the provider. A connection problem or a 408/429/5xx is transient; any other
     * failed status is permanent.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    protected function post(string $path, array $body, array $headers = []): Response
    {
        try {
            $response = Http::baseUrl((string) $this->config['base_url'])
                ->connectTimeout((int) config('soil_test_extraction.timeouts.connect'))
                ->timeout((int) config('soil_test_extraction.timeouts.request'))
                ->acceptJson()
                ->withHeaders($headers)
                ->post($path, $body);
        } catch (ConnectionException) {
            throw new ProviderTransientException('timeout');
        }

        if ($response->failed()) {
            $this->throwFor($response);
        }

        return $response;
    }

    protected function apiKey(): string
    {
        return (string) $this->config['api_key'];
    }

    protected function dataUri(ExtractionFile $file): string
    {
        return "data:{$file->mimeType};base64,{$file->base64}";
    }

    /**
     * The model's JSON answer as an array. Missing or invalid JSON is permanent: asking again
     * with the same files and schema is not expected to help.
     *
     * @return array<string, mixed>
     */
    protected function decodeJson(?string $text): array
    {
        try {
            $document = json_decode(trim((string) $text), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProviderPermanentException('invalid_json');
        }
        if (! is_array($document)) {
            throw new ProviderPermanentException('invalid_json');
        }

        return $document;
    }

    /** @return array{pages: int, input_tokens: ?int, output_tokens: ?int, duration_ms: int} */
    protected function usage(ExtractionInput $input, int $startedAt, ?int $inputTokens, ?int $outputTokens): array
    {
        return [
            'pages' => array_sum(array_map(fn (ExtractionFile $file): int => $file->pageCount, $input->files)),
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
        ];
    }

    /** 408, 429 and 5xx are transient; 401/403, 404 and other 4xx are permanent. */
    protected function throwFor(Response $response): never
    {
        $status = $response->status();

        throw match (true) {
            $status === 429 => new ProviderTransientException('rate_limited'),
            $status === 408, $status >= 500 => new ProviderTransientException('provider_unavailable'),
            $status === 401, $status === 403 => new ProviderPermanentException('auth_failed'),
            $status === 404 => new ProviderPermanentException('model_unavailable'),
            default => new ProviderPermanentException('bad_request'),
        };
    }
}
