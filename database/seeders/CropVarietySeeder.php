<?php

namespace Database\Seeders;

use App\Models\Crop;
use App\Models\CropVariety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;

class CropVarietySeeder extends Seeder
{
    public const FILE = 'data/varieties/Bhoomitraa_Varieties_232.json';

    public function run(): void
    {
        $filePath = database_path(self::FILE);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Crop varieties file is missing or unreadable: '.$filePath);
        }

        try {
            $records = File::json($filePath, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid crop varieties JSON: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('The crop varieties JSON must contain a list of varieties.');
        }

        $counts = ['Created' => 0, 'Existing skipped' => 0, 'Duplicates skipped' => 0, 'Conflicts skipped' => 0,
            'Missing crops' => 0, 'Invalid records' => 0, 'Missing maturity values' => 0, 'Translations inserted' => 0];
        $valid = [];
        foreach ($records as $index => $record) {
            $label = 'Variety #'.($index + 1);
            $validator = Validator::make(['variety' => $record], [
                'variety' => ['required', 'array'],
                'variety.crop_slug' => ['required', 'string', 'max:255'],
                'variety.slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
                'variety.variety_code' => ['required', 'string', 'max:50'],
                'variety.is_active' => ['required', 'boolean'],
                'variety.maturity_days_min' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
                'variety.maturity_days_max' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
                'variety.translations' => ['required', 'array', 'list', 'size:2'],
                'variety.translations.*' => ['required', 'array:locale,name,description,region_notes'],
                'variety.translations.*.locale' => ['required', 'distinct', Rule::in(CropVariety::REQUIRED_LOCALES)],
                'variety.translations.*.name' => ['required', 'string', 'max:255'],
                'variety.translations.*.description' => ['nullable', 'string', 'max:65535'],
                'variety.translations.*.region_notes' => ['nullable', 'string', 'max:255'],
            ]);

            if ($validator->fails()) {
                $counts['Invalid records']++;
                $this->command?->warn($label.': '.implode(' ', $validator->errors()->all()));

                continue;
            }

            $record = $validator->validated()['variety'];
            $label = $record['crop_slug'].'/'.$record['slug'];
            $min = $record['maturity_days_min'] ?? null;
            $max = $record['maturity_days_max'] ?? null;
            if ($min !== null && $max !== null && (int) $min > (int) $max) {
                $counts['Invalid records']++;
                $this->command?->warn($label.': maturity_days_min exceeds maturity_days_max.');

                continue;
            }

            if ($min === null || $max === null) {
                $counts['Missing maturity values']++;
                $missing = array_keys(array_filter(['maturity_days_min' => $min, 'maturity_days_max' => $max], fn ($value): bool => $value === null));
                $this->command?->warn($label.': skipped because '.implode(', ', $missing).' is missing.');

                continue;
            }

            $valid[] = $record;
        }

        DB::transaction(function () use ($valid, &$counts): void {
            $crops = Crop::query()->whereIn('slug', array_column($valid, 'crop_slug'))->get(['id', 'slug'])->keyBy('slug');
            $existing = CropVariety::query()->whereIn('crop_id', $crops->pluck('id'))->get(['id', 'crop_id', 'slug', 'variety_code']);
            $bySlug = $existing->keyBy(fn (CropVariety $variety): string => $variety->crop_id.':'.strtolower($variety->slug));
            $byCode = $existing->whereNotNull('variety_code')->keyBy(fn (CropVariety $variety): string => $variety->crop_id.':'.strtoupper($variety->variety_code));
            $seenSlugs = [];
            $seenCodes = [];
            foreach ($valid as $record) {
                $label = $record['crop_slug'].'/'.$record['slug'];
                $crop = $crops->get($record['crop_slug']);
                if ($crop === null) {
                    $counts['Missing crops']++;
                    $this->command?->warn($label.': crop does not exist.');

                    continue;
                }

                $slugKey = $crop->id.':'.$record['slug'];
                $codeKey = $crop->id.':'.strtoupper($record['variety_code']);
                if (isset($seenSlugs[$slugKey]) || isset($seenCodes[$codeKey])) {
                    $counts['Duplicates skipped']++;
                    $this->command?->warn($label.': duplicate slug or variety code in the JSON.');

                    continue;
                }
                $seenSlugs[$slugKey] = $seenCodes[$codeKey] = true;
                $slugMatch = $bySlug->get($slugKey);
                $codeMatch = $byCode->get($codeKey);
                if ($slugMatch !== null && $codeMatch !== null && ! $slugMatch->is($codeMatch)) {
                    $counts['Conflicts skipped']++;
                    $this->command?->warn($label.': slug and variety code match different existing varieties.');

                    continue;
                }
                if ($slugMatch !== null || $codeMatch !== null) {
                    $counts['Existing skipped']++;

                    continue;
                }

                if ($record['is_active']) {
                    $this->command?->warn($label.': imported inactive. A verified maturity source is required for publication.');
                }

                $variety = CropVariety::query()->create([
                    ...Arr::only($record, ['slug', 'variety_code', 'maturity_days_min', 'maturity_days_max']),
                    'crop_id' => $crop->id,
                    'is_active' => true,
                ]);
                $variety->translations()->createMany($record['translations']);
                $counts['Created']++;
                $counts['Translations inserted'] += count($record['translations']);
            }
        });

        foreach (['Total varieties' => count($records), ...$counts] as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
    }
}
