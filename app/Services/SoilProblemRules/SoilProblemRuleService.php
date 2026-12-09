<?php

namespace App\Services\SoilProblemRules;

use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Writes and publication actions for soil problem rules.
 */
class SoilProblemRuleService
{
    private const EDITABLE = ['soil_problem_id', 'conditions', 'evidence_status', 'source_id', 'source_reference'];

    public function __construct(
        private RuleConditionValidator $validator,
        private RuleConditionNormalizer $normalizer,
        private RuleReferenceChecker $references,
    ) {}

    /** @param  array<string, mixed>  $data  validated by StoreSoilProblemRuleRequest */
    public function create(array $data): SoilProblemRule
    {
        return DB::transaction(function () use ($data): SoilProblemRule {
            $rule = new SoilProblemRule;
            $this->fill($rule, $data, true);
            $rule->save();

            return $rule;
        });
    }

    /** @param  array<string, mixed>  $data  validated by UpdateSoilProblemRuleRequest */
    public function update(SoilProblemRule $rule, array $data): SoilProblemRule
    {
        return DB::transaction(function () use ($rule, $data): SoilProblemRule {
            $current = $this->locked($rule);
            $data = [...$current->only(self::EDITABLE), ...Arr::only($data, self::EDITABLE)];
            $this->fill($current, $data, false);
            if ($current->verification_status !== 'verified') {
                $current->verification_status = 'pending';
                $current->is_active = false;
            }
            $current->save();

            return $current;
        });
    }

    public function activate(SoilProblemRule $rule): SoilProblemRule
    {
        return DB::transaction(function () use ($rule): SoilProblemRule {
            $current = $this->locked($rule);
            if ($current->verification_status !== 'verified') {
                throw ValidationException::withMessages(['is_active' => [__('soil_problem_rules.validation.activate_verified')]]);
            }
            $reasons = $this->references->brokenReferences($current, SoilAssessmentOptions::catalog()->keyBy('id'));
            if ($reasons !== []) {
                throw ValidationException::withMessages(['is_active' => $reasons]);
            }
            if ($current->is_active) {
                return $current;
            }
            $current->is_active = true;
            $current->save();

            return $current;
        });
    }

    public function deactivate(SoilProblemRule $rule): SoilProblemRule
    {
        return DB::transaction(function () use ($rule): SoilProblemRule {
            $current = $this->locked($rule);
            if ($current->is_active) {
                $current->is_active = false;
                $current->save();
            }

            return $current;
        });
    }

    /** Verify and reject decide a pending rule; outdated retires a verified one. */
    public function setVerification(SoilProblemRule $rule, string $status, ?string $reason): SoilProblemRule
    {
        return DB::transaction(function () use ($rule, $status, $reason): SoilProblemRule {
            $current = $this->locked($rule);
            $from = $status === 'outdated' ? 'verified' : 'pending';
            if ($current->verification_status !== $from) {
                throw ValidationException::withMessages(['status' => [__('soil_problem_rules.validation.transition_'.$status)]]);
            }
            if ($status === 'rejected' && blank($reason)) {
                throw ValidationException::withMessages(['reason' => [__('soil_problem_rules.validation.reason_required')]]);
            }
            $this->changeStatus($current, $status, $reason);

            return $current;
        });
    }

    public function delete(SoilProblemRule $rule): void
    {
        DB::transaction(function () use ($rule): void {
            $this->locked($rule)->delete();
        });
    }

    /**
     * Each rule is changed in its own transaction, so one failure never undoes the others.
     *
     * @param  list<int>  $ids
     * @return list<array{id: int, ok: bool, message: string}>
     */
    public function bulk(string $action, array $ids, ?string $reason): array
    {
        $rules = SoilProblemRule::query()->whereKey($ids)->get()->keyBy('id');

        return array_map(function (int $id) use ($rules, $action, $reason): array {
            $rule = $rules->get($id);
            if ($rule === null) {
                return ['id' => $id, 'ok' => false, 'message' => __('soil_problem_rules.bulk.not_found')];
            }
            try {
                match ($action) {
                    'verify' => $this->setVerification($rule, 'verified', null),
                    'outdated' => $this->setVerification($rule, 'outdated', $reason),
                    'activate' => $this->activate($rule),
                    'deactivate' => $this->deactivate($rule),
                };
            } catch (ValidationException $exception) {
                return ['id' => $id, 'ok' => false, 'message' => collect($exception->errors())->flatten()->first()];
            } catch (HttpExceptionInterface $exception) {
                return ['id' => $id, 'ok' => false, 'message' => $exception->getMessage()];
            }

            return ['id' => $id, 'ok' => true, 'message' => __('soil_problem_rules.bulk.'.$action)];
        }, $ids);
    }

    /**
     * Validated payload to model, with a duplicate check under a lock on the soil problem so two
     * admins cannot save the same rule at once.
     *
     * @param  array<string, mixed>  $data
     */
    private function fill(SoilProblemRule $rule, array $data, bool $checkDuplicates): void
    {
        $conditions = $this->normalizer->forStorage($data['conditions']);
        SoilProblem::query()->lockForUpdate()->findOrFail($data['soil_problem_id']);
        if ($checkDuplicates) {
            $signature = $this->normalizer->signature($conditions);
            $duplicate = SoilProblemRule::query()->where('soil_problem_id', $data['soil_problem_id'])
                ->where(fn ($query) => $query->where('verification_status', 'pending')
                    ->orWhere(fn ($query) => $query->where('verification_status', 'verified')->where('is_active', true)))
                ->orderBy('id')->get(['id', 'conditions'])
                ->first(fn (SoilProblemRule $other): bool => $this->normalizer->signature($other->conditions) === $signature);
            if ($duplicate !== null) {
                throw ValidationException::withMessages(['conditions' => [__('soil_problem_rules.validation.duplicate', ['id' => $duplicate->id])]]);
            }
        }
        $rule->fill(Arr::only($data, ['soil_problem_id', 'evidence_status', 'source_id', 'source_reference']));
        $rule->conditions = $conditions;
        $rule->input_type = $this->validator->inputType($conditions);
    }

    private function changeStatus(SoilProblemRule $rule, string $status, ?string $reason): void
    {
        $context = ['soil_problem_rule_id' => $rule->id, 'admin_user_id' => auth()->id(),
            'from' => $rule->verification_status, 'to' => $status, 'reason' => $reason];
        $rule->verification_status = $status;
        if ($status !== 'verified') {
            $rule->is_active = false;
        }
        $rule->save();
        DB::afterCommit(fn () => Log::info('Soil problem rule verification changed.', $context));
    }

    private function locked(SoilProblemRule $rule): SoilProblemRule
    {
        return SoilProblemRule::query()->lockForUpdate()->with(['soilProblem.translations', 'source'])->findOrFail($rule->id);
    }
}
