<?php

namespace App\Services;

use App\Models\Fertilizer;
use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SoilTreatmentManager
{
    /** @var array<string, array{connection: string, level: int}> */
    private array $pendingUploads = [];

    /** @return list<string> */
    public function relations(): array
    {
        return ['translations', 'images', 'problemTreatments.soilProblem.translations', 'fertilizers.translations', 'fertilizers.primaryImage'];
    }

    /** @param array<string, mixed> $input */
    public function saveBasic(?SoilTreatment $existing, array $input): SoilTreatment
    {
        return DB::transaction(function () use ($existing, $input): SoilTreatment {
            $treatment = $existing === null ? new SoilTreatment : $this->locked($existing, $input);
            $before = $treatment->verification_status;
            $treatment->fill(Arr::only($input, $treatment->getFillable()));
            if ($treatment->exists && $treatment->isDirty('slug')) {
                throw ValidationException::withMessages(['slug' => [__('soil_treatments.validation.slug_fixed')]]);
            }
            if (! in_array($treatment->application_timing, SoilTreatment::RELATIVE_TIMINGS, true)) {
                $treatment->application_days = null;
            }
            $this->fail($this->basicErrors($treatment));
            $material = $existing !== null && $treatment->isDirty(['treatment_type', 'application_timing', 'application_days', 'requires_soil_test', 'requires_expert_review']);
            if (array_key_exists('requested_is_active', $input)) {
                $treatment->requested_is_active = (bool) $input['requested_is_active'];
            }
            if (isset($input['verification_status']) && $input['verification_status'] !== $before) {
                Gate::authorize('verify-soil-treatments');
                if ($input['verification_status'] === 'verified') {
                    $this->fail($this->completionErrors($treatment));
                }
                $treatment->verification_status = $input['verification_status'];
                if ($treatment->verification_status !== 'verified') {
                    $treatment->requested_is_active = false;
                }
            }
            $this->advance($treatment, 1, $material, $before);
            $treatment->saveVersion();
            $this->audit($treatment, $before);

            return $treatment;
        });
    }

    /** @param array<string, mixed> $input */
    private function locked(SoilTreatment $existing, array $input, ?int $step = null): SoilTreatment
    {
        $treatment = SoilTreatment::query()->lockForUpdate()->with($this->relations())->findOrFail($existing->id);
        if ($treatment->updated_at->toISOString() !== ($input['expected_updated_at'] ?? null)) {
            abort(409, __('soil_treatments.validation.stale'));
        }
        if ($step !== null && $treatment->setup_status !== 'completed' && $treatment->completed_step + 1 < $step) {
            abort(409, __('soil_treatments.validation.step'));
        }

        return $treatment;
    }

    /**
     * Records a saved step. A draft advances its step and stays inactive. A completed treatment
     * stays completed: it is live only while verified and requested active, and switching it on
     * runs the same publication checks as finishing setup.
     */
    private function advance(SoilTreatment $treatment, int $step, bool $material, ?string $previous = null): void
    {
        $previous ??= $treatment->verification_status;
        if ($material && $previous !== 'pending') {
            $treatment->verification_status = 'pending';
            $treatment->requested_is_active = false;
        }
        if ($treatment->setup_status !== 'completed') {
            $treatment->completed_step = max($treatment->completed_step, $step);
            $treatment->is_active = false;

            return;
        }
        if ($treatment->requested_is_active && ! $treatment->is_active) {
            $this->fail($this->completionErrors($treatment, true));
        }
        $treatment->is_active = $treatment->requested_is_active && $treatment->verification_status === 'verified';
    }

    /** @param array<string, mixed> $input */
    public function saveTranslations(SoilTreatment $existing, array $input): SoilTreatment
    {
        return DB::transaction(function () use ($existing, $input): SoilTreatment {
            $treatment = $this->locked($existing, $input, 3);
            $before = $treatment->verification_status;
            $values = $input['translations'];
            foreach (array_keys(config('languages.supported')) as $locale) {
                $old = $treatment->translations->firstWhere('locale', $locale);
                foreach (['name', 'description'] as $field) {
                    if (blank($values[$locale][$field] ?? $old?->$field)) {
                        throw ValidationException::withMessages(['translations.'.$locale.'.'.$field => [__('soil_treatments.validation.translation')]]);
                    }
                }
            }
            $changed = false;
            foreach ($values as $locale => $fields) {
                $translation = $treatment->translations()->updateOrCreate(['locale' => $locale], Arr::only($fields, SoilTreatment::TRANSLATABLE));
                $changed = $translation->wasRecentlyCreated || $translation->wasChanged(SoilTreatment::TRANSLATABLE) || $changed;
            }
            $this->advance($treatment, 3, $changed);
            $treatment->saveVersion();
            $this->audit($treatment, $before);

            return $treatment;
        });
    }

    /** @param array<string, mixed> $input */
    public function saveRelations(SoilTreatment $existing, array $input): SoilTreatment
    {
        return DB::transaction(function () use ($existing, $input): SoilTreatment {
            $treatment = $this->locked($existing, $input, 4);
            $before = $treatment->verification_status;
            $changed = false;
            if (array_key_exists('problem_mappings', $input)) {
                $changed = $this->saveMappings($treatment, $input['problem_mappings']);
            }
            if (array_key_exists('fertilizer_ids', $input)) {
                $ids = array_map('intval', $input['fertilizer_ids']);
                $old = $treatment->fertilizers->modelKeys();
                Fertilizer::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
                $eligible = Fertilizer::query()->published()->whereKey($ids)->pluck('fertilizers.id')->all();
                $existing = Fertilizer::query()->whereKey($ids)->pluck('id')->all();
                if (array_diff($ids, $existing) !== [] || array_diff($ids, $eligible, $old) !== []) {
                    throw ValidationException::withMessages(['fertilizer_ids' => [__('soil_treatments.validation.fertilizers')]]);
                }
                $changed = array_diff($ids, $old) !== [] || array_diff($old, $ids) !== [] || $changed;
                $treatment->fertilizers()->sync($ids);
            }
            $this->advance($treatment, 4, $changed);
            $treatment->saveVersion();
            $this->audit($treatment, $before);

            return $treatment;
        });
    }

    /** @param list<array<string, mixed>> $values */
    private function saveMappings(SoilTreatment $treatment, array $values): bool
    {
        $ids = array_map('intval', array_column($values, 'soil_problem_id'));
        $problems = SoilProblem::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if (count($ids) !== $problems->count()) {
            throw ValidationException::withMessages(['problem_mappings' => [__('soil_treatments.validation.problems')]]);
        }
        $changed = false;
        foreach ($treatment->problemTreatments as $mapping) {
            if (! in_array($mapping->soil_problem_id, $ids, true)) {
                if ($mapping->verification_status !== 'pending' || $mapping->is_active) {
                    abort(409, __('soil_treatments.validation.mapping_remove'));
                }
                $mapping->delete();
                $changed = true;
            }
        }
        foreach ($values as $position => $fields) {
            $mapping = $treatment->problemTreatments->firstWhere('soil_problem_id', (int) $fields['soil_problem_id']) ?? new SoilProblemTreatment;
            $before = $mapping->verification_status;
            $wasNew = ! $mapping->exists;
            $oldEvidence = $mapping->allowed_evidence ?? [];
            $evidence = $fields['allowed_evidence'];
            sort($oldEvidence);
            sort($evidence);
            $fields['allowed_evidence'] = $evidence;
            $mapping->fill(Arr::only($fields, $mapping->getFillable()));
            $material = $wasNew || $oldEvidence !== $evidence || $mapping->isDirty(['recommendation_type', 'applicability_conditions']);
            if (isset($fields['verification_status']) && $fields['verification_status'] !== $before) {
                Gate::authorize('verify-soil-treatments');
                $mapping->verification_status = $fields['verification_status'];
            }
            if (array_key_exists('is_active', $fields)) {
                $mapping->is_active = (bool) $fields['is_active'];
            }
            if ($material && $before !== 'pending') {
                $mapping->verification_status = 'pending';
                $mapping->is_active = false;
            } elseif ($before === 'verified' && $mapping->verification_status !== 'verified') {
                $mapping->is_active = false;
            }
            $problem = $problems->get((int) $fields['soil_problem_id']);
            if ($mapping->is_active && ($mapping->verification_status !== 'verified' || ! $problem->is_active || $problem->verification_status !== 'verified')) {
                throw ValidationException::withMessages(['problem_mappings.'.$position.'.is_active' => [__('soil_treatments.validation.mapping_active')]]);
            }
            $treatment->problemTreatments()->save($mapping);
            $this->audit($treatment, $before, $mapping);
            $changed = $material || $changed;
        }

        return $changed;
    }

    /** @return array<string, list<string>> */
    private function basicErrors(SoilTreatment $treatment): array
    {
        return Validator::make(Arr::only($treatment->getAttributes(), $treatment->getFillable()), [
            'slug' => ['required', 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'treatment_type' => ['required', Rule::in(SoilTreatment::TYPES)],
            'application_timing' => ['required', Rule::in(SoilTreatment::TIMINGS)],
            'application_days' => [in_array($treatment->application_timing, SoilTreatment::RELATIVE_TIMINGS, true) ? 'required' : 'nullable',
                'integer', 'between:1,65535'],
            'sort_order' => ['required', 'integer', 'between:0,65535'],
            'requires_soil_test' => ['boolean'], 'requires_expert_review' => ['boolean'],
        ])->errors()->toArray();
    }

    /** @return list<int> */
    public function eligibleFertilizerIds(SoilTreatment $treatment): array
    {
        return $treatment->fertilizers->isEmpty() ? [] : Fertilizer::query()->published()
            ->whereKey($treatment->fertilizers->modelKeys())->pluck('fertilizers.id')->all();
    }

    /** @param list<int>|null $eligibleFertilizers @return array<string, list<string>> */
    public function completionErrors(SoilTreatment $treatment, bool $publication = false, ?array $eligibleFertilizers = null): array
    {
        $treatment->loadMissing($this->relations());
        $errors = $this->basicErrors($treatment);
        if ($treatment->completed_step < 4) {
            $errors['completed_step'] = [__('soil_treatments.validation.incomplete')];
        }
        if (! in_array($treatment->application_timing, SoilTreatment::RELATIVE_TIMINGS, true) && $treatment->application_days !== null) {
            $errors['application_days'] = [__('soil_treatments.validation.days_null')];
        }
        foreach (array_keys(config('languages.supported')) as $locale) {
            $translation = $treatment->translations->firstWhere('locale', $locale);
            foreach (['name', 'description'] as $field) {
                if (blank($translation?->$field)) {
                    $errors['translations.'.$locale.'.'.$field] = [__('soil_treatments.validation.translation')];
                }
            }
        }
        if ($treatment->images->count() > config('soil_treatments.images.max_files')) {
            $errors['images'] = [__('soil_treatments.validation.image_count')];
        }
        foreach ($treatment->images as $image) {
            if ($image->sort_order < 0 || $image->sort_order > 65535
                || ! str_starts_with($image->image, 'soil-treatments/'.$treatment->id.'/') || str_contains($image->image, '..')
                || ! Storage::disk(config('soil_treatments.images.disk'))->exists($image->image)) {
                $errors['images'] = [__('soil_treatments.validation.image_saved')];
            }
        }
        foreach ($treatment->problemTreatments as $position => $mapping) {
            $values = $mapping->allowed_evidence;
            if (! is_array($values) || $values === [] || array_diff($values, SoilProblemTreatment::EVIDENCE) !== []
                || ! in_array($mapping->recommendation_type, SoilProblemTreatment::RECOMMENDATION_TYPES, true)
                || ! in_array($mapping->verification_status, SoilProblem::VERIFICATION_STATUSES, true)
                || $mapping->applicability_conditions !== null || $mapping->sort_order < 0 || $mapping->sort_order > 65535 || $mapping->soilProblem === null) {
                $errors['problem_mappings.'.$position] = [__('soil_treatments.validation.mapping_invalid')];
            }
            if ($mapping->is_active && ($mapping->verification_status !== 'verified' || ! $mapping->soilProblem?->is_active || $mapping->soilProblem?->verification_status !== 'verified')) {
                $errors['problem_mappings.'.$position.'.is_active'] = [__('soil_treatments.validation.mapping_active')];
            }
        }
        if ($publication) {
            if ($treatment->verification_status !== 'verified') {
                $errors['requested_is_active'] = [__('soil_treatments.validation.publication')];
            }
            if (array_diff($treatment->fertilizers->modelKeys(), $eligibleFertilizers ?? $this->eligibleFertilizerIds($treatment)) !== []) {
                $errors['fertilizer_ids'] = [__('soil_treatments.validation.fertilizers_publication')];
            }
        }

        return $errors;
    }

    /** @param array<string, list<string>> $errors */
    private function fail(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param array<string, mixed> $input */
    public function complete(SoilTreatment $existing, array $input): SoilTreatment
    {
        return DB::transaction(function () use ($existing, $input): SoilTreatment {
            $current = SoilTreatment::query()->lockForUpdate()->findOrFail($existing->id);
            if ($current->setup_status === 'completed') {
                return $current;
            }
            $treatment = $this->locked($current, $input);
            $this->fail($this->completionErrors($treatment, $treatment->requested_is_active));
            $treatment->setup_status = 'completed';
            $treatment->completed_step = 5;
            $treatment->is_active = $treatment->requested_is_active;
            $treatment->saveVersion();

            return $treatment;
        });
    }

    /** @param array<string, mixed> $input */
    public function setActive(SoilTreatment $existing, array $input): SoilTreatment
    {
        return DB::transaction(function () use ($existing, $input): SoilTreatment {
            $treatment = $this->locked($existing, $input);
            if ($input['is_active']) {
                if ($treatment->setup_status !== 'completed') {
                    throw ValidationException::withMessages(['is_active' => [__('soil_treatments.validation.publication')]]);
                }
                $this->fail($this->completionErrors($treatment, true));
            }
            $treatment->requested_is_active = (bool) $input['is_active'];
            $treatment->is_active = (bool) $input['is_active'];
            $treatment->saveVersion();

            return $treatment;
        });
    }

    /** @param array<string, mixed> $input */
    public function setVerification(SoilTreatment $existing, array $input): SoilTreatment
    {
        Gate::authorize('verify-soil-treatments');

        return DB::transaction(function () use ($existing, $input): SoilTreatment {
            $treatment = $this->locked($existing, $input);
            $before = $treatment->verification_status;
            if ($input['verification_status'] === 'verified') {
                $this->fail($this->completionErrors($treatment));
            }
            $treatment->verification_status = $input['verification_status'];
            if ($treatment->verification_status !== 'verified') {
                $treatment->is_active = false;
                $treatment->requested_is_active = false;
            }
            $treatment->saveVersion();
            $this->audit($treatment, $before);

            return $treatment;
        });
    }

    private function audit(SoilTreatment $treatment, string $before, ?SoilProblemTreatment $mapping = null): void
    {
        $after = $mapping?->verification_status ?? $treatment->verification_status;
        if ($before !== $after) {
            $context = ['soil_treatment_id' => $treatment->id, 'mapping_id' => $mapping?->id, 'admin_user_id' => auth()->id(), 'from' => $before, 'to' => $after];
            DB::afterCommit(fn () => Log::info('Soil treatment verification changed.', $context));
        }
    }

    /** @param array<string, mixed> $input */
    public function delete(SoilTreatment $existing, array $input): bool
    {
        return DB::transaction(function () use ($existing, $input): bool {
            $treatment = $this->locked($existing, $input);
            if ($treatment->setup_status === 'completed' || $treatment->verification_status !== 'pending' || $treatment->is_active
                || $treatment->problemTreatments->contains(fn (SoilProblemTreatment $mapping): bool => $mapping->is_active || $mapping->verification_status !== 'pending')) {
                return false;
            }
            $paths = $treatment->images->pluck('image')->all();
            $treatment->problemTreatments()->delete();
            $treatment->delete();
            DB::afterCommit(fn () => $this->deleteFiles($paths));

            return true;
        });
    }

    /** @param array<string, mixed> $input @param array<string|int, UploadedFile> $files */
    public function saveImages(SoilTreatment $existing, array $input, array $files): SoilTreatment
    {
        $paths = [];
        try {
            return DB::transaction(function () use ($existing, $input, $files, &$paths): SoilTreatment {
                $treatment = $this->locked($existing, $input, 2);
                $before = $treatment->verification_status;
                $owned = $treatment->images->modelKeys();
                $retain = array_map('intval', $input['retain_image_ids'] ?? $owned);
                $remove = array_map('intval', $input['remove_image_ids'] ?? []);
                if (array_diff($retain, $owned) !== [] || array_diff($remove, $owned) !== []
                    || (isset($input['retain_image_ids']) && array_intersect($retain, $remove) !== [])) {
                    throw ValidationException::withMessages(['retain_image_ids' => [__('soil_treatments.validation.image_owner')]]);
                }
                $retain = array_values(array_diff($retain, $remove));
                $tokens = [...array_map(fn (int $id): string => 'id:'.$id, $retain), ...array_map(fn (int|string $key): string => 'new:'.$key, array_keys($files))];
                $order = $input['image_order'] ?? $tokens;
                if (count($tokens) > config('soil_treatments.images.max_files')) {
                    throw ValidationException::withMessages(['images' => [__('soil_treatments.validation.image_count')]]);
                }
                if (count($tokens) !== count($order) || array_diff($tokens, $order) !== [] || array_diff($order, $tokens) !== []) {
                    throw ValidationException::withMessages(['image_order' => [__('soil_treatments.validation.image_order')]]);
                }
                $oldPaths = [];
                foreach ($treatment->images as $image) {
                    if (! in_array($image->id, $retain, true)) {
                        $oldPaths[] = $image->image;
                        $image->delete();
                    }
                }
                $new = [];
                foreach ($files as $key => $file) {
                    $directory = 'soil-treatments/'.$treatment->id;
                    $filename = Str::uuid().'.'.$file->guessExtension();
                    $path = $directory.'/'.$filename;
                    $paths[] = $path;
                    $this->pendingUploads[$path] = ['connection' => $treatment->getConnection()->getName(), 'level' => $treatment->getConnection()->transactionLevel()];
                    if (Storage::disk(config('soil_treatments.images.disk'))->putFileAs($directory, $file, $filename, ['visibility' => 'public']) === false) {
                        throw new RuntimeException('Unable to store soil treatment image.');
                    }
                    $new['new:'.$key] = $treatment->images()->create(['image' => $path, 'sort_order' => 0]);
                }
                foreach ($order as $position => $token) {
                    $image = $new[$token] ?? $treatment->images->firstWhere('id', (int) substr($token, 3));
                    $image->sort_order = $position;
                    $image->save();
                }
                $this->advance($treatment, 2, $files !== [] || $oldPaths !== []);
                $treatment->saveVersion();
                $this->audit($treatment, $before);
                DB::afterCommit(fn () => $this->deleteFiles($oldPaths));

                return $treatment;
            });
        } catch (Throwable $exception) {
            $this->deleteFiles($paths);
            foreach ($paths as $path) {
                unset($this->pendingUploads[$path]);
            }
            throw $exception;
        }
    }

    /** @param list<string> $paths */
    private function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (! preg_match('#^soil-treatments/[1-9][0-9]*/[a-zA-Z0-9-]+\.(?:jpg|jpeg|png|webp)$#D', $path)) {
                continue;
            }
            try {
                if (DB::table('soil_treatment_images')->where('image', $path)->exists()) {
                    continue;
                }
                if (! Storage::disk(config('soil_treatments.images.disk'))->delete($path)) {
                    Log::warning('Soil treatment image cleanup failed.');
                }
            } catch (Throwable $exception) {
                Log::warning('Soil treatment image cleanup failed.', ['exception_type' => $exception::class]);
            }
        }
    }

    public function committed(TransactionCommitted $event): void
    {
        foreach ($this->pendingUploads as $path => $upload) {
            if ($upload['connection'] !== $event->connectionName) {
                continue;
            }
            if ($event->connection->transactionLevel() === 0) {
                unset($this->pendingUploads[$path]);
            } else {
                $this->pendingUploads[$path]['level'] = min($upload['level'], $event->connection->transactionLevel());
            }
        }
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        foreach ($this->pendingUploads as $path => $upload) {
            if ($upload['connection'] === $event->connectionName && $upload['level'] > $event->connection->transactionLevel()) {
                $this->deleteFiles([$path]);
                unset($this->pendingUploads[$path]);
            }
        }
    }
}
