<?php

namespace App\Services;

use App\Models\SoilProblem;
use App\Models\SoilProblemTranslation;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SoilProblemManager
{
    /** @var array<string, array{connection: string, level: int, problem_id: int}> */
    private array $pendingUploads = [];

    /** @param array<string, mixed> $input */
    public function save(?SoilProblem $existing, array $input): SoilProblem
    {
        $paths = [];
        try {
            return DB::transaction(function () use ($existing, $input, &$paths): SoilProblem {
                $problem = $existing === null ? new SoilProblem : $this->locked($existing);
                $before = $problem->verification_status;
                $problem->fill(Arr::only($input, $problem->getFillable()));
                if ($problem->exists && $problem->isDirty('slug')) {
                    throw ValidationException::withMessages(['slug' => [__('soil_problems.validation.stable_slug')]]);
                }
                $material = $problem->isDirty(['problem_type', 'default_priority']);
                $problem->loadMissing('translations');
                foreach ($input['translations'] ?? [] as $locale => $fields) {
                    $translation = $problem->translations->firstWhere('locale', $locale);
                    if ($translation === null) {
                        $translation = new SoilProblemTranslation(['locale' => $locale]);
                        $problem->translations->push($translation);
                    }
                    $translation->fill(Arr::only($fields, SoilProblem::TRANSLATABLE));
                    $material = $translation->isDirty(SoilProblem::TRANSLATABLE) || $material;
                }
                $this->ensureComplete($problem);
                if (isset($input['verification_status']) && $input['verification_status'] !== $before) {
                    Gate::authorize('verify-soil-problems');
                    $problem->verification_status = $input['verification_status'];
                }
                if (array_key_exists('is_active', $input)) {
                    $problem->is_active = (bool) $input['is_active'];
                }
                $oldImage = $problem->image;
                $image = $input['image'] ?? null;
                $removeImage = (bool) ($input['remove_image'] ?? false);
                $material = $image instanceof UploadedFile || ($removeImage && $oldImage !== null) || $material;
                if ($existing !== null && $before !== 'pending' && $material) {
                    $problem->verification_status = 'pending';
                    $problem->is_active = false;
                } elseif ($before === 'verified' && $problem->verification_status !== 'verified') {
                    $problem->is_active = false;
                } elseif ($problem->verification_status !== 'verified') {
                    if ($problem->is_active && ! ($existing?->is_active && ! array_key_exists('is_active', $input))) {
                        throw ValidationException::withMessages(['is_active' => [__('soil_problems.validation.active_verified')]]);
                    }
                    $problem->is_active = false;
                }
                $problem->save();
                foreach ($input['translations'] ?? [] as $locale => $fields) {
                    $problem->translations()->updateOrCreate(['locale' => $locale], Arr::only($fields, SoilProblem::TRANSLATABLE));
                }
                if ($image instanceof UploadedFile) {
                    $path = 'soil-problems/'.Str::uuid().'.'.$image->guessExtension();
                    $paths[] = $path;
                    $this->pendingUploads[$path] = ['connection' => $problem->getConnection()->getName(),
                        'level' => $problem->getConnection()->transactionLevel(), 'problem_id' => $problem->id];
                    if (Storage::disk(config('soil_problems.images.disk'))->putFileAs('soil-problems', $image, basename($path), ['visibility' => 'public']) === false) {
                        throw new RuntimeException('Unable to store the soil problem image.');
                    }
                    $problem->image = $path;
                } elseif ($removeImage) {
                    $problem->image = null;
                }
                $problem->touch();
                if ($oldImage !== $problem->image) {
                    $this->cleanupAfterCommit($problem, $oldImage);
                }
                $this->auditVerification($problem, $before);

                return $problem->load('translations');
            });
        } catch (Throwable $exception) {
            foreach ($paths as $path) {
                $this->deleteImage($path);
                unset($this->pendingUploads[$path]);
            }
            throw $exception;
        }
    }

    public function setActive(SoilProblem $existing, bool $active): SoilProblem
    {
        return DB::transaction(function () use ($existing, $active): SoilProblem {
            $problem = $this->locked($existing);
            if ($active) {
                if ($problem->verification_status !== 'verified') {
                    throw ValidationException::withMessages(['is_active' => [__('soil_problems.validation.active_verified')]]);
                }
                $this->ensureComplete($problem);
            }
            $problem->is_active = $active;
            $problem->save();

            return $problem;
        });
    }

    public function setVerification(SoilProblem $existing, string $status): SoilProblem
    {
        Gate::authorize('verify-soil-problems');

        return DB::transaction(function () use ($existing, $status): SoilProblem {
            $problem = $this->locked($existing);
            $before = $problem->verification_status;
            if ($status === 'verified') {
                $this->ensureComplete($problem);
            }
            $problem->verification_status = $status;
            if ($status !== 'verified') {
                $problem->is_active = false;
            }
            $problem->save();
            $this->auditVerification($problem, $before);

            return $problem;
        });
    }

    public function delete(SoilProblem $existing): bool
    {
        return DB::transaction(function () use ($existing): bool {
            $problem = $this->locked($existing);
            if ($problem->is_active || $problem->verification_status === 'verified') {
                return false;
            }
            $problem->delete();
            $this->cleanupAfterCommit($problem, $problem->image);

            return true;
        });
    }

    public function imageUrl(?string $path): ?string
    {
        return $path === null ? null : Storage::disk(config('soil_problems.images.disk'))->url($path);
    }

    private function locked(SoilProblem $problem): SoilProblem
    {
        return SoilProblem::query()->lockForUpdate()->with('translations')->findOrFail($problem->id);
    }

    private function ensureComplete(SoilProblem $problem): void
    {
        foreach (array_keys(config('languages.supported')) as $locale) {
            $translation = $problem->translations->firstWhere('locale', $locale);
            foreach (['name', 'description'] as $field) {
                if (blank($translation?->$field)) {
                    throw ValidationException::withMessages(['translations.'.$locale.'.'.$field => [
                        __('soil_problems.validation.complete', ['locale' => $locale, 'field' => $field]),
                    ]]);
                }
            }
        }
    }

    private function auditVerification(SoilProblem $problem, string $before): void
    {
        if ($before === $problem->verification_status) {
            return;
        }
        $context = ['soil_problem_id' => $problem->id, 'admin_user_id' => auth()->id(),
            'from' => $before, 'to' => $problem->verification_status];
        DB::afterCommit(fn () => Log::info('Soil problem verification changed.', $context));
    }

    private function cleanupAfterCommit(SoilProblem $problem, ?string $path): void
    {
        $connection = $problem->getConnectionName();
        DB::afterCommit(fn () => $this->deleteImage($path, $connection));
    }

    private function deleteImage(?string $path, ?string $connection = null): void
    {
        if ($path === null || ! str_starts_with($path, 'soil-problems/') || str_contains($path, '..')) {
            return;
        }
        try {
            if (SoilProblem::on($connection)->where('image', $path)->exists()) {
                return;
            }
            if (! Storage::disk(config('soil_problems.images.disk'))->delete($path)) {
                Log::warning('Soil problem image cleanup failed.');
            }
        } catch (Throwable $exception) {
            Log::warning('Soil problem image cleanup failed.', ['exception_type' => $exception::class]);
        }
    }

    public function committed(TransactionCommitted $event): void
    {
        $level = $event->connection->transactionLevel();
        foreach ($this->pendingUploads as $path => $upload) {
            if ($upload['connection'] !== $event->connectionName) {
                continue;
            }
            if ($level === 0) {
                unset($this->pendingUploads[$path]);
            } else {
                $this->pendingUploads[$path]['level'] = min($upload['level'], $level);
            }
        }
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        foreach ($this->pendingUploads as $path => $upload) {
            if ($upload['connection'] === $event->connectionName && $upload['level'] > $event->connection->transactionLevel()) {
                $this->deleteImage($path, $upload['connection']);
                unset($this->pendingUploads[$path]);
            }
        }
    }
}
