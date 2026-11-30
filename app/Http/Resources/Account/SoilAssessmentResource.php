<?php

namespace App\Http\Resources\Account;

use App\Models\FarmSoilAssessment;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One finalized soil assessment with all six answers (through its originally linked profile), notes
 * and photo references, labelled relative to the current crop. With a question, a history row
 * carrying only that answer.
 */
class SoilAssessmentResource extends JsonResource
{
    public function __construct(FarmSoilAssessment $assessment, private SoilAssessmentContext $context, private ?string $question = null)
    {
        parent::__construct($assessment);
    }

    public function toArray(Request $request): array
    {
        return app(SoilAssessmentPresenter::class)->historyItem($this->context, $this->resource, $this->question);
    }
}
