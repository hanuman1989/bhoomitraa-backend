<?php

namespace App\Services\SoilProblemRules;

use App\Models\SoilAssessmentType;
use App\Models\SoilProblemRule;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Matches a farmer's evidence against the eligible rules with three-valued logic: a condition is
 * true, false or unknown (null). Assessment conditions read the saved answers; soil-test conditions
 * read the classified lab statuses (a lab value that could not be classified is unknown).
 * Read-only; used by the Soil Report.
 */
class SoilProblemRuleEvaluator
{
    /** Display precedence when several matched rules give different evidence. */
    private const EVIDENCE_PRECEDENCE = ['lab_supported', 'reported', 'suspected'];

    /** A finding without lab support whose every soil-test rule the soil test proved false: kept, to be confirmed. */
    public const REQUIRES_CONFIRMATION = 'requires_confirmation';

    public function __construct(private RuleReferenceChecker $references) {}

    /**
     * A rule that ends true gives a finding, one per problem with every matched rule; one that ends
     * unknown is listed in `not_evaluated` with the categories and lab parameters it was missing.
     * A soil test never removes a finding: when every soil-test rule of a problem without lab support
     * is proved false by classified, confirmed values, the finding stays with the evidence
     * `requires_confirmation` and the values that disagree (`contradicting_lab`). Untested or
     * unclassified values are unknown, never evidence against a problem.
     *
     * @param  array<string, array{state: string, option_ids: list<int>}>  $answers  keyed by category
     * @param  array<string, array{status: string, standard_code: string}>  $labStatuses  classified lab results keyed by parameter code
     * @return array{
     *     findings: list<array<string, mixed>>,
     *     not_evaluated: list<array{rule_id: int, soil_problem_id: int, missing_categories: list<string>, missing_parameters: list<string>}>
     * }
     */
    public function evaluate(array $answers, array $labStatuses = []): array
    {
        $options = SoilAssessmentOptions::catalog()->keyBy('id');
        $truth = $this->truthValues($answers, $options);
        $leafValue = fn (array $leaf): ?bool => $leaf['source'] === 'assessment'
            ? $truth[(int) $leaf['soil_assessment_type_id']] ?? null
            : $this->labValue($leaf, $labStatuses);
        $findings = [];
        $notEvaluated = [];
        $labRules = [];
        foreach ($this->eligibleRules($options) as $rule) {
            $result = $this->result($rule->conditions, $leafValue);
            if ($rule->labConditions() !== []) {
                $labRules[$rule->soil_problem_id][] = ['rule' => $rule, 'proved_false' => $this->provedFalseByLab($rule, $result, $leafValue)];
            }
            if ($result === null) {
                $notEvaluated[] = $this->notEvaluated($rule, $truth, $labStatuses, $options);

                continue;
            }
            if ($result === true) {
                $findings[$rule->soil_problem_id] = $this->addRule($findings[$rule->soil_problem_id] ?? null, $rule, $leafValue, $truth, $labStatuses);
            }
        }

        foreach ($findings as $problemId => &$finding) {
            $evidence = array_column($finding['matched_rules'], 'evidence');
            $finding['evidence_all'] = array_values(array_intersect(self::EVIDENCE_PRECEDENCE, $evidence));
            $finding['evidence'] = $finding['evidence_all'][0];
            $labRulesOfProblem = $labRules[$problemId] ?? [];
            $labSaysNo = $labRulesOfProblem !== [] && ! in_array(false, array_column($labRulesOfProblem, 'proved_false'), true);
            if ($labSaysNo && $finding['evidence'] !== 'lab_supported') {
                $finding['evidence'] = self::REQUIRES_CONFIRMATION;
                $finding['contradicting_lab'] = $this->contradictingLab(array_column($labRulesOfProblem, 'rule'), $labStatuses);
            }
        }
        unset($finding);

        return ['findings' => array_values($findings), 'not_evaluated' => $notEvaluated];
    }

    /**
     * The rule's value for the given leaf values: true, false or null when unknown.
     *
     * @param  array<string, mixed>  $conditions
     * @param  callable(array<string, mixed>): ?bool  $leafValue
     */
    public function result(array $conditions, callable $leafValue): ?bool
    {
        $groups = array_map(fn (array $group): ?bool => $this->combine($group['match'], array_map($leafValue, $group['conditions'])), $conditions['groups']);

        return $this->combine($conditions['match'], $groups);
    }

    /**
     * All: false if any is false, true if all are true, otherwise unknown.
     * Any: true if any is true, false if all are false, otherwise unknown.
     *
     * @param  list<?bool>  $values
     */
    public function combine(string $match, array $values): ?bool
    {
        $decisive = $match === 'all' ? false : true;
        if (in_array($decisive, $values, true)) {
            return $decisive;
        }

        return in_array(null, $values, true) ? null : ! $decisive;
    }

    /**
     * Each answered category's option values. Single-select: the chosen option is true and the rest
     * false; Other or Don't Know leaves the category unknown. Soil Problems (multi-select): chosen
     * options are true and the rest false, also next to Other; No Problem makes all false; Don't Know
     * leaves it unknown. A skipped category is unknown. Unknown options are left out.
     *
     * @param  array<string, array{state: string, option_ids: list<int>}>  $answers
     * @param  Collection<int, SoilAssessmentType>  $options  keyed by id
     * @return array<int, bool>
     */
    public function truthValues(array $answers, Collection $options): array
    {
        $truth = [];
        foreach ($answers as $category => $answer) {
            $ids = array_map('intval', $answer['option_ids'] ?? []);
            $chosen = $options->filter(fn (SoilAssessmentType $option, int $id): bool => $option->assessment_type === $category && in_array($id, $ids, true));
            $slugs = $chosen->pluck('slug')->all();
            $known = ($answer['state'] ?? null) === 'answered' && $chosen->isNotEmpty() && ! in_array('unknown', $slugs, true)
                && (SoilAssessmentOptions::isMultiple($category) || ! in_array('other', $slugs, true));
            if (! $known) {
                continue;
            }
            $noProblem = in_array('no_problem', $slugs, true);
            $real = $options->where('assessment_type', $category)
                ->reject(fn (SoilAssessmentType $option): bool => in_array($option->slug, SoilAssessmentType::RESERVED, true));
            foreach ($real->keys() as $id) {
                $truth[$id] = ! $noProblem && $chosen->has($id);
            }
        }

        return $truth;
    }

    /**
     * A soil-test condition is true when the classified status equals its value, false for another
     * status and unknown when the parameter was not tested or could not be classified.
     *
     * @param  array<string, mixed>  $leaf
     * @param  array<string, array{status: string, standard_code: string}>  $labStatuses
     */
    private function labValue(array $leaf, array $labStatuses): ?bool
    {
        $status = $labStatuses[$leaf['parameter_code'] ?? '']['status'] ?? null;

        return $status === null ? null : $status === $leaf['value'];
    }

    /**
     * False because of the soil test: the rule is false, but would not be false if the lab values
     * were unknown. A rule that is false only because of the farmer's answers does not count.
     *
     * @param  callable(array<string, mixed>): ?bool  $leafValue
     */
    private function provedFalseByLab(SoilProblemRule $rule, ?bool $result, callable $leafValue): bool
    {
        if ($result !== false) {
            return false;
        }

        return $this->result($rule->conditions, fn (array $leaf): ?bool => $leaf['source'] === 'soil_test' ? null : $leafValue($leaf)) !== false;
    }

    /**
     * Adds a true rule to its problem's finding. A rule saved as lab supported counts as lab supported
     * only when one of its soil-test conditions is true inside a condition group that holds, so an
     * assessment-only match in another "any" group never makes a finding lab supported.
     *
     * @param  array<string, mixed>|null  $finding
     * @param  callable(array<string, mixed>): ?bool  $leafValue
     * @param  array<int, bool>  $truth
     * @param  array<string, array{status: string, standard_code: string}>  $labStatuses
     * @return array<string, mixed>
     */
    private function addRule(?array $finding, SoilProblemRule $rule, callable $leafValue, array $truth, array $labStatuses): array
    {
        $finding ??= ['soil_problem_id' => $rule->soil_problem_id, 'evidence' => null, 'evidence_all' => [], 'matched_rules' => [],
            'supporting_option_ids' => [], 'supporting_lab' => [], 'contradicting_lab' => [], 'sources' => []];
        $trueIds = array_values(array_filter($rule->optionIds(), fn (int $id): bool => ($truth[$id] ?? null) === true));
        $holdingGroups = array_filter($rule->conditions['groups'], fn (array $group): bool => $this->combine($group['match'], array_map($leafValue, $group['conditions'])) === true);
        $trueLab = array_values(array_filter(array_merge([], ...array_column($holdingGroups, 'conditions')),
            fn (array $leaf): bool => $leaf['source'] === 'soil_test' && $this->labValue($leaf, $labStatuses) === true));
        $evidence = $rule->evidence_status === 'lab_supported' && $trueLab === [] ? 'suspected' : $rule->evidence_status;

        $finding['matched_rules'][] = ['id' => $rule->id, 'version' => $rule->version, 'evidence' => $evidence];
        $finding['supporting_option_ids'] = array_values(array_unique([...$finding['supporting_option_ids'], ...$trueIds]));
        foreach ($trueLab as $leaf) {
            $finding['supporting_lab'][$leaf['parameter_code']] = ['parameter_code' => $leaf['parameter_code'],
                'status' => $leaf['value'], 'standard_code' => $labStatuses[$leaf['parameter_code']]['standard_code']];
        }
        $finding['sources'] = array_values(array_unique([...$finding['sources'],
            ...($trueIds === [] ? [] : ['assessment']), ...($trueLab === [] ? [] : ['soil_test'])]));
        ksort($finding['supporting_lab']);
        $finding['supporting_lab'] = array_values($finding['supporting_lab']);

        return $finding;
    }

    /**
     * The classified values the problem's soil-test rules compared and found different, once per parameter.
     *
     * @param  list<SoilProblemRule>  $rules
     * @param  array<string, array{status: string, standard_code: string}>  $labStatuses
     * @return list<array{parameter_code: string, status: string, standard_code: string, expected: list<string>}>
     */
    private function contradictingLab(array $rules, array $labStatuses): array
    {
        $values = [];
        foreach ($rules as $rule) {
            foreach ($rule->labConditions() as $leaf) {
                if ($this->labValue($leaf, $labStatuses) === false) {
                    $code = $leaf['parameter_code'];
                    $values[$code] ??= ['parameter_code' => $code, ...$labStatuses[$code], 'expected' => []];
                    $values[$code]['expected'] = array_values(array_unique([...$values[$code]['expected'], $leaf['value']]));
                }
            }
        }
        ksort($values);

        return array_values($values);
    }

    /**
     * @param  array<int, bool>  $truth
     * @param  array<string, array{status: string, standard_code: string}>  $labStatuses
     * @param  Collection<int, SoilAssessmentType>  $options
     * @return array{rule_id: int, soil_problem_id: int, missing_categories: list<string>, missing_parameters: list<string>}
     */
    private function notEvaluated(SoilProblemRule $rule, array $truth, array $labStatuses, Collection $options): array
    {
        $unknown = array_filter($rule->optionIds(), fn (int $id): bool => ! array_key_exists($id, $truth));
        $categories = collect($unknown)->map(fn (int $id): string => $options->get($id)->assessment_type)->unique()->all();
        $parameters = array_unique(array_filter(array_column($rule->labConditions(), 'parameter_code'),
            fn (string $code): bool => ! isset($labStatuses[$code])));

        return ['rule_id' => $rule->id, 'soil_problem_id' => $rule->soil_problem_id,
            'missing_categories' => array_values(array_intersect(SoilAssessmentType::CATEGORIES, $categories)),
            'missing_parameters' => array_values($parameters)];
    }

    /**
     * @param  Collection<int, SoilAssessmentType>  $options
     * @return Collection<int, SoilProblemRule>
     */
    private function eligibleRules(Collection $options): Collection
    {
        return SoilProblemRule::query()->where('verification_status', 'verified')->where('is_active', true)
            ->whereHas('soilProblem', fn (Builder $problems): Builder => $problems->where('verification_status', 'verified')->where('is_active', true))
            ->with(['soilProblem', 'source'])->orderBy('id')->get()
            ->filter(fn (SoilProblemRule $rule): bool => $this->references->isEligible($rule, $options))->values();
    }
}
