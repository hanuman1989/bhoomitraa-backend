<?php

namespace App\Services\SoilProblemRules;

use App\Models\SoilAssessmentType;
use App\Models\SoilProblemRule;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Matches a farmer's Soil Assessment answers against the eligible rules, with three-valued logic:
 * an option is true, false or unknown (null). Read-only; used later by the farmer soil report.
 */
class SoilProblemRuleEvaluator
{
    /** Display precedence when several matched rules give different evidence. */
    private const EVIDENCE_PRECEDENCE = ['lab_supported', 'reported', 'suspected'];

    public function __construct(private RuleReferenceChecker $references) {}

    /**
     * A rule that ends true gives a finding; one that ends unknown is listed in `not_evaluated` with
     * the categories whose answers were missing (skipped, Don't Know, Other or not supplied).
     *
     * @param  array<string, array{state: string, option_ids: list<int>}>  $answers  keyed by category
     * @return array{
     *     findings: list<array{soil_problem_id: int, evidence: string, evidence_all: list<string>, matched_rules: list<array{id: int, version: int, evidence: string}>, supporting_option_ids: list<int>}>,
     *     not_evaluated: list<array{rule_id: int, soil_problem_id: int, missing_categories: list<string>}>
     * }
     */
    public function evaluate(array $answers): array
    {
        $options = SoilAssessmentOptions::catalog()->keyBy('id');
        $truth = $this->truthValues($answers, $options);
        $findings = [];
        $notEvaluated = [];
        foreach ($this->eligibleRules($options) as $rule) {
            $result = $this->result($rule->conditions, fn (array $leaf): ?bool => $leaf['source'] === 'assessment'
                ? $truth[(int) $leaf['soil_assessment_type_id']] ?? null : null);
            if ($result === null) {
                $unknown = array_filter($rule->optionIds(), fn (int $id): bool => ! array_key_exists($id, $truth));
                $categories = collect($unknown)->map(fn (int $id): string => $options->get($id)->assessment_type)->unique()->all();
                $notEvaluated[] = ['rule_id' => $rule->id, 'soil_problem_id' => $rule->soil_problem_id,
                    'missing_categories' => array_values(array_intersect(SoilAssessmentType::CATEGORIES, $categories))];

                continue;
            }
            if ($result === false) {
                continue;
            }
            $finding = $findings[$rule->soil_problem_id] ?? ['soil_problem_id' => $rule->soil_problem_id, 'evidence' => null,
                'evidence_all' => [], 'matched_rules' => [], 'supporting_option_ids' => []];
            $finding['matched_rules'][] = ['id' => $rule->id, 'version' => $rule->version, 'evidence' => $rule->evidence_status];
            $trueIds = array_filter($rule->optionIds(), fn (int $id): bool => ($truth[$id] ?? null) === true);
            $finding['supporting_option_ids'] = array_values(array_unique([...$finding['supporting_option_ids'], ...$trueIds]));
            $findings[$rule->soil_problem_id] = $finding;
        }
        foreach ($findings as &$finding) {
            $evidence = array_column($finding['matched_rules'], 'evidence');
            $finding['evidence_all'] = array_values(array_intersect(self::EVIDENCE_PRECEDENCE, $evidence));
            $finding['evidence'] = $finding['evidence_all'][0];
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
