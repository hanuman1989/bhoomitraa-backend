<?php

namespace App\Http\Resources\Account;

use App\Models\FarmSoilAssessmentDraft;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A Soil Assessment draft: revision, current step, per-question state and answers, notes and staged photos. */
class SoilAssessmentDraftResource extends JsonResource
{
    public function __construct(FarmSoilAssessmentDraft $draft, private SoilAssessmentContext $context)
    {
        parent::__construct($draft);
    }

    public function toArray(Request $request): array
    {
        return app(SoilAssessmentPresenter::class)->draft($this->context, $this->resource);
    }
}
