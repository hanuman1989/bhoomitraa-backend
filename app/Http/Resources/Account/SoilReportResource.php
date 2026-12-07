<?php

namespace App\Http\Resources\Account;

use App\Models\FarmerSoilReport;
use App\Services\SoilReport\SoilReportPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One full Soil Report: its stored snapshot (findings, treatments, answers) with read-time image URLs,
 * plan dates, the comparison with the previous report and labels in English and Hindi.
 */
class SoilReportResource extends JsonResource
{
    public function __construct(FarmerSoilReport $report)
    {
        parent::__construct($report);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return app(SoilReportPresenter::class)->report($this->resource);
    }
}
