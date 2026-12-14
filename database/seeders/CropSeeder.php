<?php

namespace Database\Seeders;

use App\Models\Crop;
use App\Models\CropCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class CropSeeder extends Seeder
{
    public const FILE = 'seeders/data/Bhoomitraa_Crops_52.json';

    public function run(): void
    {
        try {
            $records = File::json(database_path(self::FILE), JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not read crop seed JSON: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('The crop seed JSON must contain a list of crops.');
        }

        $counts = ['Newly inserted crops' => 0, 'Existing crops skipped' => 0, 'Duplicate records skipped' => 0,
            'Missing categories' => 0, 'Conflicting records' => 0, 'Invalid records' => 0,
            'English translations inserted' => 0, 'Hindi translations inserted' => 0, 'Total translations inserted' => 0, 'Failed records' => 0];
        $crops = [];
        $seenSlugs = [];
        $seenCodes = [];
        foreach ($records as $index => $record) {
            $label = $this->label($record, $index);
            $validator = Validator::make(['crop' => $record], [
                'crop' => ['required', 'array'],
                'crop.category_slug' => ['required', 'string', 'max:255'],
                'crop.slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
                'crop.crop_code' => ['required', 'string', 'max:50'],
                'crop.scientific_name' => ['nullable', 'string', 'max:255'],
                'crop.crop_color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
                'crop.image' => ['nullable', 'string', 'max:500'],
                'crop.is_recommendate' => ['required', 'boolean'],
                'crop.is_active' => ['sometimes', 'required', 'boolean'],
                'crop.ai_diagnosis_enabled' => ['sometimes', 'required', 'boolean'],
                'crop.translations' => ['required', 'array', 'list', 'size:2'],
                'crop.translations.*' => ['required', 'array:locale,name,description'],
                'crop.translations.*.locale' => ['required', 'distinct', Rule::in(Crop::REQUIRED_LOCALES)],
                'crop.translations.*.name' => ['required', 'string', 'max:255'],
                'crop.translations.*.description' => ['nullable', 'string', 'max:65535'],
            ]);

            if ($validator->fails()) {
                $counts['Invalid records']++;
                $this->command?->warn($label.': '.implode(' ', $validator->errors()->all()));

                continue;
            }

            $crop = $validator->validated()['crop'];
            $code = strtoupper($crop['crop_code']);
            $duplicate = isset($seenSlugs[$crop['slug']]) || isset($seenCodes[$code]);
            $seenSlugs[$crop['slug']] = $seenCodes[$code] = true;
            if ($duplicate) {
                $counts['Duplicate records skipped']++;
                $this->command?->warn($label.': duplicate slug or crop code in the JSON.');

                continue;
            }

            $crops[] = [$crop, $label];
        }

        $label = 'preloading crops';
        $writes = 0;
        try {
            DB::transaction(function () use ($crops, &$counts, &$label, &$writes): void {
                $data = array_column($crops, 0);
                $categories = CropCategory::query()->whereIn('slug', array_column($data, 'category_slug'))->pluck('id', 'slug');
                $slugs = array_column($data, 'slug');
                $codes = array_column($data, 'crop_code');
                $existing = Crop::query()->with('translations')
                    ->where(fn (Builder $query): Builder => $query->whereIn(DB::raw('LOWER(slug)'), $slugs)
                        ->orWhereIn(DB::raw('UPPER(crop_code)'), array_map('strtoupper', $codes)))
                    ->get();
                $bySlug = $existing->keyBy(fn (Crop $crop): string => strtolower($crop->slug));
                $byCode = $existing->whereNotNull('crop_code')->keyBy(fn (Crop $crop): string => strtoupper($crop->crop_code));

                foreach ($crops as [$record, $label]) {
                    $categoryId = $categories->get($record['category_slug']);
                    if ($categoryId === null) {
                        $counts['Missing categories']++;
                        $this->command?->warn($label.': missing category '.$record['category_slug'].'.');

                        continue;
                    }

                    $slugMatch = $bySlug->get($record['slug']);
                    $codeMatch = $byCode->get(strtoupper($record['crop_code']));
                    if ($slugMatch !== null && $codeMatch !== null && ! $slugMatch->is($codeMatch)) {
                        $counts['Conflicting records']++;
                        $this->command?->warn($label.': slug and crop code match different crops.');

                        continue;
                    }

                    $crop = $slugMatch ?? $codeMatch;
                    $translations = collect($record['translations']);
                    if ($crop !== null) {
                        $counts['Existing crops skipped']++;
                        if ($slugMatch === null || $codeMatch === null) {
                            $this->command?->warn($label.': one identifier already exists; both must match to add translations.');

                            continue;
                        }

                        $translations = $translations->whereNotIn('locale', $crop->translations->pluck('locale'));
                        $this->command?->warn($label.': existing crop preserved'.($translations->isEmpty() ? '.' : '; adding missing translations.'));
                        if ($translations->isEmpty()) {
                            continue;
                        }
                        $writes++;
                    } else {
                        $writes++;
                        $crop = Crop::query()->create([
                            ...Arr::only($record, ['slug', 'scientific_name', 'crop_code', 'crop_color', 'is_recommendate']),
                            'category_id' => $categoryId,
                            'is_active' => true,
                            'ai_diagnosis_enabled' => false,
                        ]);
                        $counts['Newly inserted crops']++;
                    }

                    foreach ($translations as $attributes) {
                        $translation = $crop->wasRecentlyCreated
                            ? $crop->translations()->create($attributes)
                            : $crop->translations()->firstOrCreate(['locale' => $attributes['locale']], Arr::only($attributes, ['name', 'description']));
                        if ($translation->wasRecentlyCreated) {
                            $counts[$attributes['locale'] === 'en' ? 'English translations inserted' : 'Hindi translations inserted']++;
                            $counts['Total translations inserted']++;
                        }
                    }
                }
            });
        } catch (Throwable $exception) {
            $counts['Failed records'] = max(1, $writes);
            foreach (['Newly inserted crops', 'English translations inserted', 'Hindi translations inserted', 'Total translations inserted'] as $key) {
                $counts[$key] = 0;
            }
            $this->report(count($records), $counts);

            throw new RuntimeException("Crop import failed at {$label}. All writes were rolled back.", previous: $exception);
        }

        $this->report(count($records), $counts);
    }

    private function label(mixed $record, int $index): string
    {
        $name = data_get($record, 'translations.0.name') ?? data_get($record, 'slug');

        return 'Crop #'.($index + 1).(is_string($name) ? ' ('.$name.')' : '');
    }

    /** @param array<string, int> $counts */
    private function report(int $total, array $counts): void
    {
        foreach (['Total crops found in JSON' => $total, ...$counts] as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
    }
}
