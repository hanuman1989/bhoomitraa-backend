<?php

namespace Database\Seeders;

use App\Models\Crop;
use App\Models\CropStage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;

class CropStageSeeder extends Seeder
{
    public const FILE = 'data/crop-stages/crop_stages_with_translations_by_slug.json';

    public function run(): void
    {
        $filePath = database_path(self::FILE);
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

        $groups = collect($stages)->groupBy('crop_slug');
        foreach ($groups as $slug => $group) {
            if ($group->pluck('code')->duplicates()->isNotEmpty() || $group->pluck('sequence')->duplicates()->isNotEmpty()) {
                throw new RuntimeException("Duplicate stage code or sequence in the JSON for crop {$slug}.");
            }
            foreach ($group as $record) {
                if (collect($record['translation'])->pluck('locale')->duplicates()->isNotEmpty()) {
                    throw new RuntimeException("Duplicate translation locale for {$slug}/{$record['code']}.");
                }
            }
        }

        [$counts, $missing] = DB::transaction(function () use ($groups): array {
            $counts = ['Crop stages created' => 0, 'Crop stages updated' => 0, 'Translations created' => 0,
                'Translations updated' => 0, 'Skipped records' => 0];
            $missing = [];
            $cropIds = Crop::query()->whereIn('slug', $groups->keys())->orderBy('id')->lockForUpdate()->pluck('id', 'slug');
            foreach ($groups as $slug => $group) {
                $cropId = $cropIds->get($slug);
                if ($cropId === null) {
                    $missing[] = $slug;
                    $counts['Skipped records'] += $group->count();

                    continue;
                }

                $this->prepareSequences($cropId, $slug, $group);
                foreach ($group as $record) {
                    $stage = CropStage::query()->firstOrNew(['crop_id' => $cropId, 'code' => $record['code']]);
                    $stage->fill(['sequence' => $record['sequence'], 'is_active' => true]);
                    if (! $stage->exists && isset($record['created_at'])) {
                        $stage->created_at = $record['created_at'];
                    }
                    if (! $stage->exists && isset($record['updated_at'])) {
                        $stage->updated_at = $record['updated_at'];
                    }
                    $stage->save();
                    if ($stage->wasRecentlyCreated) {
                        $counts['Crop stages created']++;
                    } elseif ($stage->wasChanged(['sequence', 'is_active'])) {
                        $counts['Crop stages updated']++;
                    }

                    foreach ($record['translation'] as $values) {
                        $translation = $stage->translations()->updateOrCreate(
                            ['locale' => $values['locale']],
                            ['name' => $values['name'], 'description' => $values['description'] ?? null],
                        );
                        if ($translation->wasRecentlyCreated) {
                            $counts['Translations created']++;
                        } elseif ($translation->wasChanged(['name', 'description'])) {
                            $counts['Translations updated']++;
                        }
                    }
                }
            }

            return [$counts, $missing];
        });

        foreach ($missing as $slug) {
            $this->command?->warn("Skipped stages for missing crop: {$slug}.");
        }
        foreach (['Total crop stages processed' => count($stages), ...$counts] as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
        $this->command?->info('Missing crop slugs: '.($missing === [] ? 'none' : implode(', ', $missing)));
    }

    /**
     * Vacate the old sequence numbers of stages that move, so swaps respect the unique index.
     *
     * @param  Collection<int, array<string, mixed>>  $group
     */
    private function prepareSequences(int $cropId, string $slug, Collection $group): void
    {
        $desired = $group->keyBy('code');
        $desiredSequences = $group->pluck('sequence')->map(fn ($value): int => (int) $value)->all();
        $existing = CropStage::query()->where('crop_id', $cropId)->lockForUpdate()->get(['id', 'code', 'sequence']);
        $occupied = array_fill_keys([...$desiredSequences, ...$existing->pluck('sequence')->all()], true);
        $temporary = 65535;
        foreach ($existing as $stage) {
            $record = $desired->get($stage->code);
            if ($record === null && in_array($stage->sequence, $desiredSequences, true)) {
                throw new RuntimeException("Cannot import {$slug}: sequence {$stage->sequence} belongs to unlisted stage {$stage->code}.");
            }
            if ($record === null || (int) $record['sequence'] === $stage->sequence) {
                continue;
            }

            while ($temporary > 0 && isset($occupied[$temporary])) {
                $temporary--;
            }
            if ($temporary === 0) {
                throw new RuntimeException("No spare sequence is available to reorder crop stages for {$slug}.");
            }
            DB::table('crop_stages')->where('id', $stage->id)->update(['sequence' => $temporary]);
            $temporary--;
        }
    }
}
