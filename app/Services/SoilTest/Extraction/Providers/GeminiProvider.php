<?php

namespace App\Services\SoilTest\Extraction\Providers;

use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;

/**
 * Google Gemini (generateContent): the files as inline parts and the JSON schema as the response
 * schema. A blocked prompt or a stopped answer is permanent.
 */
final class GeminiProvider extends BaseHttpProvider
{
    /** Finish reasons that mean the answer was stopped for its content. */
    private const BLOCKED = ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII'];

    public function key(): string
    {
        return 'gemini';
    }

    public function extract(ExtractionInput $input): ExtractionOutput
    {
        $startedAt = hrtime(true);

        $parts = [['text' => $input->instructions]];
        foreach ($input->files as $file) {
            $parts[] = ['inline_data' => ['mime_type' => $file->mimeType, 'data' => $file->base64]];
        }

        $response = $this->post("/v1beta/models/{$input->model}:generateContent", [
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => $input->jsonSchema,
                'temperature' => 0,
            ],
        ], ['x-goog-api-key' => $this->apiKey()]);

        if ($response->json('promptFeedback.blockReason') !== null
            || in_array($response->json('candidates.0.finishReason'), self::BLOCKED, true)) {
            throw new ProviderPermanentException('safety_block');
        }
        if ($response->json('candidates.0.finishReason') === 'MAX_TOKENS') {
            throw new ProviderPermanentException('incomplete');
        }

        return new ExtractionOutput(
            provider: $this->key(),
            model: $response->json('modelVersion') ?? $input->model,
            document: $this->decodeJson($response->json('candidates.0.content.parts.0.text')),
            usage: $this->usage($input, $startedAt, $response->json('usageMetadata.promptTokenCount'),
                $response->json('usageMetadata.candidatesTokenCount')),
        );
    }
}
