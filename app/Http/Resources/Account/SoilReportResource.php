<?php

namespace App\Http\Resources\Account;

use App\Models\FarmerSoilReport;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilReport\SoilReportPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One full Soil Report as prototype v7 shows it: what it is made from, the three counts, the soil,
 * every problem with its treatments, the fertilizer guidance, the next steps and the Listen text,
 * in English and Hindi (SoilReportPresenter).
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
