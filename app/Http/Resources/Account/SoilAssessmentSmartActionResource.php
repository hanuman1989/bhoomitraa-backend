<?php

namespace App\Http\Resources\Account;

use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The Soil Assessment dialog: context, options, open draft or saved summary, previous reference and limits. */
class SoilAssessmentSmartActionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var SoilAssessmentContext $context */
        $context = $this->resource;

        return app(SoilAssessmentPresenter::class)->show($context);
    }
}
