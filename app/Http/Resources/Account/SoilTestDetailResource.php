<?php

namespace App\Http\Resources\Account;

use App\Models\SoilTestResult;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Http\Request;

/**
 * One soil test report in full: the summary plus sample details, every result (reported text,
 * number, sign, unit, basis and method), and what a correction needs: `updated_at` to send back
 * as `expected_updated_at`, and whether it is a shared report that needs confirmation.
 * `extraction` is the report's reading: whether it can be read now (`available`, else `reason`),
 * and the unconfirmed candidates with their `attempt_id` while the reading waits for the farmer.
 */
class SoilTestDetailResource extends SoilTestResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $test = $this->resource;
        $summary = parent::toArray($request);

        return [
            ...$summary,
            'report_number' => $test->report_number,
            'sample_reference' => $test->sample_reference,
            'sample_collected_at' => $test->sample_collected_at?->toDateString(),
            'sample_collected_label' => $test->sample_collected_at?->locale(app()->getLocale())->translatedFormat('j M Y'),
            'sample_depth_from_cm' => $test->sample_depth_from_cm,
            'sample_depth_to_cm' => $test->sample_depth_to_cm,
            'notes' => $test->notes,
            'results' => $this->results()->map(fn (SoilTestResult $result): array => SoilTestParameters::present($result))->all(),
            'updated_at' => SoilTestService::version($test),
            'can_edit_results' => $this->context->canWrite(),
            'needs_shared_confirmation' => $summary['is_shared'],
            'extraction' => $this->extraction(),
        ];
    }

    /** @return array<string, mixed> */
    private function extraction(): array
    {
        $test = $this->resource;
        $status = $test->extraction_status ?? 'not_requested';
        $result = $test->extraction_result ?? [];
        $review = $status === 'review_required';
        $reason = SoilTestService::extractionBlocker($test);
        $warnings = $review || $status === 'not_requested' ? $result['warnings'] ?? [] : [];

        return [
            'available' => $reason === null,
            'status' => $status,
            'status_label' => __("soil_test.extraction.statuses.$status"),
            'reason' => $reason,
            'reason_label' => $reason === null ? null : __("soil_test.extraction.reasons.$reason"),
            'error' => $status === 'failed' ? $test->extraction_error : null,
            'error_message' => $status === 'failed'
                ? __($test->extraction_error === 'low_quality' ? 'soil_test.extraction.errors.low_quality' : 'soil_test.extraction.failed_message') : null,
            'attempt_id' => $review ? $result['attempt_id'] : null,
            'candidates' => $review ? $result['candidates'] : [],
            'not_reported' => $review ? $result['not_reported'] : [],
            'metadata' => $review ? $result['metadata'] : null,
            'warnings' => array_map(fn (array $warning): array => [...$warning,
                'message' => __("soil_test.extraction.warnings.{$warning['code']}")], $warnings),
        ];
    }
}
