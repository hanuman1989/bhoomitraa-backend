<?php

namespace Database\Seeders\stagesAndActivities;

use App\Models\Crop;
use App\Models\CropStage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;

abstract class CropStageSeeder extends Seeder
{
    /** Path of the crop's stage JSON, relative to the database directory. */
    public const FILE = '';

    public function run(): void
    {
        $filePath = database_path(static::FILE);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Crop stage JSON is missing or unreadable: '.$filePath);
        }

        try {
            $records = File::json($filePath, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid crop stage JSON: '.$exception->getMessage(), previous: $exception);
        }

        $stages = Validator::make(['stages' => $records], [
            'stages' => ['required', 'array', 'list'],
            'stages.*' => ['required', 'array'],
            'stages.*.crop_slug' => ['required', 'string', 'max:255'],
            'stages.*.code' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'stages.*.sequence' => ['required', 'integer', 'between:1,65535'],
            'stages.*.created_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'stages.*.updated_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'stages.*.translation' => ['required', 'array', 'list', 'size:2'],
            'stages.*.translation.*' => ['required', 'array:locale,name,description'],
            'stages.*.translation.*.locale' => ['required', Rule::in(CropStage::REQUIRED_LOCALES)],
            'stages.*.translation.*.name' => ['required', 'string', 'max:255'],
            'stages.*.translation.*.description' => ['nullable', 'string', 'max:65535'],
        ])->validate()['stages'];

        foreach ($stages as $record) {
            if (collect($record['translation'])->pluck('locale')->duplicates()->isNotEmpty()) {
                throw new RuntimeException("Duplicate translation locale for {$record['crop_slug']}/{$record['code']}.");
            }
        }

        $groups = collect($stages)->groupBy('crop_slug');
        [$counts, $missing, $conflicts] = DB::transaction(function () use ($groups): array {
            $counts = ['Crop stages created' => 0, 'Translations created' => 0, 'Duplicates skipped' => 0,
                'Sequence conflicts skipped' => 0, 'Missing crop records skipped' => 0];
            $missing = $conflicts = [];
            $cropIds = Crop::query()->whereIn('slug', $groups->keys())->orderBy('id')->lockForUpdate()->pluck('id', 'slug');
            foreach ($groups as $slug => $group) {
                $cropId = $cropIds->get($slug);
                if ($cropId === null) {
                    $missing[] = $slug;
                    $counts['Missing crop records skipped'] += $group->count();

                    continue;
                }

                $codesBySequence = CropStage::query()->where('crop_id', $cropId)->lockForUpdate()->pluck('code', 'sequence')->all();
                foreach ($group as $record) {
                    $sequence = (int) $record['sequence'];
                    if (in_array($record['code'], $codesBySequence, true)) {
                        $counts['Duplicates skipped']++;

                        continue;
                    }
                    if (isset($codesBySequence[$sequence])) {
                        $counts['Sequence conflicts skipped']++;
                        $conflicts[] = "{$slug}/{$record['code']}: sequence {$sequence} is already used by {$codesBySequence[$sequence]}";

                        continue;
                    }

                    $stage = new CropStage(['crop_id' => $cropId, 'code' => $record['code'], 'sequence' => $sequence, 'is_active' => true]);
                    foreach (['created_at', 'updated_at'] as $field) {
                        if (isset($record[$field])) {
                            $stage->{$field} = $record[$field];
                        }
                    }
                    $stage->save();
                    $stage->translations()->createMany($record['translation']);
                    $codesBySequence[$sequence] = $record['code'];
                    $counts['Crop stages created']++;
                    $counts['Translations created'] += count($record['translation']);
                }
            }

            return [$counts, $missing, $conflicts];
        });

        foreach ($conflicts as $conflict) {
            $this->command?->warn("Skipped {$conflict}.");
        }
        foreach ($missing as $slug) {
            $this->command?->warn("Skipped stages for missing crop: {$slug}.");
        }
        foreach (['Total crop stages processed' => count($stages), ...$counts] as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
        $this->command?->info('Missing crop slugs: '.($missing === [] ? 'none' : implode(', ', $missing)));
    }
}
