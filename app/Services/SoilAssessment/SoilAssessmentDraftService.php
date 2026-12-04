<?php

namespace App\Services\SoilAssessment;

use App\Exceptions\SmartActionConflictException;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilAssessmentType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SoilAssessmentDraftService
{
    public function __construct(private SoilAssessmentContextResolver $contexts, private SoilAssessmentService $assessments) {}

    /** The farm lock serializes creation across every launch activity of the crop cycle. */
    public function start(int $userId, SoilAssessmentTarget $target): array
    {
        return DB::transaction(function () use ($userId, $target): array {
            $context = $this->contexts->resolve($userId, $target, lock: true);
            $this->contexts->ensureActive($context);
            $open = $this->openDraft($context);
            if ($open !== null) {
                return [$context, $open, false];
            }
            $draft = new FarmerSoilAssessment;
            $draft->forceFill(['user_id' => $userId, 'farm_id' => $context->farm->id,
                'crop_id' => $context->cycle?->crop_id, 'farm_crop_cycle_id' => $context->cycle?->id,
                'area_scope' => $context->areaScope, 'area_snapshot' => $context->areaSnapshot])->save();

            return [$context, $draft->load('results.option.translations'), true];
        }, attempts: 3);
    }

    public function saveStep(int $userId, SoilAssessmentTarget $target, string $draftId, int $step, array $input): array
    {
        return DB::transaction(function () use ($userId, $target, $draftId, $step, $input): array {
            [$context, $draft] = $this->writable($userId, $target, $draftId, $input['expected_updated_at'] ?? $input['revision']);
            if ($step > $draft->completed_step + 1) {
                throw ValidationException::withMessages(['step' => [__('soil_assessment.validation.steps_incomplete')]]);
            }
            $field = SoilAssessmentOptions::fieldForStep($step);
            $codes = $input['status'] === 'skipped' ? [] : $this->selectedCodes($field, $input);
            $options = self::validateCodes($field, $codes)->keyBy('slug');
            if ($input['status'] === 'answered' && $codes === []) {
                throw ValidationException::withMessages(['answer' => [__('soil_assessment.validation.answer_required')]]);
            }
            $answer = $codes === [] ? null : (SoilAssessmentOptions::isMultiple($field) ? ($codes === ['no_problem'] ? [] : $codes) : $codes[0]);
            if ($input['reused_previous'] ?? false) {
                $previous = $this->assessments->previousAnswers($context, $draft)[$field]['answer'] ?? null;
                if ($previous === null) {
                    throw ValidationException::withMessages(['reused_previous' => [__('soil_assessment.validation.reuse_unavailable')]]);
                }
                if (SoilAssessmentOptions::needsConfirmation($field) && ($input['condition_confirmed'] ?? false) !== true) {
                    throw ValidationException::withMessages(['condition_confirmed' => [__('soil_assessment.validation.confirmation_required')]]);
                }
                $comparable = fn (mixed $value): mixed => is_array($value) ? collect($value)->sort()->values()->all() : $value;
                if ($comparable($previous) !== $comparable($answer)) {
                    throw ValidationException::withMessages(['answer' => [__('soil_assessment.validation.reuse_mismatch')]]);
                }
            }
            if (isset($input['next_step']) && (int) $input['next_step'] > min(7, max($draft->completed_step, $step) + 1)) {
                throw ValidationException::withMessages(['next_step' => [__('soil_assessment.validation.steps_incomplete')]]);
            }
            $draft->results()->where('assessment_type', $field)->delete();
            foreach ($codes as $code) {
                $option = $options->get($code);
                $draft->results()->create(['assessment_type' => $field,
                    'soil_assessment_type_id' => in_array($code, SoilAssessmentType::SPECIAL, true) ? null : $option->id,
                    'other_type' => in_array($code, SoilAssessmentType::SPECIAL, true) ? $code : null]);
            }
            $draft->completed_step = max($draft->completed_step, $step);
            $draft->saveVersion();

            return [$context, $draft->load('results.option.translations')];
        }, attempts: 3);
    }

    /** Selection and exact navigation are client state; this endpoint persists review notes. */
    public function checkpoint(int $userId, SoilAssessmentTarget $target, string $draftId, array $input): array
    {
        return DB::transaction(function () use ($userId, $target, $draftId, $input): array {
            [$context, $draft] = $this->writable($userId, $target, $draftId, $input['expected_updated_at'] ?? $input['revision']);
            if ((int) $input['current_step'] > $draft->completed_step + 1) {
                throw ValidationException::withMessages(['current_step' => [__('soil_assessment.validation.steps_incomplete')]]);
            }
            if (array_key_exists('notes', $input)) {
                $draft->notes = $input['notes'];
            }
            $draft->saveVersion();

            return [$context, $draft];
        }, attempts: 3);
    }

    public function addPhoto(int $userId, SoilAssessmentTarget $target, string $draftId, int|string $revision, UploadedFile $file): array
    {
        $path = null;
        try {
            return DB::transaction(function () use ($userId, $target, $draftId, $revision, $file, &$path): array {
                [$context, $draft] = $this->writable($userId, $target, $draftId, $revision);
                $photos = $draft->photoRefs();
                $max = (int) config('soil_assessment.photos.max_files');
                if (count($photos) >= $max) {
                    throw ValidationException::withMessages(['photo' => [__('soil_assessment.validation.photo_limit', ['max' => $max])]]);
                }
                $id = (string) Str::uuid();
                $directory = config('soil_assessment.photos.directory').'/'.$context->farm->id;
                $stored = Storage::disk(config('soil_assessment.photos.disk'))->putFileAs($directory, $file, $id.'.'.$file->guessExtension(), ['visibility' => 'private']);
                if ($stored === false) {
                    throw new RuntimeException('Unable to store the soil assessment photo.');
                }
                $path = $stored;
                $photos[] = ['id' => $id, 'storage_key' => $path, 'mime_type' => (string) $file->getMimeType(), 'size' => (int) $file->getSize()];
                $draft->photos = $photos;
                $draft->saveVersion();

                return [$context, $draft];
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                $this->deleteFiles([$path]);
            }
            throw $exception;
        }
    }

    public function removePhoto(int $userId, SoilAssessmentTarget $target, string $draftId, string $photoId): array
    {
        return DB::transaction(function () use ($userId, $target, $draftId, $photoId): array {
            [$context, $draft] = $this->writable($userId, $target, $draftId);
            $photos = collect($draft->photoRefs());
            $photo = $photos->firstWhere('id', $photoId);
            abort_if($photo === null, 404);
            $draft->photos = $photos->reject(fn (array $ref): bool => $ref['id'] === $photoId)->values()->all();
            $draft->saveVersion();
            DB::afterCommit(fn () => $this->deleteFiles([$photo['storage_key']]));

            return [$context, $draft];
        });
    }

    public function discard(int $userId, SoilAssessmentTarget $target, string $draftId): SoilAssessmentContext
    {
        return DB::transaction(function () use ($userId, $target, $draftId): SoilAssessmentContext {
            $context = $this->contexts->resolve($userId, $target, lock: true);
            $draft = $this->contexts->draft($context, $draftId, lock: true);
            $this->contexts->ensureActive($context);
            if (! $draft->isOpen()) {
                throw new SmartActionConflictException('draft_closed', __('soil_assessment.conflicts.draft_closed'));
            }
            $paths = array_column($draft->photoRefs(), 'storage_key');
            $draft->delete();
            DB::afterCommit(fn () => $this->deleteFiles($paths));

            return $context;
        }, attempts: 3);
    }

    public function openDraft(SoilAssessmentContext $context): ?FarmerSoilAssessment
    {
        return $this->contexts->drafts($context)->where('setup_status', 'draft')->orderBy('id')->first();
    }

    /** Validate again under locks; request validation alone cannot protect mutable master data. */
    public static function validateCodes(string $field, array $codes, bool $allowInactive = false): Collection
    {
        $invalid = count($codes) !== count(array_unique($codes)) || (! SoilAssessmentOptions::isMultiple($field) && count($codes) > 1)
            || (count($codes) > 1 && array_intersect(SoilAssessmentOptions::EXCLUSIVE, $codes) !== [])
            || collect($codes)->contains(fn (string $code): bool => ! SoilAssessmentType::supportsReserved($field, $code));
        $options = SoilAssessmentType::query()->where('assessment_type', $field)->whereIn('slug', $codes)
            ->when(! $allowInactive, fn ($query) => $query->where('status', true)->orderBy('id')->lockForUpdate())->get();
        if ($invalid || $options->count() !== count($codes)) {
            throw ValidationException::withMessages(['answer' => [__('soil_assessment.validation.answer_invalid')]]);
        }

        return $options;
    }

    private function selectedCodes(string $field, array $input): array
    {
        if (array_key_exists('answer', $input)) {
            $codes = is_array($input['answer']) ? $input['answer'] : [$input['answer']];
        } else {
            $ids = $input['selected_option_ids'] ?? [];
            $options = SoilAssessmentType::query()->where('assessment_type', $field)->where('status', true)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get();
            if ($options->count() !== count($ids)) {
                throw ValidationException::withMessages(['selected_option_ids' => [__('soil_assessment.validation.answer_invalid')]]);
            }
            $codes = $options->pluck('slug')->all();
            if (isset($input['other_type'])) {
                $codes[] = $input['other_type'];
            }
        }

        return collect($codes)->sortBy(fn (string $code): int => (int) (SoilAssessmentOptions::catalog()
            ->first(fn (SoilAssessmentType $option): bool => $option->assessment_type === $field && $option->slug === $code)?->sort_order ?? 0))
            ->values()->all();
    }

    private function writable(int $userId, SoilAssessmentTarget $target, string $draftId, int|string|null $revision = null): array
    {
        $context = $this->contexts->resolve($userId, $target, lock: true);
        $draft = $this->contexts->draft($context, $draftId, lock: true);
        $this->contexts->ensureWritable($context, $draft, $revision);

        return [$context, $draft];
    }

    private function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            // A migrated file may also be referenced by retained history or another draft.
            $references = FarmerSoilAssessment::query()->whereNotNull('photos');
            $references = DB::getDriverName() === 'sqlite'
                ? $references->whereRaw("EXISTS (SELECT 1 FROM json_each(photos) AS photo WHERE json_extract(photo.value, '$.storage_key') = ?)", [$path])
                : $references->whereJsonContains('photos', ['storage_key' => $path]);
            if ($references->exists()) {
                continue;
            }
            try {
                Storage::disk(config('soil_assessment.photos.disk'))->delete($path);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
