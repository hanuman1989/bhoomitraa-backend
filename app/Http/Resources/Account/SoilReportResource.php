<?php

namespace App\Http\Resources\Account;

use App\Models\FarmerSoilReport;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilReport\SoilReportPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One full Soil Report: its snapshot (findings, treatments, answers, soil test, fertilizer guidance)
 * with read-time image URLs, plan dates, the comparison with the previous report, the 8 sections,
 * the "What to do?" summary and labels in English and Hindi.
 */
class SoilReportResource extends JsonResource
{
    /** @param  SoilAssessmentContext|null  $context  the crop or farm it was opened from; null for its own assessment's */
    public function __construct(FarmerSoilReport $report, private ?SoilAssessmentContext $context = null)
    {
        parent::__construct($report);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return app(SoilReportPresenter::class)->report($this->resource, $this->context);
    }
}
