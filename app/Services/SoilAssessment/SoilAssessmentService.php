<?php

namespace App\Services\SoilAssessment;

use App\Models\FarmerSoilAssessment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SoilAssessmentService
{
    public function __construct(private SoilAssessmentContextResolver $contexts) {}

    /** Latest known answer per category; drafts and Unknown never supply reusable observations. */
    public function previousAnswers(SoilAssessmentContext $context, ?FarmerSoilAssessment $draft = null): array
    {
        $found = [];
        $query = $this->newestFirst($context)->when($draft !== null, fn (Builder $query): Builder => $query
            ->where('assessed_at', '<=', $draft->created_at->format('Y-m-d H:i:s.u'))->where('id', '<', $draft->id));
        foreach ($query->lazy(25) as $assessment) {
            if (! $context->isApplicable($assessment)) {
                continue;
            }
            foreach ($assessment->answers() as $field => $answer) {
                if (! isset($found[$field]) && $answer !== null && ! SoilAssessmentOptions::isUnknown($answer)) {
                    $found[$field] = ['assessment' => $assessment, 'answer' => $answer];
                }
            }
            if (count($found) === 6) {
                break;
            }
        }

        return $found;
    }

    public function currentSaved(SoilAssessmentContext $context): ?FarmerSoilAssessment
    {
        return $this->newestFirst($context)->where('farm_crop_cycle_id', $context->cycle?->id)
            ->when($context->cycle === null, fn (Builder $query): Builder => $query->whereNull('crop_id'))
            ->lazy(25)->first(fn (FarmerSoilAssessment $assessment): bool => $context->isApplicable($assessment));
    }

    /**
     * The assessment that describes this context's area: this crop's newest applicable one, else
     * the newest applicable whole-farm or previous-crop one.
     */
    public function latestApplicable(SoilAssessmentContext $context): ?FarmerSoilAssessment
    {
        $first = fn (Builder $query): ?FarmerSoilAssessment => $query->lazy(25)->first(fn (FarmerSoilAssessment $assessment): bool => $context->isApplicable($assessment));

        return ($context->cycle === null ? null : $first($this->newestFirst($context)->where('farm_crop_cycle_id', $context->cycle->id)))
            ?? $first($this->newestFirst($context));
    }

    public function find(SoilAssessmentContext $context, int|string $id): FarmerSoilAssessment
    {
        return $this->newestFirst($context)->findOrFail($id);
    }

    public function history(SoilAssessmentContext $context): LengthAwarePaginator
    {
        return $this->newestFirst($context)->paginate((int) config('soil_assessment.history_per_page'));
    }

    public function historyCount(SoilAssessmentContext $context): int
    {
        return $this->newestFirst($context)->count();
    }

    public function finalize(int $userId, SoilAssessmentTarget $target, string $draftId, int|string $revision): array
    {
        return DB::transaction(function () use ($userId, $target, $draftId, $revision): array {
            $context = $this->contexts->resolve($userId, $target, lock: true);
            $draft = $this->contexts->draft($context, $draftId, lock: true);
            if ($draft->setup_status === 'completed') {
                return [$context, $draft->load(['results.option.translations', 'historicalCrop.translations'])];
            }
            $this->contexts->ensureWritable($context, $draft, $revision);
            if ($draft->completed_step !== 6) {
                throw ValidationException::withMessages(['steps' => [__('soil_assessment.validation.steps_incomplete')]]);
            }
            if ($draft->results->isEmpty() && blank($draft->notes) && $draft->photoRefs() === []) {
                throw ValidationException::withMessages(['answers' => [__('soil_assessment.validation.empty')]]);
            }
            foreach (SoilAssessmentOptions::fields() as $field) {
                $codes = $draft->results->where('assessment_type', $field)->map(fn ($row): ?string => $row->other_type ?? $row->option?->slug)->all();
                SoilAssessmentDraftService::validateCodes($field, $codes, allowInactive: true);
            }
            $draft->forceFill(['setup_status' => 'completed', 'assessed_at' => now()])->saveVersion();
            $context->activity?->recordSmartActionUse(SoilAssessmentContextResolver::ACTION);
            $context->activity?->markRecordAdded();

            return [$context, $draft->load(['results.option.translations', 'historicalCrop.translations'])];
        }, attempts: 3);
    }

    public function newestFirst(SoilAssessmentContext $context): Builder
    {
        return FarmerSoilAssessment::query()->completed()->where('user_id', $context->farm->user_id)->where('farm_id', $context->farm->id)
            ->with(['results.option.translations', 'historicalCrop.translations'])->orderByDesc('assessed_at')->orderByDesc('id');
    }
}
