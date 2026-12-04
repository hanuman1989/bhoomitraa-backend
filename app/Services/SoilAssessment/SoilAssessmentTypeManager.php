<?php

namespace App\Services\SoilAssessment;

use App\Models\SoilAssessmentType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SoilAssessmentTypeManager
{
    public function save(?SoilAssessmentType $option, array $input): SoilAssessmentType
    {
        return DB::transaction(function () use ($option, $input): SoilAssessmentType {
            $option = $option === null ? new SoilAssessmentType : SoilAssessmentType::query()->lockForUpdate()->findOrFail($option->id);
            $wasReserved = $option->exists && in_array($option->slug, SoilAssessmentType::RESERVED, true);
            $referenced = $option->exists && $option->hasReferences();
            $option->fill(Arr::only($input, ['assessment_type', 'slug', 'sort_order', 'status']));
            if (! SoilAssessmentType::supportsReserved($option->assessment_type, $option->slug)) {
                throw ValidationException::withMessages(['slug' => ['This reserved option is not supported for this category.']]);
            }
            if ($option->exists && ($wasReserved || $referenced) && $option->isDirty(['assessment_type', 'slug'])) {
                throw ValidationException::withMessages(['slug' => ['Referenced and reserved option identifiers cannot be changed.']]);
            }
            if (in_array($option->slug, SoilAssessmentType::RESERVED, true) && $option->status === false) {
                throw ValidationException::withMessages(['status' => ['Reserved options must remain available.']]);
            }
            $translations = $input['translations'] ?? [];
            $option->loadMissing('translations');
            foreach (array_unique(['en', 'hi', ...array_keys($translations)]) as $locale) {
                $title = $translations[$locale]['title'] ?? $option->translations->firstWhere('locale', $locale)?->title;
                if (blank($title)) {
                    throw ValidationException::withMessages(["translations.$locale.title" => ['A nonempty '.$locale.' title is required.']]);
                }
            }
            $option->save();
            foreach ($translations as $locale => $values) {
                $option->translations()->updateOrCreate(['locale' => $locale], Arr::only($values, ['title', 'short_description', 'description']));
            }

            return $option->load('translations');
        }, attempts: 3);
    }

    public function delete(SoilAssessmentType $option): bool
    {
        return DB::transaction(function () use ($option): bool {
            $option = SoilAssessmentType::query()->lockForUpdate()->findOrFail($option->id);
            if (in_array($option->slug, SoilAssessmentType::RESERVED, true) || $option->hasReferences()) {
                return false;
            }
            $image = $option->image;
            $option->delete();
            DB::afterCommit(fn () => $this->deleteImage($image));

            return true;
        }, attempts: 3);
    }

    public function saveImage(SoilAssessmentType $option, UploadedFile $image): SoilAssessmentType
    {
        $path = Storage::disk(config('soil_assessment.images.disk'))->putFile('soil-assessment-types', $image);
        if ($path === false) {
            throw new RuntimeException('Unable to store the soil assessment option image.');
        }
        try {
            return DB::transaction(function () use ($option, $path): SoilAssessmentType {
                $option = SoilAssessmentType::query()->lockForUpdate()->findOrFail($option->id);
                $old = $option->image;
                $option->update(['image' => $path]);
                DB::afterCommit(fn () => $this->deleteImage($old));

                return $option->load('translations');
            });
        } catch (Throwable $exception) {
            Storage::disk(config('soil_assessment.images.disk'))->delete($path);
            throw $exception;
        }
    }

    public function imageUrl(?string $image): ?string
    {
        return match (true) {
            $image === null => null,
            str_starts_with($image, '/images/soil-assessment/') => $image,
            str_starts_with($image, 'soil-assessment-types/') => Storage::disk(config('soil_assessment.images.disk'))->url($image),
            default => null,
        };
    }

    private function deleteImage(?string $path): void
    {
        if ($path === null || ! str_starts_with($path, 'soil-assessment-types/') || SoilAssessmentType::query()->where('image', $path)->exists()) {
            return;
        }
        try {
            Storage::disk(config('soil_assessment.images.disk'))->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
