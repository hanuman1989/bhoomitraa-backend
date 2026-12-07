<?php

namespace App\Services\SoilAssessment;

use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilAssessmentResult;
use App\Models\SoilAssessmentType;

/**
 * Turns one saved assessment's normalized results into the rule evaluator's input, keyed by category:
 * {state: answered|unknown, option_ids}. Other and Don't Know are stored as `other_type` without an
 * option id; they are returned as their category's special option so the evaluator can apply them.
 */
class SoilAssessmentAnswerAdapter
{
    /** @return array<string, array{state: 'answered'|'unknown', option_ids: list<int>}> */
    public function answers(FarmerSoilAssessment $assessment): array
    {
        $assessment->loadMissing('results');
        $catalog = SoilAssessmentOptions::catalog();
        $answers = [];
        foreach (SoilAssessmentType::CATEGORIES as $category) {
            $ids = $assessment->results->where('assessment_type', $category)
                ->map(fn (FarmerSoilAssessmentResult $row): ?int => $row->soil_assessment_type_id ?? $catalog
                    ->first(fn (SoilAssessmentType $option): bool => $option->assessment_type === $category && $option->slug === $row->other_type)?->id)
                ->filter()->values()->all();
            // Skipped or Don't Know: nothing about this category is known.
            $unknown = $ids === [] || $assessment->results->contains(fn (FarmerSoilAssessmentResult $row): bool => $row->assessment_type === $category
                && $row->other_type === SoilAssessmentOptions::UNKNOWN);
            $answers[$category] = ['state' => $unknown ? 'unknown' : 'answered', 'option_ids' => $unknown ? [] : $ids];
        }

        return $answers;
    }
}
