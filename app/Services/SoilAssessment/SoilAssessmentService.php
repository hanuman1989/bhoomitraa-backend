<?php

namespace App\Services\SoilAssessment;

use App\Models\FarmSoilAssessment;
use App\Models\FarmSoilProfile;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Finalized soil assessments: the previous reference, history and Finalize. Drafts are never read as assessments. */
class SoilAssessmentService
{
    public function __construct(private SoilAssessmentContextResolver $contexts) {}

    /**
     * The latest finalized assessment on the same farm whose area is this crop's area: a whole-farm
     * record, an earlier crop on the same boundary, or this crop. Other areas stay history only.
     */
    public function previous(SoilAssessmentContext $context): ?FarmSoilAssessment
    {
        return $this->newestFirst($context)->lazy(25)->first(fn (FarmSoilAssessment $assessment): bool => $context->isApplicable($assessment));
    }

    /**
     * The saved summary (SRS §6.3): the current crop's latest assessment of its current area, or in
     * the Farm Manager the latest whole-farm assessment of the farm as it is now.
     */
    public function currentSaved(SoilAssessmentContext $context): ?FarmSoilAssessment
    {
        return $this->newestFirst($context)
            ->when($context->cycle !== null,
                fn (Builder $query): Builder => $query->where('farm_crop_cycle_id', $context->cycle->id),
                fn (Builder $query): Builder => $query->where('area_scope', 'farm'))
            ->lazy(25)->first(fn (FarmSoilAssessment $assessment): bool => $context->isApplicable($assessment));
    }

    /** One finalized assessment of this farm, for the reference or history detail; 404 otherwise. */
    public function find(SoilAssessmentContext $context, int|string $id): FarmSoilAssessment
    {
        return $this->newestFirst($context)->findOrFail($id);
    }

    /** Every finalized assessment of the farm, newest first. A question only narrows what each row shows. */
    public function history(SoilAssessmentContext $context): LengthAwarePaginator
    {
        return $this->newestFirst($context)->paginate((int) config('soil_assessment.history_per_page'));
    }

    public function historyCount(SoilAssessmentContext $context): int
    {
        return FarmSoilAssessment::query()->where('farm_id', $context->farm->id)->count();
    }

    /**
     * Saves the draft as an assessment in one transaction. A repeated Finalize of a finalized draft
     * returns the same assessment and writes nothing.
     *
     * @return array{0: SoilAssessmentContext, 1: FarmSoilAssessment}
     */
    public function finalize(int $userId, SoilAssessmentTarget $target, string $draftId, int $revision): array
    {
        return DB::transaction(function () use ($userId, $target, $draftId, $revision): array {
            $context = $this->contexts->resolve($userId, $target, lock: true);
            $draft = $this->contexts->draft($context, $draftId, lock: true);
            if ($draft->state === 'finalized' && $draft->final_assessment_id !== null) {
                return [$context, $this->find($context, $draft->final_assessment_id)];
            }
            $this->contexts->ensureWritable($context, $draft, $revision);
            $payload = $draft->payload;
            $this->ensureComplete($payload);

            $answers = $payload['answers'];
            $assessment = FarmSoilAssessment::query()->create([
                'farm_id' => $context->farm->id, 'farm_crop_cycle_id' => $context->cycle?->id,
                'farm_soil_profile_id' => $this->profileFor($context, $answers)?->id,
                'area_scope' => $context->areaScope, 'area_snapshot' => $context->areaSnapshot,
                ...collect(FarmSoilAssessment::FIELDS)->mapWithKeys(fn (string $field): array => [$field => $answers[$field]])->all(),
                'notes' => $payload['notes'] ?? null,
                'photos' => $draft->photoRefs() === [] ? null : $draft->photoRefs(),
                'source' => 'farmer', 'assessed_at' => now(),
            ]);

            // From the Crop Timeline the activity's smart action is used, and a pending activity may
            // start; it is never completed. A Farm Manager assessment has no activity.
            $context->activity?->recordSmartActionUse(SoilAssessmentContextResolver::ACTION);
            $context->activity?->markRecordAdded();

            // The finalized draft stays as the retry receipt. Answers, reuse flags and staged data are
            // dropped: the assessment is the record, with no per-answer provenance (SRS §10.2).
            $draft->forceFill(['state' => 'finalized', 'active_slot' => null, 'final_assessment_id' => $assessment->id,
                'finalized_at' => now(), 'current_step' => SoilAssessmentOptions::REVIEW_STEP,
                'revision' => $draft->revision + 1, 'payload' => SoilAssessmentDraftService::receipt($payload)])->save();

            return [$context, $assessment->load(['profile', 'cycle.crop.translations'])];
        }, attempts: 3);
    }

    /**
     * Profile versioning: reuse the latest applicable profile only when all three values match
     * exactly (NULL = NULL); otherwise insert a new version. All three NULL means no profile.
     * A crop-area assessment may reference an applicable whole-farm profile; a crop-area profile is
     * never reused for the whole farm (SRS §9.2).
     *
     * @param  array<string, mixed>  $answers
     */
    private function profileFor(SoilAssessmentContext $context, array $answers): ?FarmSoilProfile
    {
        $values = collect(FarmSoilProfile::FIELDS)->mapWithKeys(fn (string $field): array => [$field => $answers[$field] ?? null])->all();
        if (array_filter($values, fn (?string $value): bool => $value !== null) === []) {
            return null;
        }
        $scopes = $context->areaScope === 'farm' ? ['farm'] : ['crop_area', 'farm'];
        $latest = FarmSoilProfile::query()->where('farm_id', $context->farm->id)->whereIn('area_scope', $scopes)
            ->orderByDesc('recorded_at')->orderByDesc('id')->lazy(25)
            ->first(fn (FarmSoilProfile $profile): bool => $context->applicability($profile->area_scope, $profile->area_snapshot) === 'applicable');
        if ($latest !== null && $latest->values() === $values) {
            return $latest;
        }

        return FarmSoilProfile::query()->create([
            'farm_id' => $context->farm->id, 'area_scope' => $context->areaScope, 'area_snapshot' => $context->areaSnapshot,
            ...$values, 'source' => 'farmer', 'recorded_at' => now(),
        ]);
    }

    /**
     * Every question must be answered or skipped, and the assessment cannot be wholly empty: at least
     * one answer ("Don't know" and "No problem" count), a note or a photo.
     *
     * @param  array<string, mixed>  $payload
     */
    private function ensureComplete(array $payload): void
    {
        if (! SoilAssessmentDraftService::allSettled($payload)) {
            throw ValidationException::withMessages(['steps' => [__('soil_assessment.validation.steps_incomplete')]]);
        }
        if (SoilAssessmentDraftService::isEmpty($payload)) {
            throw ValidationException::withMessages(['answers' => [__('soil_assessment.validation.empty')]]);
        }
    }

    private function newestFirst(SoilAssessmentContext $context): Builder
    {
        return FarmSoilAssessment::query()->where('farm_id', $context->farm->id)
            ->with(['profile', 'cycle.crop.translations'])->orderByDesc('assessed_at')->orderByDesc('id');
    }
}
