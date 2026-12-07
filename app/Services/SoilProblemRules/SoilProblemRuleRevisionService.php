<?php

namespace App\Services\SoilProblemRules;

use App\Exceptions\SmartActionConflictException;
use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Writes for soil problem rules. A verified rule is never edited in place: its changes wait as a new
 * pending revision while it keeps serving farmers, and activating that revision retires it.
 */
class SoilProblemRuleRevisionService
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
            $this->fill($rule, $data, []);
            $rule->saveVersion();

            return $rule;
        });
    }

    /**
     * Pending and rejected rules change in place and return to pending. A verified rule gets a new
     * pending revision instead. Outdated rules are read-only.
     *
     * @param  array<string, mixed>  $data  validated by UpdateSoilProblemRuleRequest
     * @return array{0: SoilProblemRule, 1: string} the saved rule and "updated" or "revision_created"
     */
    public function update(SoilProblemRule $rule, array $data): array
    {
        return DB::transaction(function () use ($rule, $data): array {
            $current = $this->locked($rule);
            if (! $this->isVersion($current, $data['updated_at'])) {
                throw new SmartActionConflictException('stale_revision', __('soil_problem_rules.conflicts.stale'));
            }
            if ($current->verification_status === 'outdated') {
                throw new SmartActionConflictException('read_only', __('soil_problem_rules.conflicts.outdated'));
            }
            $data = [...$current->only(self::EDITABLE), ...Arr::only($data, self::EDITABLE)];
            $lineageFixed = $current->verification_status === 'verified' || $current->previous_rule_id !== null;
            if ($lineageFixed && (int) $data['soil_problem_id'] !== $current->soil_problem_id) {
                throw ValidationException::withMessages(['soil_problem_id' => [__('soil_problem_rules.validation.problem_fixed')]]);
            }
            if ($current->verification_status !== 'verified') {
                $this->fill($current, $data, array_values(array_filter([$current->id, $current->previous_rule_id])));
                $current->verification_status = 'pending';
                $current->is_active = false;
                $current->saveVersion();

                return [$current, 'updated'];
            }
            $open = SoilProblemRule::query()->where('previous_rule_id', $current->id)->value('id');
            if ($open !== null) {
                throw new SmartActionConflictException('open_revision', __('soil_problem_rules.conflicts.open_revision', ['id' => $open]));
            }
            $revision = new SoilProblemRule;
            $revision->version = $current->version + 1;
            $revision->previous_rule_id = $current->id;
            $this->fill($revision, $data, [$current->id]);
            $revision->saveVersion();

            return [$revision, 'revision_created'];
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
            $current->saveVersion();
            // One active row per lineage: every verified earlier version is retired.
            $ancestorId = $current->previous_rule_id;
            while ($ancestorId !== null) {
                $ancestor = SoilProblemRule::query()->lockForUpdate()->findOrFail($ancestorId);
                if ($ancestor->verification_status === 'verified') {
                    $this->changeStatus($ancestor, 'outdated', __('soil_problem_rules.messages.superseded', ['id' => $current->id]));
                }
                $ancestorId = $ancestor->previous_rule_id;
            }

            return $current;
        });
    }

    public function deactivate(SoilProblemRule $rule): SoilProblemRule
    {
        return DB::transaction(function () use ($rule): SoilProblemRule {
            $current = $this->locked($rule);
            if ($current->is_active) {
                $current->is_active = false;
                $current->saveVersion();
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
            $current = $this->locked($rule);
            if (! in_array($current->verification_status, ['pending', 'rejected'], true)) {
                throw new SmartActionConflictException('delete_not_allowed', __('soil_problem_rules.conflicts.delete'));
            }
            $current->delete();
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
     * Every version of the rule, oldest first.
     *
     * @return Collection<int, SoilProblemRule>
     */
    public function lineage(SoilProblemRule $rule): Collection
    {
        $columns = ['id', 'version', 'previous_rule_id', 'verification_status', 'is_active', 'created_at', 'updated_at'];
        $versions = collect([$rule]);
        $earlierId = $rule->previous_rule_id;
        while ($earlierId !== null) {
            $earlier = SoilProblemRule::query()->findOrFail($earlierId, $columns);
            $versions->prepend($earlier);
            $earlierId = $earlier->previous_rule_id;
        }
        $later = SoilProblemRule::query()->where('previous_rule_id', $rule->id)->first($columns);
        while ($later !== null) {
            $versions->push($later);
            $later = SoilProblemRule::query()->where('previous_rule_id', $later->id)->first($columns);
        }

        return $versions->values();
    }

    /**
     * Validated payload to model, with a duplicate check under a lock on the soil problem so two
     * admins cannot save the same rule at once.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $excludedIds  the rule itself and its predecessor
     */
    private function fill(SoilProblemRule $rule, array $data, array $excludedIds): void
    {
        $conditions = $this->normalizer->forStorage($data['conditions']);
        SoilProblem::query()->lockForUpdate()->findOrFail($data['soil_problem_id']);
        $signature = $this->normalizer->signature($conditions);
        $duplicate = SoilProblemRule::query()->where('soil_problem_id', $data['soil_problem_id'])->whereKeyNot($excludedIds)
            ->where(fn ($query) => $query->where('verification_status', 'pending')
                ->orWhere(fn ($query) => $query->where('verification_status', 'verified')->where('is_active', true)))
            ->orderBy('id')->get(['id', 'conditions'])
            ->first(fn (SoilProblemRule $other): bool => $this->normalizer->signature($other->conditions) === $signature);
        if ($duplicate !== null) {
            throw ValidationException::withMessages(['conditions' => [__('soil_problem_rules.validation.duplicate', ['id' => $duplicate->id])]]);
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
        $rule->saveVersion();
        DB::afterCommit(fn () => Log::info('Soil problem rule verification changed.', $context));
    }

    private function locked(SoilProblemRule $rule): SoilProblemRule
    {
        return SoilProblemRule::query()->lockForUpdate()->with(['soilProblem.translations', 'source'])->findOrFail($rule->id);
    }

    /** The client sends back the updated_at it loaded; another save in between means it is stale. */
    private function isVersion(SoilProblemRule $rule, string $loaded): bool
    {
        $format = 'Y-m-d H:i:s.u';

        return CarbonImmutable::instance($rule->updated_at)->utc()->format($format) === CarbonImmutable::parse($loaded)->utc()->format($format);
    }
}
