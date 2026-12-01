<?php

namespace App\Services\SoilTest\Extraction\Providers;

use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;

/**
 * Anthropic Claude (Messages API): images and a PDF as base64 content blocks, and the JSON schema
 * as structured output (`output_config.format`). A refusal or an answer cut off by the token
 * limit is permanent.
 */
final class ClaudeProvider extends BaseHttpProvider
{
    private const API_VERSION = '2023-06-01';

    public function key(): string
    {
        return 'claude';
    }

    public function extract(ExtractionInput $input): ExtractionOutput
    {
        $startedAt = hrtime(true);

        $content = [];
        foreach ($input->files as $file) {
            $content[] = [
                'type' => $file->mimeType === 'application/pdf' ? 'document' : 'image',
                'source' => ['type' => 'base64', 'media_type' => $file->mimeType, 'data' => $file->base64],
            ];
        }
        $content[] = ['type' => 'text', 'text' => $input->instructions];

        $response = $this->post('/v1/messages', [
            'model' => $input->model,
            'max_tokens' => (int) config('soil_test_extraction.limits.max_output_tokens'),
            'messages' => [['role' => 'user', 'content' => $content]],
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $input->jsonSchema]],
        ], ['x-api-key' => $this->apiKey(), 'anthropic-version' => self::API_VERSION]);

        if ($response->json('stop_reason') === 'refusal') {
            throw new ProviderPermanentException('refused');
        }
        if ($response->json('stop_reason') === 'max_tokens') {
            throw new ProviderPermanentException('incomplete');
        }
        $text = collect($response->json('content', []))->firstWhere('type', 'text')['text'] ?? null;

        return new ExtractionOutput(
            provider: $this->key(),
            model: $response->json('model') ?? $input->model,
            document: $this->decodeJson($text),
            usage: $this->usage($input, $startedAt, $response->json('usage.input_tokens'), $response->json('usage.output_tokens')),
        );
    }
}
