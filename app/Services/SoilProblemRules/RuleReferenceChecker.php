<?php

namespace App\Services\SoilProblemRules;

use App\Models\SoilAssessmentType;
use App\Models\SoilProblemRule;
use App\Services\SoilTest\SoilTestClassifier;
use Illuminate\Support\Collection;

/**
 * One definition of "this rule can serve farmers", shared by warnings, activation, coverage,
 * the needs-attention filter and the evaluator.
 */
class RuleReferenceChecker
{
    /**
     * Readable reasons a rule cannot be used, empty when every reference is usable. Expects the
     * rule's soilProblem (with translations) and source to be loaded.
     *
     * @param  Collection<int, SoilAssessmentType>  $options  every option keyed by id, inactive included
     * @return list<string>
     */
    public function brokenReferences(SoilProblemRule $rule, Collection $options): array
    {
        $reasons = [];
        foreach ($rule->optionIds() as $id) {
            $option = $options->get($id);
            if ($option === null) {
                $reasons[] = __('soil_problem_rules.warnings.option_missing', ['id' => $id]);
            } elseif (! $option->status) {
                $reasons[] = __('soil_problem_rules.warnings.option_inactive', ['name' => $option->translation('en')?->title ?? $option->slug]);
            }
        }
        $statuses = $rule->labConditions() === [] ? [] : SoilTestClassifier::ruleStatuses();
        foreach ($rule->labConditions() as $leaf) {
            if (! in_array($leaf['value'], $statuses[$leaf['parameter_code']] ?? [], true)) {
                $reasons[] = __('soil_problem_rules.warnings.soil_test_unavailable', ['condition' => RuleExpressionFormatter::labLabel($leaf, 'en')]);
            }
        }
        $problem = $rule->soilProblem;
        if (! $problem->is_active || $problem->verification_status !== 'verified') {
            $reasons[] = __('soil_problem_rules.warnings.problem_inactive', ['name' => $problem->translation('en')?->name ?? $problem->slug]);
        }
        if ($rule->source !== null && ! $rule->source->is_active) {
            $reasons[] = __('soil_problem_rules.warnings.source_inactive', ['title' => $rule->source->title]);
        }

        return $reasons;
    }

    /** @param  Collection<int, SoilAssessmentType>  $options */
    public function isEligible(SoilProblemRule $rule, Collection $options): bool
    {
        // A knowledge source is optional; when one is set, an inactive source is a broken reference.
        return $rule->verification_status === 'verified' && $rule->is_active && $this->brokenReferences($rule, $options) === [];
    }
}
