<?php

namespace App\Services\SoilTest\Extraction\Providers;

use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;

/**
 * Mistral OCR (/v1/ocr) with a document annotation in the JSON schema. It reads one document per
 * call (`multi_file: false`): the job calls it once per file and the normalizer merges the answers.
 * Page text is not requested; only the annotation is used.
 */
final class MistralProvider extends BaseHttpProvider
{
    public function key(): string
    {
        return 'mistral';
    }

    public function extract(ExtractionInput $input): ExtractionOutput
    {
        $startedAt = hrtime(true);
        $file = $input->files[0];
        $document = $file->mimeType === 'application/pdf'
            ? ['type' => 'document_url', 'document_url' => $this->dataUri($file)]
            : ['type' => 'image_url', 'image_url' => $this->dataUri($file)];

        $response = $this->post('/v1/ocr', [
            'model' => $input->model,
            'document' => $document,
            'document_annotation_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'soil_test_report', 'schema' => $input->jsonSchema, 'strict' => true],
            ],
            'document_annotation_prompt' => $input->instructions,
            'include_image_base64' => false,
        ], ['Authorization' => 'Bearer '.$this->apiKey()]);

        return new ExtractionOutput(
            provider: $this->key(),
            model: $response->json('model') ?? $input->model,
            document: $this->decodeJson($response->json('document_annotation')),
            usage: $this->usage($input, $startedAt, null, null),
        );
    }
}
