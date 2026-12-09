<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListSoilProblemRuleRequest;
use App\Http\Requests\Admin\StoreSoilProblemRuleRequest;
use App\Http\Requests\Admin\UpdateSoilProblemRuleRequest;
use App\Http\Resources\Admin\SoilProblemRuleResource;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblemRule;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilProblemRules\RuleReferenceChecker;
use App\Services\SoilProblemRules\SoilProblemRuleCoverageService;
use App\Services\SoilProblemRules\SoilProblemRuleService;
use App\Services\SoilTest\SoilTestClassifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SoilProblemRuleController extends Controller
{
    public function __construct(private SoilProblemRuleService $rules) {}

    public function index(ListSoilProblemRuleRequest $request, RuleReferenceChecker $references): JsonResponse
    {
        $filters = $request->validated();
        $query = SoilProblemRule::query()->with(SoilProblemRuleResource::RELATIONS);
        foreach (['soil_problem_id', 'input_type', 'evidence_status', 'verification_status', 'is_active'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('problem_type', $filters)) {
            $query->whereHas('soilProblem', fn (Builder $problems): Builder => $problems->where('problem_type', $filters['problem_type']));
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->whereHas('soilProblem.translations', fn (Builder $translations): Builder => $translations
                ->whereIn('locale', array_keys(config('languages.supported')))->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
        }
        if (array_key_exists('uses_option_id', $filters) || array_key_exists('needs_attention', $filters)) {
            $query->whereKey($this->idsMatchingConditions(clone $query, $filters, $references));
        }
        $items = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate($filters['per_page'] ?? 15)->appends($filters);

        return response()->json([
            'status' => true, 'data' => SoilProblemRuleResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(), 'total' => $items->total(), 'from' => $items->firstItem(),
                'to' => $items->lastItem(), 'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('soil_problem_rules.messages.listed'),
        ]);
    }

    public function builderOptions(Request $request, SoilProblemRuleCoverageService $coverage): JsonResponse
    {
        $catalog = SoilAssessmentOptions::catalog();
        $usage = $coverage->optionUsage();
        $labels = static fn (array $values, string $group, string $file = 'soil_problem_rules'): array => array_map(static fn (string $value): array => [
            'value' => $value, 'label' => __("$file.$group.$value"), 'label_hi' => __("$file.$group.$value", [], 'hi'),
        ], $values);
        $labStatuses = SoilTestClassifier::ruleStatuses();

        return response()->json([
            'status' => true,
            'data' => [
                'categories' => array_map(fn (string $category): array => [
                    'key' => $category,
                    'label' => __('soil_assessment.steps.'.$category),
                    'label_hi' => __('soil_assessment.steps.'.$category, [], 'hi'),
                    'selection_mode' => SoilAssessmentOptions::isMultiple($category) ? 'multiple' : 'single',
                    'options' => $catalog->where('assessment_type', $category)->values()->map(fn (SoilAssessmentType $option): array => [
                        ...SoilProblemRuleResource::optionSummary($option),
                        'sort_order' => $option->sort_order,
                        'rule_count' => $usage[$option->id] ?? 0,
                    ])->all(),
                ], SoilAssessmentType::CATEGORIES),
                'limits' => config('soil_problem_rules.limits'),
                'matches' => array_map(fn (string $match): array => ['value' => $match, 'label' => __('soil_problem_rules.matches.'.$match),
                    'operator' => $match === 'all' ? 'AND' : 'OR'], SoilProblemRule::MATCHES),
                'condition_sources' => [
                    ['value' => 'assessment', 'label' => __('soil_problem_rules.input_types.assessment'), 'available' => true, 'message' => null],
                    ['value' => 'soil_test', 'label' => __('soil_problem_rules.input_types.soil_test'), 'available' => $labStatuses !== [],
                        'message' => $labStatuses === [] ? __('soil_problem_rules.validation.soil_test_unavailable') : null],
                ],
                // Parameters with an approved standard that has ranges, and the statuses a rule may compare with.
                'soil_test_parameters' => array_map(fn (string $code): array => [
                    'code' => $code,
                    'label' => __("soil_test.parameters.$code.label"),
                    'label_hi' => __("soil_test.parameters.$code.label", [], 'hi'),
                    'statuses' => $labels($labStatuses[$code], 'labels', 'fertilizer_recommendations'),
                ], array_keys($labStatuses)),
                'soil_test_operators' => $labels(['equals'], 'lab_operators'),
                'evidence_statuses' => array_map(fn (array $item): array => [...$item, 'help' => __('soil_problem_rules.evidence_help.'.$item['value'])],
                    $labels(SoilProblemRule::EVIDENCE, 'evidence')),
                'input_types' => $labels(SoilProblemRule::INPUT_TYPES, 'input_types'),
                'verification_statuses' => $labels(SoilProblemRule::VERIFICATION_STATUSES, 'verification_statuses'),
                'lookups' => ['soil_problems' => '/api/admin/soil-problems', 'knowledge_sources' => '/api/admin/knowledge-sources'],
                'can_verify' => $request->user()->can('verify-soil-problem-rules'),
            ],
            'pagination' => null,
            'message' => __('soil_problem_rules.messages.builder_options'),
        ]);
    }

    public function coverage(SoilProblemRuleCoverageService $coverage): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $coverage->report(), 'pagination' => null,
            'message' => __('soil_problem_rules.messages.coverage')]);
    }

    public function store(StoreSoilProblemRuleRequest $request): JsonResponse
    {
        $rule = $this->rules->create($request->validated());

        return response()->json(['status' => true, 'data' => new SoilProblemRuleResource($rule->load(SoilProblemRuleResource::RELATIONS)),
            'pagination' => null, 'message' => __('soil_problem_rules.messages.created')], 201);
    }

    public function show(SoilProblemRule $soilProblemRule): JsonResponse
    {
        $rule = $soilProblemRule->load(SoilProblemRuleResource::RELATIONS);

        return response()->json(['status' => true, 'data' => new SoilProblemRuleResource($rule),
            'pagination' => null, 'message' => __('soil_problem_rules.messages.retrieved')]);
    }

    public function update(UpdateSoilProblemRuleRequest $request, SoilProblemRule $soilProblemRule): JsonResponse
    {
        $rule = $this->rules->update($soilProblemRule, $request->validated());

        return response()->json(['status' => true,
            'data' => new SoilProblemRuleResource($rule->load(SoilProblemRuleResource::RELATIONS)),
            'pagination' => null, 'message' => __('soil_problem_rules.messages.updated')]);
    }

    public function destroy(SoilProblemRule $soilProblemRule): JsonResponse
    {
        $this->rules->delete($soilProblemRule);

        return response()->json(['status' => true, 'data' => null, 'pagination' => null, 'message' => __('soil_problem_rules.messages.deleted')]);
    }

    /**
     * Option use and broken references live inside the JSON conditions, which MariaDB, MySQL and
     * SQLite search differently, so these two filters run in PHP on the matching ids before paging.
     *
     * @param  array<string, mixed>  $filters
     * @return list<int>
     */
    private function idsMatchingConditions(Builder $query, array $filters, RuleReferenceChecker $references): array
    {
        $options = SoilAssessmentOptions::catalog()->keyBy('id');
        $optionIds = array_map('intval', $filters['uses_option_id'] ?? []);

        return $query->get()->filter(function (SoilProblemRule $rule) use ($filters, $optionIds, $options, $references): bool {
            if ($optionIds !== [] && array_intersect($optionIds, $rule->optionIds()) === []) {
                return false;
            }
            if (! array_key_exists('needs_attention', $filters)) {
                return true;
            }
            $attention = $rule->verification_status === 'pending' || (! in_array($rule->verification_status, ['outdated', 'rejected'], true)
                && $references->brokenReferences($rule, $options) !== []);

            return $attention === (bool) $filters['needs_attention'];
        })->modelKeys();
    }
}
