<?php

namespace App\Services\SoilTest\Extraction\Providers;

use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;
use App\Services\SoilTest\Extraction\Exceptions\ProviderTransientException;
use Illuminate\Http\Client\Response;

/**
 * OpenAI Responses API: images as `input_image`, a PDF as `input_file`, and a strict JSON schema
 * as the text format. A refusal is permanent; an answer cut off by the token limit is retried.
 */
final class OpenAIProvider extends BaseHttpProvider
{
    public function key(): string
    {
        return 'openai';
    }

    public function extract(ExtractionInput $input): ExtractionOutput
    {
        $startedAt = hrtime(true);

        $content = [['type' => 'input_text', 'text' => $input->instructions]];
        foreach ($input->files as $index => $file) {
            $content[] = $file->mimeType === 'application/pdf'
                ? ['type' => 'input_file', 'filename' => 'report-'.($index + 1).'.pdf', 'file_data' => $this->dataUri($file)]
                : ['type' => 'input_image', 'image_url' => $this->dataUri($file)];
        }

        $response = $this->post('/v1/responses', [
            'model' => $input->model,
            'input' => [['role' => 'user', 'content' => $content]],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'soil_test_report', 'schema' => $input->jsonSchema, 'strict' => true]],
            'max_output_tokens' => (int) config('soil_test_extraction.limits.max_output_tokens'),
        ], ['Authorization' => 'Bearer '.$this->apiKey()]);

        if ($response->json('status') === 'incomplete') {
            throw $response->json('incomplete_details.reason') === 'max_output_tokens'
                ? new ProviderTransientException('incomplete')
                : new ProviderPermanentException('incomplete');
        }

        return new ExtractionOutput(
            provider: $this->key(),
            model: $response->json('model') ?? $input->model,
            document: $this->decodeJson($this->outputText($response)),
            usage: $this->usage($input, $startedAt, $response->json('usage.input_tokens'), $response->json('usage.output_tokens')),
        );
    }

    /** The text of the first `output_text` item; a `refusal` item is permanent. */
    private function outputText(Response $response): ?string
    {
        foreach ($response->json('output', []) as $item) {
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'refusal') {
                    throw new ProviderPermanentException('refused');
                }
                if (($part['type'] ?? null) === 'output_text') {
                    return $part['text'] ?? null;
                }
            }
        }

        return null;
    }
}
