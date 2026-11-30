<?php

namespace App\Services\SoilAssessment;

use App\Exceptions\SmartActionConflictException;
use App\Models\FarmSoilAssessmentDraft;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * The server-side Soil Assessment wizard draft. Every step is saved so the farmer can resume.
 * A draft is never an assessment and never appears in history or soil context.
 *
 * `payload` keeps draft metadata apart from the answers:
 * - farm_id, farm_crop_cycle_id, area_scope, area_snapshot, context_fingerprint (server-derived)
 * - previous: the fixed reference {assessment_id, profile_id, answers} taken when the draft starts
 * - answers: the six stored answers (Soil Problems: null skipped, [] no problem, ["unknown"])
 * - steps: per question {state: not_visited|answered|skipped, reused_previous, condition_confirmed}
 * - selection: an unsaved in-progress choice {step, answer} from a checkpoint
 * - notes, photos (staged private file refs: id, storage_key, mime_type, size)
 *
 * A finalized or discarded draft keeps only its context (see receipt()).
 */
class SoilAssessmentDraftService
{
    public function __construct(private SoilAssessmentContextResolver $contexts, private SoilAssessmentService $assessments) {}

    /**
     * Returns the activity's open draft or creates one. Concurrent starts return the same draft:
     * the activity row is locked and the unique open slot rejects a second draft.
     *
     * @return array{0: SoilAssessmentContext, 1: FarmSoilAssessmentDraft, 2: bool} the last item is true when created
     */
    public function start(int $userId, SoilAssessmentTarget $target): array
    {
        try {
            return DB::transaction(function () use ($userId, $target): array {
                $context = $this->contexts->resolve($userId, $target, lock: true);
                $this->contexts->ensureActive($context);
                $open = $this->openDraft($context);
                if ($open !== null) {
                    return [$context, $open, false];
                }
                $draft = new FarmSoilAssessmentDraft(['active_slot' => 1, 'payload' => $this->newPayload($context)]);
                // A Crop Timeline draft belongs to its activity; a Farm Manager draft to the farm.
                $draft->forceFill(['farm_crop_activity_id' => $context->activity?->id,
                    'farm_id' => $context->activity === null ? $context->farm->id : null])->save();

                return [$context, $draft, true];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            $context = $this->contexts->resolve($userId, $target);

            return [$context, $this->openDraft($context) ?? throw new RuntimeException('The open soil assessment draft was not found.'), false];
        }
    }

    /**
     * Saves one question (steps 1–6) and moves to the next step.
     *
     * @param  array<string, mixed>  $input  validated by SaveSoilAssessmentStepRequest
     * @return array{0: SoilAssessmentContext, 1: FarmSoilAssessmentDraft}
     */
    public function saveStep(int $userId, SoilAssessmentTarget $target, string $draftId, int $step, array $input): array
    {
        return DB::transaction(function () use ($userId, $target, $draftId, $step, $input): array {
            [$context, $draft] = $this->writable($userId, $target, $draftId, (int) $input['revision']);
            $field = SoilAssessmentOptions::fieldForStep($step);
            $payload = $draft->payload;
            $answered = $input['status'] === 'answered';
            $answer = $answered ? SoilAssessmentOptions::toStored($field, $input['answer']) : null;
            $reused = $answered && (bool) ($input['reused_previous'] ?? false);
            $confirmed = SoilAssessmentOptions::needsConfirmation($field) && isset($input['condition_confirmed'])
                ? (bool) $input['condition_confirmed'] : null;
            if ($reused) {
                $this->ensureReusable($payload, $field, $answer, $confirmed);
            }

            $payload['answers'][$field] = $answer;
            $payload['steps'][$field] = ['state' => $input['status'], 'reused_previous' => $reused, 'condition_confirmed' => $confirmed];
            $payload['selection'] = null;
            $next = isset($input['next_step']) ? (int) $input['next_step'] : $this->defaultNextStep($payload, $step);
            $this->ensureReachable($payload, $next, 'next_step');

            return [$context, $this->save($draft, $payload, $next)];
        });
    }

    /**
     * Saves the step position, an unsaved in-progress choice and the review notes. Nothing is marked answered.
     *
     * @param  array<string, mixed>  $input  validated by UpdateSoilAssessmentProgressRequest
     * @return array{0: SoilAssessmentContext, 1: FarmSoilAssessmentDraft}
     */
    public function checkpoint(int $userId, SoilAssessmentTarget $target, string $draftId, array $input): array
    {
        return DB::transaction(function () use ($userId, $target, $draftId, $input): array {
            [$context, $draft] = $this->writable($userId, $target, $draftId, (int) $input['revision']);
            $payload = $draft->payload;
            $step = (int) $input['current_step'];
            $this->ensureReachable($payload, $step, 'current_step');
            if (array_key_exists('selection', $input)) {
                $payload['selection'] = $input['selection'] === null ? null : ['step' => $step, 'answer' => $input['selection']];
            } elseif (($payload['selection']['step'] ?? null) !== $step) {
                $payload['selection'] = null;
            }
            if (array_key_exists('notes', $input)) {
                $payload['notes'] = $input['notes'];
            }

            return [$context, $this->save($draft, $payload, $step)];
        });
    }

    /** @return array{0: SoilAssessmentContext, 1: FarmSoilAssessmentDraft} */
    public function addPhoto(int $userId, SoilAssessmentTarget $target, string $draftId, int $revision, UploadedFile $file): array
    {
        $path = null;
        try {
            return DB::transaction(function () use ($userId, $target, $draftId, $revision, $file, &$path): array {
                [$context, $draft] = $this->writable($userId, $target, $draftId, $revision);
                $payload = $draft->payload;
                $max = (int) config('soil_assessment.photos.max_files');
                if (count($payload['photos'] ?? []) >= $max) {
                    throw ValidationException::withMessages(['photo' => [__('soil_assessment.validation.photo_limit', ['max' => $max])]]);
                }
                $id = (string) Str::uuid();
                $directory = config('soil_assessment.photos.directory').'/'.$context->farm->id;
                $filename = $id.'.'.$file->guessExtension();
                if (Storage::disk(config('soil_assessment.photos.disk'))->putFileAs($directory, $file, $filename, ['visibility' => 'private']) === false) {
                    throw new RuntimeException('Unable to store the soil assessment photo.');
                }
                $path = $directory.'/'.$filename;
                // SRS §15.4 file reference; `id` lets the API name a photo without exposing its storage key.
                $payload['photos'][] = ['id' => $id, 'storage_key' => $path, 'mime_type' => (string) $file->getMimeType(), 'size' => (int) $file->getSize()];

                return [$context, $this->save($draft, $payload)];
            });
        } catch (Throwable $exception) {
            // Never leave an orphaned staged file behind.
            if ($path !== null) {
                $this->deleteFiles([$path]);
            }
            throw $exception;
        }
    }

    /** @return array{0: SoilAssessmentContext, 1: FarmSoilAssessmentDraft} */
    public function removePhoto(int $userId, SoilAssessmentTarget $target, string $draftId, string $photoId): array
    {
        [$context, $draft, $path] = DB::transaction(function () use ($userId, $target, $draftId, $photoId): array {
            [$context, $draft] = $this->writable($userId, $target, $draftId);
            $photos = collect($draft->photoRefs());
            $photo = $photos->firstWhere('id', $photoId);
            abort_if($photo === null, 404);
            $payload = $draft->payload;
            $payload['photos'] = $photos->reject(fn (array $ref): bool => $ref['id'] === $photoId)->values()->all();

            return [$context, $this->save($draft, $payload), $photo['storage_key']];
        });
        DB::afterCommit(fn () => $this->deleteFiles([$path]));

        return [$context, $draft];
    }

    /**
     * Marks the draft discarded, frees the open slot and deletes its staged photos. Allowed even when
     * the crop area changed, so the farmer can start again. Discarding twice is a no-op.
     */
    public function discard(int $userId, SoilAssessmentTarget $target, string $draftId): SoilAssessmentContext
    {
        [$context, $paths] = DB::transaction(function () use ($userId, $target, $draftId): array {
            $context = $this->contexts->resolve($userId, $target, lock: true);
            $draft = $this->contexts->draft($context, $draftId, lock: true);
            $this->contexts->ensureActive($context);
            if ($draft->state === 'discarded') {
                return [$context, []];
            }
            if (! $draft->isOpen()) {
                throw new SmartActionConflictException('draft_closed', __('soil_assessment.conflicts.draft_closed'));
            }
            // Staged photos belong to this draft only; Finalize moves them to the assessment and clears them here.
            $paths = array_column($draft->photoRefs(), 'storage_key');
            $draft->forceFill(['state' => 'discarded', 'active_slot' => null, 'revision' => $draft->revision + 1,
                'payload' => self::receipt($draft->payload)])->save();

            return [$context, $paths];
        });
        DB::afterCommit(fn () => $this->deleteFiles($paths));

        return $context;
    }

    public function openDraft(SoilAssessmentContext $context): ?FarmSoilAssessmentDraft
    {
        return $this->contexts->drafts($context)->where('active_slot', 1)->first();
    }

    /** @param  array<string, mixed>  $payload */
    public static function allSettled(array $payload): bool
    {
        foreach (SoilAssessmentOptions::fields() as $field) {
            if (! in_array($payload['steps'][$field]['state'] ?? 'not_visited', ['answered', 'skipped'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a closed (finalized or discarded) draft keeps: its server-derived context only. Answers,
     * reuse and confirmation flags, notes and staged photos are temporary form state.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function receipt(array $payload): array
    {
        return Arr::only($payload, ['farm_id', 'farm_crop_cycle_id', 'area_scope', 'context_fingerprint']);
    }

    /** @param  array<string, mixed>  $payload */
    public static function isEmpty(array $payload): bool
    {
        return ! collect($payload['answers'] ?? [])->contains(fn (mixed $answer): bool => $answer !== null)
            && ($payload['notes'] ?? null) === null && ($payload['photos'] ?? []) === [];
    }

    /** @return array<string, mixed> */
    private function newPayload(SoilAssessmentContext $context): array
    {
        $previous = $this->assessments->previous($context);
        $fields = SoilAssessmentOptions::fields();

        return [
            'farm_id' => $context->farm->id, 'farm_crop_cycle_id' => $context->cycle?->id,
            'area_scope' => $context->areaScope, 'area_snapshot' => $context->areaSnapshot, 'context_fingerprint' => $context->fingerprint,
            // Fixed for the whole draft, even if a newer assessment is saved meanwhile.
            'previous' => $previous === null ? null
                : ['assessment_id' => $previous->id, 'profile_id' => $previous->farm_soil_profile_id, 'answers' => $previous->answers()],
            'answers' => array_fill_keys($fields, null),
            'steps' => array_fill_keys($fields, ['state' => 'not_visited', 'reused_previous' => false, 'condition_confirmed' => null]),
            'selection' => null,
            'notes' => null,
            'photos' => [],
        ];
    }

    /**
     * A reused answer must equal the fixed reference. Steps 5–6 also need the farmer to confirm the
     * condition is unchanged. A NULL reference answer is never filled from an older record.
     *
     * @param  array<string, mixed>  $payload
     */
    private function ensureReusable(array $payload, string $field, mixed $answer, ?bool $confirmed): void
    {
        $previous = $payload['previous']['answers'][$field] ?? null;
        [$key, $message] = match (true) {
            $previous === null => ['reused_previous', 'reuse_unavailable'],
            SoilAssessmentOptions::needsConfirmation($field) && $confirmed !== true => ['condition_confirmed', 'confirmation_required'],
            $previous !== $answer => ['answer', 'reuse_mismatch'],
            default => [null, null],
        };
        if ($key !== null) {
            throw ValidationException::withMessages([$key => [__("soil_assessment.validation.$message")]]);
        }
    }

    /**
     * The following step; after the last question, Review & Save when every question is settled,
     * otherwise the first question still to answer.
     *
     * @param  array<string, mixed>  $payload
     */
    private function defaultNextStep(array $payload, int $step): int
    {
        $next = $step + 1;
        if ($next < SoilAssessmentOptions::REVIEW_STEP || self::allSettled($payload)) {
            return $next;
        }
        $open = collect(SoilAssessmentOptions::fields())->first(fn (string $field): bool => $payload['steps'][$field]['state'] === 'not_visited');

        return SoilAssessmentOptions::stepFor($open);
    }

    /**
     * Step 7 (Review & Save) is reachable only when steps 1–6 are each answered or skipped.
     *
     * @param  array<string, mixed>  $payload
     */
    private function ensureReachable(array $payload, int $step, string $key): void
    {
        if ($step === SoilAssessmentOptions::REVIEW_STEP && ! self::allSettled($payload)) {
            throw ValidationException::withMessages([$key => [__('soil_assessment.validation.steps_incomplete')]]);
        }
    }

    /** @return array{0: SoilAssessmentContext, 1: FarmSoilAssessmentDraft} */
    private function writable(int $userId, SoilAssessmentTarget $target, string $draftId, ?int $revision = null): array
    {
        $context = $this->contexts->resolve($userId, $target, lock: true);
        $draft = $this->contexts->draft($context, $draftId, lock: true);
        $this->contexts->ensureWritable($context, $draft, $revision);

        return [$context, $draft];
    }

    /** @param  array<string, mixed>  $payload */
    private function save(FarmSoilAssessmentDraft $draft, array $payload, ?int $step = null): FarmSoilAssessmentDraft
    {
        $draft->forceFill(['payload' => $payload, 'current_step' => $step ?? $draft->current_step, 'revision' => $draft->revision + 1])->save();

        return $draft;
    }

    /** @param  list<string>  $paths */
    private function deleteFiles(array $paths): void
    {
        $disk = Storage::disk(config('soil_assessment.photos.disk'));
        foreach ($paths as $path) {
            try {
                if (! $disk->delete($path)) {
                    Log::warning('Soil assessment photo cleanup failed.');
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
