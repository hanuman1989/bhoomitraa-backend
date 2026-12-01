<?php

namespace App\Http\Resources\Account;

use App\Models\SoilTest;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The reading of one report, for the dialog's polling: its status, and in `review_required` the
 * values read (candidates), what was not found and the warnings. In `failed` it has the error.
 * Labels and messages are in the request language. The provider and model are never shown.
 *
 * @property SoilTest $resource
 */
class SoilTestExtractionResource extends JsonResource
{
    public function __construct(SoilTest $resource, private bool $writable)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $test = $this->resource;
        $status = $test->extraction_status;
        $result = $test->extraction_result ?? [];
        $review = $status === SoilTestExtractionService::REVIEW_REQUIRED;
        $candidates = $review ? $result['candidates'] ?? [] : [];

        return [
            'soil_test_id' => $test->id,
            'status' => $status,
            'status_label' => __("soil_test_extraction.statuses.$status"),
            'attempt_id' => $result['attempt_id'] ?? null,
            'report_revision' => SoilTestService::version($test),
            'attempts' => $test->extraction_attempts,
            'candidate_count' => count($candidates),
            'metadata' => $review ? $result['metadata'] ?? null : null,
            'candidates' => array_map(fn (array $candidate): array => [
                ...array_intersect_key($candidate, array_flip(['parameter_code', 'reported_value', 'unit_code', 'reporting_basis',
                    'test_method', 'qualifier', 'reading_status'])),
                'issues' => array_map(fn (string $code): array => ['code' => $code, 'message' => __("soil_test_extraction.issues.$code")], $candidate['issues']),
                'source' => $candidate['source'],
            ], $candidates),
            'not_reported' => $review ? $result['not_reported'] ?? [] : [],
            'warnings' => $review ? array_map(fn (string $code): array => ['code' => $code,
                'message' => __("soil_test_extraction.warnings.$code")], $result['warnings'] ?? []) : [],
            'error' => $status === SoilTestExtractionService::FAILED && $test->extraction_error !== null
                ? ['code' => $test->extraction_error, 'message' => SoilTestExtractionService::reasonMessage($test->extraction_error)] : null,
            'can_retry' => SoilTestExtractionService::canRetry($test, $this->writable),
            'can_review' => $review && $this->writable,
            'can_enter_manually' => $this->writable,
        ];
    }
}
