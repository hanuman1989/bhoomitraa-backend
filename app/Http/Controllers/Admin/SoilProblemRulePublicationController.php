<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkSoilProblemRuleRequest;
use App\Http\Requests\Admin\UpdateSoilProblemRuleActivationRequest;
use App\Http\Requests\Admin\UpdateSoilProblemRuleVerificationRequest;
use App\Http\Resources\Admin\SoilProblemRuleResource;
use App\Models\SoilProblemRule;
use App\Services\SoilProblemRules\SoilProblemRuleRevisionService;
use Illuminate\Http\JsonResponse;

/** Reviewer actions: verification, activation and bulk publication. */
class SoilProblemRulePublicationController extends Controller
{
    public function __construct(private SoilProblemRuleRevisionService $rules) {}

    public function verification(UpdateSoilProblemRuleVerificationRequest $request, SoilProblemRule $soilProblemRule): JsonResponse
    {
        $status = $request->validated('status');
        $rule = $this->rules->setVerification($soilProblemRule, $status, $request->validated('reason'));

        return response()->json(['status' => true, 'data' => new SoilProblemRuleResource($rule->load(SoilProblemRuleResource::RELATIONS)),
            'pagination' => null, 'message' => __('soil_problem_rules.messages.'.$status)]);
    }

    public function activation(UpdateSoilProblemRuleActivationRequest $request, SoilProblemRule $soilProblemRule): JsonResponse
    {
        $active = $request->boolean('is_active');
        $rule = $active ? $this->rules->activate($soilProblemRule) : $this->rules->deactivate($soilProblemRule);

        return response()->json(['status' => true, 'data' => new SoilProblemRuleResource($rule->load(SoilProblemRuleResource::RELATIONS)),
            'pagination' => null, 'message' => __('soil_problem_rules.messages.'.($active ? 'activated' : 'deactivated'))]);
    }

    public function bulk(BulkSoilProblemRuleRequest $request): JsonResponse
    {
        $data = $request->validated();
        $results = $this->rules->bulk($data['action'], array_map('intval', $data['ids']), $data['reason'] ?? null);
        $succeeded = count(array_filter($results, fn (array $result): bool => $result['ok']));
        $totals = ['requested' => count($results), 'succeeded' => $succeeded, 'failed' => count($results) - $succeeded];

        return response()->json(['status' => true, 'data' => ['action' => $data['action'], 'results' => $results, 'totals' => $totals],
            'pagination' => null, 'message' => __('soil_problem_rules.messages.bulk', $totals)]);
    }
}
