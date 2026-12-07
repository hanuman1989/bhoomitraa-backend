<?php

namespace App\Services\SoilProblemRules;

use App\Models\SoilAssessmentType;
use App\Models\SoilProblemRule;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Checks a rule's conditions and evidence. Errors are keyed like conditions.groups.1.conditions.0
 * so the dialog can mark the exact card. The option category always comes from the database.
 */
class RuleConditionValidator
{
    public function __construct(private SoilProblemRuleEvaluator $evaluator) {}

    /** @return array<string, list<string>> */
    public function errors(mixed $conditions, string $evidence): array
    {
        $errors = $this->shapeErrors($conditions);
        if ($errors !== []) {
            return $errors;
        }
        $options = SoilAssessmentOptions::catalog()->keyBy('id');
        $errors = $this->leafErrors($conditions, $options);
        if ($errors !== []) {
            return $errors;
        }
        $errors = $this->satisfiabilityErrors($conditions, $options);
        if ($errors !== []) {
            return $errors;
        }
        $message = $this->evidenceError($conditions, $evidence, $options);

        return $message === null ? [] : ['evidence_status' => [$message]];
    }

    /** Derived from the leaves; a client-sent input type is ignored. */
    public function inputType(array $conditions): string
    {
        $sources = collect($conditions['groups'])->flatMap(fn (array $group): array => array_column($group['conditions'], 'source'))->unique();

        return $sources->count() > 1 ? 'combined' : $sources->first();
    }

    /** True when a group joins two or more conditions with All, or the root joins two or more groups with All. */
    public function hasAnd(array $conditions): bool
    {
        if ($conditions['match'] === 'all' && count($conditions['groups']) > 1) {
            return true;
        }

        return collect($conditions['groups'])->contains(fn (array $group): bool => $group['match'] === 'all' && count($group['conditions']) > 1);
    }

    /**
     * True when some consistent set of farmer answers makes the rule match. Conditions only use AND
     * and OR, so choosing more options never turns a match off: every multi-select option can be taken
     * as chosen, and only the single-select choices are tried (at most 4^5 with 20 conditions).
     * A relaxed category is treated as if several answers were allowed, to find the one in conflict.
     *
     * @param  array<string, mixed>  $conditions
     * @param  Collection<int, SoilAssessmentType>  $options
     */
    public function canMatch(array $conditions, Collection $options, ?string $relaxedCategory = null, bool $labLeaves = true): bool
    {
        $choices = [];
        foreach (SoilProblemRule::conditionOptionIds($conditions) as $id) {
            $category = $options->get($id)->assessment_type;
            if (! SoilAssessmentOptions::isMultiple($category) && $category !== $relaxedCategory) {
                $choices[$category][] = $id;
            }
        }
        foreach ($this->combinations($choices) as $chosen) {
            $result = $this->evaluator->result($conditions, function (array $leaf) use ($options, $chosen, $labLeaves): bool {
                if ($leaf['source'] !== 'assessment') {
                    return $labLeaves;
                }
                $id = (int) $leaf['soil_assessment_type_id'];
                $category = $options->get($id)->assessment_type;

                return ! array_key_exists($category, $chosen) || $chosen[$category] === $id;
            });
            if ($result === true) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, list<string>> */
    private function shapeErrors(mixed $conditions): array
    {
        $limits = config('soil_problem_rules.limits');
        $leaf = 'conditions.groups.*.conditions.*';
        $validator = Validator::make(['conditions' => $conditions], [
            'conditions' => ['required', 'array:match,groups'],
            'conditions.match' => ['required', 'string', Rule::in(SoilProblemRule::MATCHES)],
            'conditions.groups' => ['required', 'array', 'list', 'max:'.$limits['max_groups']],
            'conditions.groups.*' => ['required', 'array:match,conditions'],
            'conditions.groups.*.match' => ['required', 'string', Rule::in(SoilProblemRule::MATCHES)],
            'conditions.groups.*.conditions' => ['required', 'array', 'list', 'max:'.$limits['max_conditions_per_group']],
            $leaf => ['required', 'array:source,soil_assessment_type_id,parameter_code,operator,value'],
            "$leaf.source" => ['required', 'string', Rule::in(SoilProblemRule::SOURCES)],
            "$leaf.soil_assessment_type_id" => ["required_if:$leaf.source,assessment", "prohibited_unless:$leaf.source,assessment", 'integer', 'min:1'],
            "$leaf.parameter_code" => ["prohibited_unless:$leaf.source,soil_test"],
            "$leaf.operator" => ["prohibited_unless:$leaf.source,soil_test"],
            "$leaf.value" => ["prohibited_unless:$leaf.source,soil_test"],
        ], [
            'conditions.required' => __('soil_problem_rules.validation.conditions_shape'),
            'conditions.array' => __('soil_problem_rules.validation.conditions_shape'),
            'conditions.groups.required' => __('soil_problem_rules.validation.groups_required'),
            'conditions.groups.max' => __('soil_problem_rules.validation.groups_max'),
            'conditions.groups.*.array' => __('soil_problem_rules.validation.group_shape'),
            'conditions.groups.*.conditions.required' => __('soil_problem_rules.validation.conditions_required'),
            'conditions.groups.*.conditions.max' => __('soil_problem_rules.validation.conditions_max'),
            "$leaf.array" => __('soil_problem_rules.validation.leaf_shape'),
            'conditions.match.in' => __('soil_problem_rules.validation.match'),
            'conditions.groups.*.match.in' => __('soil_problem_rules.validation.match'),
        ]);
        if ($validator->fails()) {
            return $validator->errors()->toArray();
        }
        $total = collect($conditions['groups'])->sum(fn (array $group): int => count($group['conditions']));
        if ($total > $limits['max_conditions']) {
            return ['conditions' => [__('soil_problem_rules.validation.total_max', ['max' => $limits['max_conditions']])]];
        }

        return [];
    }

    /**
     * Each option must exist, be active, not be a special answer and appear only once.
     * Soil test leaves wait for the approved lab interpretation registry.
     *
     * @param  Collection<int, SoilAssessmentType>  $options
     * @return array<string, list<string>>
     */
    private function leafErrors(array $conditions, Collection $options): array
    {
        $errors = [];
        $seen = [];
        foreach ($conditions['groups'] as $groupIndex => $group) {
            foreach ($group['conditions'] as $position => $leaf) {
                $key = "conditions.groups.$groupIndex.conditions.$position";
                if ($leaf['source'] === 'soil_test') {
                    $errors[$key][] = __('soil_problem_rules.validation.soil_test_unavailable');

                    continue;
                }
                $id = (int) $leaf['soil_assessment_type_id'];
                $option = $options->get($id);
                $name = $option?->translation('en')?->title ?? $option?->slug;
                $message = match (true) {
                    $option === null => __('soil_problem_rules.validation.option_missing', ['id' => $id]),
                    in_array($option->slug, SoilAssessmentType::RESERVED, true) => __('soil_problem_rules.validation.option_special', ['name' => $name]),
                    ! $option->status => __('soil_problem_rules.validation.option_inactive', ['name' => $name]),
                    isset($seen[$id]) => __('soil_problem_rules.validation.option_repeated', ['name' => $name]),
                    default => null,
                };
                $seen[$id] = true;
                if ($message !== null) {
                    $errors[$key][] = $message;
                }
            }
        }

        return $errors;
    }

    /**
     * A group that contradicts itself is reported on the group; a contradiction across groups on the rule.
     *
     * @param  Collection<int, SoilAssessmentType>  $options
     * @return array<string, list<string>>
     */
    private function satisfiabilityErrors(array $conditions, Collection $options): array
    {
        foreach ($conditions['groups'] as $index => $group) {
            $alone = ['match' => 'all', 'groups' => [$group]];
            if (! $this->canMatch($alone, $options)) {
                return ["conditions.groups.$index" => [$this->neverMatches($alone, $options)]];
            }
        }
        if (! $this->canMatch($conditions, $options)) {
            return ['conditions' => [$this->neverMatches($conditions, $options)]];
        }

        return [];
    }

    /** @param  Collection<int, SoilAssessmentType>  $options */
    private function neverMatches(array $conditions, Collection $options): string
    {
        $categories = collect(SoilProblemRule::conditionOptionIds($conditions))
            ->map(fn (int $id): string => $options->get($id)->assessment_type)
            ->reject(fn (string $category): bool => SoilAssessmentOptions::isMultiple($category))->unique()
            ->sortBy(fn (string $category): int => array_search($category, SoilAssessmentType::CATEGORIES, true))->values();
        $category = $categories->first(fn (string $category): bool => $this->canMatch($conditions, $options, $category)) ?? $categories->first();

        return __('soil_problem_rules.validation.never_matches', ['category' => __('soil_assessment.steps.'.$category)]);
    }

    /** @param  Collection<int, SoilAssessmentType>  $options */
    private function evidenceError(array $conditions, string $evidence, Collection $options): ?string
    {
        $inputType = $this->inputType($conditions);

        return match ($evidence) {
            'reported' => $inputType === 'assessment' && ! $this->hasAnd($conditions) ? null : __('soil_problem_rules.validation.evidence_reported'),
            'suspected' => $inputType !== 'soil_test' ? null : __('soil_problem_rules.validation.evidence_suspected'),
            // Every way to match must include a true lab leaf: with all lab leaves false it must not match.
            'lab_supported' => match (true) {
                $inputType === 'assessment' => __('soil_problem_rules.validation.evidence_lab_needed'),
                $this->canMatch($conditions, $options, labLeaves: false) => __('soil_problem_rules.validation.evidence_lab_path'),
                default => null,
            },
            default => null,
        };
    }

    /**
     * @param  array<string, list<int>>  $choices  option ids per single-select category
     * @return list<array<string, int>> one chosen option per category, every combination
     */
    private function combinations(array $choices): array
    {
        $combinations = [[]];
        foreach ($choices as $category => $ids) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($ids as $id) {
                    $next[] = [...$combination, $category => $id];
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }
}
