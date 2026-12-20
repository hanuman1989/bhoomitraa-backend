<?php

namespace App\Services;

use App\Models\Crop;
use App\Models\CropVariety;
use App\Models\Seed;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SeedManager
{
    /** @var array<string, array{connection: string, level: int, seed_id: int}> */
    private array $pendingUploads = [];

    /** @param array<string, mixed> $input @param array<string|int, UploadedFile> $files */
    public function save(array $input, ?Seed $existing = null, array $files = []): Seed
    {
        $paths = [];
        $seedId = $existing?->id ?? 0;
        try {
            return DB::transaction(function () use ($input, $existing, $files, &$paths, &$seedId): Seed {
                $seed = $existing === null ? new Seed : Seed::query()->lockForUpdate()->findOrFail($existing->id);
                $seed->fill(Arr::only($input, $seed->getFillable()));
                if (! Crop::query()->whereKey($seed->crop_id)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['crop_id' => ['Select an existing crop.']]);
                }
                if ($seed->crop_variety_id !== null && ! CropVariety::query()->whereKey($seed->crop_variety_id)
                    ->where('crop_id', $seed->crop_id)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['crop_variety_id' => [__('seeds.validation.variety')]]);
                }
                $seed->save();
                $seedId = $seed->id;
                foreach ($input['translations'] ?? [] as $locale => $fields) {
                    $seed->translations()->updateOrCreate(['locale' => $locale], Arr::only($fields, ['name', 'description']));
                }
                $this->saveImages($seed, $input, $files, $paths);
                $seed->touch();

                return $seed->load(['translations', 'images', 'primaryImage', 'crop.translations', 'cropVariety.translations']);
            });
        } catch (Throwable $exception) {
            $this->deleteImageFiles($paths, $seedId);
            foreach ($paths as $path) {
                unset($this->pendingUploads[$path]);
            }
            throw $exception;
        }
    }

    /** Hard delete of an inactive seed; image files go only after the outermost commit. */
    public function delete(Seed $seed): void
    {
        DB::transaction(function () use ($seed): void {
            $seed = Seed::query()->lockForUpdate()->findOrFail($seed->id);
            abort_if($seed->is_active, 409, 'Deactivate the seed before deleting it.');
            $paths = $seed->images()->pluck('image_path')->all();
            $seed->translations()->delete();
            $seed->images()->delete();
            $seed->delete();
            DB::afterCommit(fn () => $this->deleteImageFiles($paths, $seed->id));
        });
    }

    /** @param array<string, mixed> $input @param array<string|int, UploadedFile> $files @param list<string> $paths */
    private function saveImages(Seed $seed, array $input, array $files, array &$paths): void
    {
        $seed->load('images');
        $plan = $this->imagePlan($seed, [...$input, 'images' => $files]);
        $oldPaths = [];
        foreach ($seed->images as $image) {
            if (! in_array($image->id, $plan['retain'], true)) {
                $oldPaths[] = $image->image_path;
                $image->delete();
            }
        }
        $new = [];
        foreach ($files as $key => $file) {
            $directory = 'seeds/'.$seed->id;
            $filename = Str::uuid().'.'.$file->guessExtension();
            $path = $directory.'/'.$filename;
            $paths[] = $path;
            $this->pendingUploads[$path] = ['connection' => $seed->getConnection()->getName(),
                'level' => $seed->getConnection()->transactionLevel(), 'seed_id' => $seed->id];
            if (Storage::disk(config('filesystems.seed_images_disk'))->putFileAs($directory, $file, $filename, ['visibility' => 'public']) === false) {
                throw new RuntimeException('Unable to store seed image.');
            }
            $new['new:'.$key] = $seed->images()->create(['image_path' => $path, 'sort_order' => 0]);
        }
        foreach ($plan['order'] as $position => $token) {
            $image = $new[$token] ?? $seed->images->firstWhere('id', (int) substr($token, 3));
            $image->sort_order = $position + 1;
            $image->save();
        }
        DB::afterCommit(fn () => $this->deleteImageFiles($oldPaths, $seed->id));
    }

    /** Upload compensation follows the existing SowingMethodManager pattern for outer transaction rollbacks. */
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
                $this->deleteImageFiles([$path], $upload['seed_id']);
                unset($this->pendingUploads[$path]);
            }
        }
    }

    /** @param array<string, mixed> $input @return array{retain: list<int>, order: list<string>} */
    private function imagePlan(Seed $seed, array $input): array
    {
        $owned = $seed->images->modelKeys();
        $retain = array_map('intval', $input['retain_image_ids'] ?? $owned);
        $remove = array_map('intval', $input['remove_image_ids'] ?? []);
        $errors = [];
        if (array_diff($retain, $owned) !== []) {
            $errors['retain_image_ids'] = ['Every retained image ID must belong to this seed.'];
        }
        if (array_diff($remove, $owned) !== []) {
            $errors['remove_image_ids'] = ['Every removed image ID must belong to this seed.'];
        }
        if (isset($input['retain_image_ids']) && array_intersect($retain, $remove) !== []) {
            $errors['remove_image_ids'] = ['An image cannot be both retained and removed.'];
        }
        $retain = array_values(array_diff(array_intersect($owned, $retain), $remove));
        $tokens = [...array_map(fn (int $id): string => 'id:'.$id, $retain), ...array_map(fn (int|string $key): string => 'new:'.$key, array_keys($input['images'] ?? []))];
        $order = $input['image_order'] ?? $tokens;
        if (count($tokens) > Seed::MAX_IMAGES) {
            $errors['images'] = ['A seed may have at most eight images.'];
        }
        if (count($tokens) !== count($order) || array_diff($tokens, $order) !== [] || array_diff($order, $tokens) !== []) {
            $errors['image_order'] = ['Order must contain every retained and newly uploaded image exactly once.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['retain' => $retain, 'order' => $order];
    }

    /** @param list<string> $paths */
    private function deleteImageFiles(array $paths, int $seedId): void
    {
        foreach ($paths as $path) {
            if (! str_starts_with($path, 'seeds/'.$seedId.'/') || str_contains($path, '..')) {
                Log::warning('Skipped invalid seed image cleanup path.', ['seed_id' => $seedId]);

                continue;
            }
            try {
                if (! Storage::disk(config('filesystems.seed_images_disk'))->delete($path)) {
                    Log::warning('Seed image cleanup failed.', ['seed_id' => $seedId]);
                }
            } catch (Throwable $exception) {
                Log::warning('Seed image cleanup failed.', ['seed_id' => $seedId, 'exception_type' => $exception::class]);
            }
        }
    }
}
