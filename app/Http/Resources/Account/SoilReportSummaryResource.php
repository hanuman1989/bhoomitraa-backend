<?php

namespace App\Http\Resources\Account;

use App\Models\FarmerSoilAssessment;
use App\Services\SoilReport\SoilReportPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The short Soil Report summary of one saved assessment (or "Create report" when it has none), shared
 * by the timeline panel, the saved-assessment banner, history rows and the finalize response. Only
 * the timeline panel asks for `changes`.
 */
class SoilReportSummaryResource extends JsonResource
{
    public function __construct(FarmerSoilAssessment $assessment, private bool $withChanges = false)
    {
        parent::__construct($assessment);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return app(SoilReportPresenter::class)->summary($this->resource, $this->withChanges);
    }
}
