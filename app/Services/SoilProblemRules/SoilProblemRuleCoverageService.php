<?php

namespace App\Services\SoilProblemRules;

use App\Http\Resources\Admin\SoilProblemRuleResource;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use App\Models\SoilProblemTreatment;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** The Coverage tab: where the rule set still leaves farmers without a finding or an action. */
class SoilProblemRuleCoverageService
{
    public function __construct(private RuleReferenceChecker $references) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $options = SoilAssessmentOptions::catalog()->keyBy('id');
        $rules = SoilProblemRule::query()->where('verification_status', '!=', 'outdated')
            ->with(SoilProblemRuleResource::RELATIONS)->orderBy('created_at')->orderBy('id')->get();
        $covered = $rules->filter(fn (SoilProblemRule $rule): bool => $this->references->isEligible($rule, $options))->pluck('soil_problem_id')->unique();
        $problems = SoilProblem::query()->where('verification_status', 'verified')->where('is_active', true)
            ->with('translations')->orderBy('sort_order')->orderBy('id')->get();

        $withoutRule = $problems->reject(fn (SoilProblem $problem): bool => $covered->contains($problem->id))->map(fn (SoilProblem $problem): array => [
            ...SoilProblemRuleResource::problemSummary($problem),
            'pending_rule_count' => $rules->where('soil_problem_id', $problem->id)->where('verification_status', 'pending')->count(),
        ])->values()->all();
        $withoutAction = $this->findingsWithoutAction($problems->filter(fn (SoilProblem $problem): bool => $covered->contains($problem->id)));
        $waiting = $rules->where('verification_status', 'pending')->values();
        $broken = $rules->where('verification_status', '!=', 'rejected')
            ->filter(fn (SoilProblemRule $rule): bool => $this->references->brokenReferences($rule, $options) !== [])->values();
        $used = $rules->flatMap(fn (SoilProblemRule $rule): array => $rule->optionIds())->unique();
        $unused = $options->filter(fn (SoilAssessmentType $option): bool => $option->status
            && ! in_array($option->slug, SoilAssessmentType::RESERVED, true) && ! $used->contains($option->id))
            ->sortBy(fn (SoilAssessmentType $option): array => [array_search($option->assessment_type, SoilAssessmentType::CATEGORIES, true), $option->sort_order, $option->id])
            ->map(fn (SoilAssessmentType $option): array => SoilProblemRuleResource::optionSummary($option))->values()->all();

        $counts = [
            'problems_without_active_rule' => count($withoutRule),
            'findings_without_action' => count($withoutAction['items']),
            'waiting_verification' => $waiting->count(),
            'broken_references' => $broken->count(),
            'unused_options' => count($unused),
        ];

        return [
            'problems_without_active_rule' => $withoutRule,
            'findings_without_action' => $withoutAction,
            'waiting_verification' => SoilProblemRuleResource::collection($waiting)->resolve(request()),
            'broken_references' => SoilProblemRuleResource::collection($broken)->resolve(request()),
            'unused_options' => $unused,
            'counts' => $counts,
            'total_gaps' => $counts['problems_without_active_rule'] + $counts['findings_without_action']
                + $counts['waiting_verification'] + $counts['broken_references'],
        ];
    }

    /**
     * How many rules (any status except outdated) use each option.
     *
     * @return array<int, int>
     */
    public function optionUsage(): array
    {
        $counts = [];
        foreach (SoilProblemRule::query()->where('verification_status', '!=', 'outdated')->pluck('conditions') as $conditions) {
            foreach (array_unique(SoilProblemRule::conditionOptionIds($conditions)) as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Problems a farmer can be told about but not helped with: no verified, active mapping to a
     * published treatment. Unavailable until the treatment mapping table exists.
     *
     * @param  Collection<int, SoilProblem>  $problems  problems with an eligible rule
     * @return array{available: bool, items: list<array<string, mixed>>}
     */
    private function findingsWithoutAction(Collection $problems): array
    {
        if (! Schema::hasTable('soil_problem_treatments')) {
            return ['available' => false, 'items' => []];
        }
        $mapped = SoilProblemTreatment::query()->where('verification_status', 'verified')->where('is_active', true)
            ->whereHas('soilTreatment', fn (Builder $treatments): Builder => $treatments->published())
            ->distinct()->pluck('soil_problem_id');

        return ['available' => true, 'items' => $problems->reject(fn (SoilProblem $problem): bool => $mapped->contains($problem->id))
            ->map(fn (SoilProblem $problem): array => SoilProblemRuleResource::problemSummary($problem))->values()->all()];
    }
}
