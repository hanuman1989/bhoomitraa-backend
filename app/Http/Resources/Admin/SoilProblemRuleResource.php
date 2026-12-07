<?php

namespace App\Http\Resources\Admin;

use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilAssessment\SoilAssessmentTypeManager;
use App\Services\SoilProblemManager;
use App\Services\SoilProblemRules\RuleExpressionFormatter;
use App\Services\SoilProblemRules\RuleReferenceChecker;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** @mixin SoilProblemRule */
class SoilProblemRuleResource extends JsonResource
{
    /** Relations every response needs; load them to avoid N+1 queries. */
    public const RELATIONS = ['soilProblem.translations', 'source', 'nextRevision:id,previous_rule_id'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $options = SoilAssessmentOptions::catalog()->keyBy('id');
        $canManage = (bool) $request->user()?->can('manage-soil-problem-rules');
        $canVerify = (bool) $request->user()?->can('verify-soil-problem-rules');
        $status = $this->verification_status;
        $revisionId = $this->relationLoaded('nextRevision') ? $this->nextRevision?->id : null;

        return [
            'id' => $this->id,
            'version' => $this->version,
            'previous_rule_id' => $this->previous_rule_id,
            'next_revision_id' => $revisionId,
            'soil_problem' => self::problemSummary($this->soilProblem),
            'input_type' => $this->input_type,
            'input_type_label' => __('soil_problem_rules.input_types.'.$this->input_type),
            'conditions' => $this->conditions,
            'groups' => array_map(fn (array $group): array => [
                'match' => $group['match'],
                'conditions' => array_map(fn (array $leaf): array => $this->leaf($leaf, $options), $group['conditions']),
            ], $this->conditions['groups']),
            'expression' => app(RuleExpressionFormatter::class)->format($this->conditions, $options),
            'evidence_status' => $this->evidence_status,
            'evidence_label' => __('soil_problem_rules.evidence.'.$this->evidence_status),
            'evidence_label_hi' => __('soil_problem_rules.evidence.'.$this->evidence_status, [], 'hi'),
            'source' => $this->source === null ? null : ['id' => $this->source->id, 'title' => $this->source->title,
                'verification_status' => $this->source->verification_status, 'is_active' => $this->source->is_active],
            'source_reference' => $this->source_reference,
            'verification_status' => $status,
            'verification_label' => __('soil_problem_rules.verification_statuses.'.$status),
            'is_active' => $this->is_active,
            'warnings' => app(RuleReferenceChecker::class)->brokenReferences($this->resource, $options),
            'permissions' => [
                'can_edit' => $canManage && $status !== 'outdated' && ! ($status === 'verified' && $revisionId !== null),
                'can_delete' => $canManage && in_array($status, ['pending', 'rejected'], true),
                'can_verify' => $canVerify && $status === 'pending',
                'can_activate' => $canVerify && $status === 'verified' && ! $this->is_active,
                'can_deactivate' => $canVerify && $this->is_active,
                'can_mark_outdated' => $canVerify && $status === 'verified',
            ],
            'revisions' => $this->whenLoaded('revisions', fn (): array => $this->revisions->map(fn (SoilProblemRule $revision): array => [
                'id' => $revision->id, 'version' => $revision->version, 'verification_status' => $revision->verification_status,
                'verification_label' => __('soil_problem_rules.verification_statuses.'.$revision->verification_status),
                'is_active' => $revision->is_active, 'is_current' => $revision->id === $this->id,
                'created_at' => $revision->created_at?->toISOString(), 'updated_at' => $revision->updated_at?->toISOString(),
            ])->all()),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public static function problemSummary(SoilProblem $problem): array
    {
        return [
            'id' => $problem->id,
            'name' => $problem->translation('en')?->name,
            'name_hi' => $problem->translation('hi')?->name,
            'type' => $problem->problem_type,
            'type_label' => __('soil_problems.problem_types.'.$problem->problem_type),
            'image_url' => app(SoilProblemManager::class)->imageUrl($problem->image),
            'verification_status' => $problem->verification_status,
            'is_active' => $problem->is_active,
        ];
    }

    /** @return array<string, mixed> */
    public static function optionSummary(SoilAssessmentType $option): array
    {
        return [
            'id' => $option->id,
            'key' => $option->slug,
            'category_key' => $option->assessment_type,
            'category_label' => __('soil_assessment.steps.'.$option->assessment_type),
            'name' => $option->translation('en')?->title,
            'name_hi' => $option->translation('hi')?->title,
            'image_url' => app(SoilAssessmentTypeManager::class)->imageUrl($option->image),
            'is_special' => in_array($option->slug, SoilAssessmentType::RESERVED, true),
            'is_active' => $option->status,
        ];
    }

    /**
     * @param  array<string, mixed>  $leaf
     * @param  Collection<int, SoilAssessmentType>  $options
     * @return array<string, mixed>
     */
    private function leaf(array $leaf, Collection $options): array
    {
        if ($leaf['source'] !== 'assessment') {
            return $leaf;
        }
        $option = $options->get((int) $leaf['soil_assessment_type_id']);
        $summary = $option === null ? ['key' => null, 'category_key' => null, 'category_label' => null, 'name' => null,
            'name_hi' => null, 'image_url' => null, 'is_special' => false, 'is_active' => false] : self::optionSummary($option);
        unset($summary['id']);

        return ['source' => 'assessment', 'soil_assessment_type_id' => (int) $leaf['soil_assessment_type_id'], ...$summary, 'is_missing' => $option === null];
    }
}
