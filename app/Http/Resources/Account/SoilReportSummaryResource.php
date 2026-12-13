<?php

namespace App\Http\Resources\Account;

use App\Models\FarmerSoilAssessment;
use App\Services\SoilReport\SoilReportPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The short Soil Report summary of one saved assessment (or "Create report" when it has none), used
 * by the saved-assessment banner, history rows and the finalize response. Same shape as the
 * timeline's `soil_report_summary` (SoilReportPresenter).
 */
class SoilReportSummaryResource extends JsonResource
{
    public function __construct(FarmerSoilAssessment $assessment)
    {
        parent::__construct($assessment);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return app(SoilReportPresenter::class)->assessmentSummary($this->resource);
    }
}
