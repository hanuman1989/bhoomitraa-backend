<?php

namespace Database\Seeders\stagesAndActivities;

use App\Models\ActivityCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;

class ActivityCategorySeeder extends Seeder
{
    public const FILE = 'data/activity-categories/activity_categories_with_translations_36.json';

    public function run(): void
    {
        $filePath = database_path(self::FILE);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Activity category JSON is missing or unreadable: '.$filePath);
        }

        try {
            $records = File::json($filePath, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid activity category JSON: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('The activity category JSON must contain a list of records.');
        }

        $valid = [];
        $skipped = $invalid = 0;
        foreach ($records as $index => $record) {
            $validator = Validator::make(['category' => $record], [
                'category' => ['required', 'array'],
                'category.slug' => ['required', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::notIn(ActivityCategory::UNRELEASED_SLUGS)],
                'category.icon' => ['present', 'nullable', 'string', 'max:100', Rule::in(ActivityCategory::SUPPORTED_ICONS)],
                'category.created_at' => ['nullable', 'date_format:Y-m-d H:i:s.u,Y-m-d H:i:s'],
                'category.updated_at' => ['nullable', 'date_format:Y-m-d H:i:s.u,Y-m-d H:i:s'],
                'category.translation' => ['required', 'array', 'list', 'size:2'],
                'category.translation.*' => ['required', 'array:locale,name,description'],
                'category.translation.*.locale' => ['required', 'distinct', Rule::in(ActivityCategory::REQUIRED_LOCALES)],
                'category.translation.*.name' => ['required', 'string', 'max:150'],
                'category.translation.*.description' => ['nullable', 'string', 'max:65535'],
            ]);
            if ($validator->fails()) {
                $invalid++;
                $skipped++;
                $this->command?->warn('Activity category #'.($index + 1).': '.implode(' ', $validator->errors()->all()));

                continue;
            }

            $category = $validator->validated()['category'];
            $slug = $category['slug'];
            if (isset($valid[$slug])) {
                $skipped++;
                $this->command?->warn("Skipped duplicate activity category {$slug}.");

                continue;
            }
            $valid[$slug] = $category;
        }

        $counts = DB::transaction(fn (): array => $this->import($valid));
        foreach (['Total activity categories processed' => count($records), ...$counts, 'Skipped records' => $skipped, 'Invalid records' => $invalid] as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $records
     * @return array<string, int>
     */
    private function import(array $records): array
    {
        $counts = ['Activity categories created' => 0, 'Activity categories updated' => 0, 'Translations created' => 0, 'Translations updated' => 0];
        $existing = ActivityCategory::query()->whereIn('slug', array_keys($records))->with('translations')
            ->orderBy('id')->lockForUpdate()->get()->keyBy(fn (ActivityCategory $category): string => strtolower($category->slug));

        foreach ($records as $slug => $record) {
            $category = $existing->get($slug) ?? new ActivityCategory(['slug' => $slug]);
            $category->fill(['icon' => $record['icon'], 'is_system' => true, 'is_active' => true]);
            if (! $category->exists) {
                foreach (['created_at', 'updated_at'] as $field) {
                    if (isset($record[$field])) {
                        $category->{$field} = $record[$field];
                    }
                }
            }
            $category->save();
            if ($category->wasRecentlyCreated) {
                $counts['Activity categories created']++;
            } elseif ($category->wasChanged()) {
                $counts['Activity categories updated']++;
            }

            $translations = $category->relationLoaded('translations') ? $category->translations->keyBy('locale') : collect();
            foreach ($record['translation'] as $values) {
                $attributes = ['name' => $values['name'], 'description' => $values['description'] ?? null];
                $translation = $translations->get($values['locale']);
                if ($translation === null) {
                    $category->translations()->create(['locale' => $values['locale'], ...$attributes]);
                    $counts['Translations created']++;
                } else {
                    $translation->update($attributes);
                    $counts['Translations updated'] += (int) $translation->wasChanged();
                }
            }
        }

        return $counts;
    }
}
