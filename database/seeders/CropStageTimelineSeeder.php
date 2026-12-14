<?php

namespace Database\Seeders;

use App\Models\Crop;
use App\Models\CropStage;
use App\Models\CropStageTimeline;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;

class CropStageTimelineSeeder extends Seeder
{
    public const FILE = 'data/crop-stages/crop_stage_timelines_by_slug.json';

    private const SCOPES = ['region_scope', 'variety_scope', 'season_scope'];

    public function run(): void
    {
        $filePath = database_path(self::FILE);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Crop stage timeline JSON is missing or unreadable: '.$filePath);
        }

        try {
            $records = File::json($filePath, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid crop stage timeline JSON: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('The crop stage timeline JSON must contain a list of records.');
        }

        $valid = [];
        $invalid = 0;
        foreach ($records as $index => $record) {
            $validator = Validator::make(['timeline' => $record], [
                'timeline' => ['required', 'array'],
                'timeline.crop_slug' => ['required', 'string', 'max:255'],
                'timeline.stage_code' => ['required', 'string', 'max:50'],
                'timeline.region_scope' => ['required', Rule::in(CropStageTimeline::REGION_SCOPES)],
                'timeline.variety_scope' => ['required', Rule::in(CropStageTimeline::VARIETY_SCOPES)],
                'timeline.season_scope' => ['required', Rule::in(CropStageTimeline::SEASON_SCOPES)],
                'timeline.days_after_sowing_min' => ['required', 'integer', 'between:0,4294967295'],
                'timeline.days_after_sowing_max' => ['required', 'integer', 'between:0,4294967295', 'gte:timeline.days_after_sowing_min'],
                'timeline.created_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
                'timeline.updated_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            ]);
            if ($validator->fails()) {
                $invalid++;
                $this->command?->warn('Timeline #'.($index + 1).': '.implode(' ', $validator->errors()->all()));

                continue;
            }
            $valid[] = $validator->validated()['timeline'];
        }

        $counts = DB::transaction(fn (): array => $this->import($valid, $invalid));
        foreach (['Total timeline records processed' => count($records), ...$counts] as $label => $value) {
            $this->command?->info($label.': '.$value);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, int|string>
     */
    private function import(array $records, int $invalid): array
    {
        $cropIds = Crop::query()->whereIn('slug', array_column($records, 'crop_slug'))->pluck('id', 'slug');
        $stages = CropStage::query()->whereIn('crop_id', $cropIds->values())->orderBy('id')->lockForUpdate()
            ->get(['id', 'crop_id', 'code'])->keyBy(fn (CropStage $stage): string => $stage->crop_id.':'.$stage->code);
        // The export has no applicability selections. Only match timelines with empty selection pivots.
        $existing = CropStageTimeline::query()->whereIn('crop_stage_id', $stages->pluck('id'))
            ->doesntHave('regions')->doesntHave('varieties')->doesntHave('seasons')->lockForUpdate()
            ->get()->groupBy(fn (CropStageTimeline $timeline): string => $this->key($timeline->crop_stage_id, $timeline->getAttributes()));
        $seen = [];
        $missingCrops = [];
        $missingStages = [];
        $created = $updated = $active = 0;
        $skipped = $invalid;

        foreach ($records as $record) {
            $slug = $record['crop_slug'];
            $code = $record['stage_code'];
            $cropId = $cropIds->get($slug);
            if ($cropId === null) {
                $missingCrops[$slug] = true;
                $skipped++;
                $this->command?->warn("Skipped {$slug}/{$code}: crop does not exist.");

                continue;
            }
            $stage = $stages->get($cropId.':'.$code);
            if ($stage === null) {
                $missingStages[$slug.'/'.$code] = true;
                $skipped++;
                $this->command?->warn("Skipped {$slug}/{$code}: stage does not exist for this crop.");

                continue;
            }
            $key = $this->key($stage->id, $record);
            $matches = $existing->get($key);
            if (isset($seen[$key]) || ($matches?->count() ?? 0) > 1) {
                $skipped++;
                $this->command?->warn("Skipped {$slug}/{$code}: duplicate source identity or ambiguous existing timelines.");

                continue;
            }
            $seen[$key] = true;

            $timeline = $matches?->first() ?? new CropStageTimeline;
            $timeline->fill([
                ...Arr::only($record, [...self::SCOPES, 'days_after_sowing_min', 'days_after_sowing_max']),
                'crop_stage_id' => $stage->id,
                'is_active' => true,
            ]);
            if (! $timeline->exists) {
                foreach (['created_at', 'updated_at'] as $field) {
                    if (isset($record[$field])) {
                        $timeline->{$field} = $record[$field];
                    }
                }
            }
            $timeline->save();
            $created += (int) $timeline->wasRecentlyCreated;
            $updated += (int) ($timeline->wasChanged() && ! $timeline->wasRecentlyCreated);
            $active++;
        }

        return ['Timeline records created' => $created, 'Timeline records updated' => $updated,
            'Active imported timeline records' => $active, 'Skipped records' => $skipped,
            'Missing crop slugs' => $missingCrops === [] ? 'none' : implode(', ', array_keys($missingCrops)),
            'Missing crop stage codes' => $missingStages === [] ? 'none' : implode(', ', array_keys($missingStages)),
            'Invalid timeline records' => $invalid];
    }

    /** @param array<string, mixed> $values */
    private function key(int $stageId, array $values): string
    {
        return implode(':', [$stageId, $values['region_scope'], $values['variety_scope'], $values['season_scope']]);
    }
}
