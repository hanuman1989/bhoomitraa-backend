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
        ];
    }
}
