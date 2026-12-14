<?php

namespace Database\Seeders;

use App\Models\Crop;
use App\Models\CropFieldLayout;
use App\Models\CropVariety;
use App\Models\SowingMethod;
use App\Services\CropFieldLayoutOptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;
use Throwable;

class CropFieldLayoutSeeder extends Seeder
{
    public const FILE = 'data/sowing-methods/crop_field_layouts_with_translations_crops.json';

    private const IDENTITY = ['layout_type', 'crop_scope', 'sowing_method_id', 'crop_variety_id',
        'farming_type', 'growing_system', 'configuration_version', 'configuration'];

    public function run(): void
    {
        $filePath = database_path(self::FILE);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Crop field layout JSON is missing or unreadable: '.$filePath);
        }
        try {
            $records = File::json($filePath, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid crop field layout JSON: '.$exception->getMessage(), previous: $exception);
        }
        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('The crop field layout JSON must contain a list of records.');
        }

        $cropIds = Crop::query()->pluck('id', 'slug');
        $methodIds = SowingMethod::query()->pluck('id', 'slug');
        $existing = CropFieldLayout::query()->whereNull('wizard_draft')->with('crops:id')->get()
            ->groupBy(fn (CropFieldLayout $layout): string => $this->signature($layout->only(self::IDENTITY)));
        $counts = array_fill_keys(['Field layouts processed', 'Field layouts inserted', 'Existing field layouts reused', 'Active field layouts',
            'Translations inserted', 'Translations skipped', 'Crop associations inserted', 'Crop associations skipped',
            'Incomplete wizard drafts skipped', 'Duplicate records skipped', 'Invalid configurations', 'Ambiguous layout matches',
            'Invalid records', 'Failed records'], 0);
        $seen = $missingCrops = $missingMethods = [];
        $failure = null;

        foreach ($records as $index => $record) {
            $label = 'Field layout #'.($index + 1);
            if (($record['wizard_draft'] ?? null) !== null) {
                $counts['Incomplete wizard drafts skipped']++;
                $this->command?->warn($label.': skipped an unfinished wizard draft.');

                continue;
            }
            $counts['Field layouts processed']++;
            $validator = Validator::make(['layout' => $record], $this->rules());
            if ($validator->fails()) {
                $counts['Invalid records']++;
                $this->command?->warn($label.': '.implode(' ', $validator->errors()->all()));

                continue;
            }

            $record = $validator->validated()['layout'];
            $errors = CropFieldLayoutOptions::configurationErrors($record['layout_type'], $record['configuration']);
            if ($errors !== []) {
                $counts['Invalid configurations']++;
                $this->command?->warn($label.': '.implode(' ', array_merge(...array_values($errors))));

                continue;
            }

            $requestedCrops = array_column($record['crops'], 'crop_slug');
            $unresolved = array_diff($requestedCrops, $cropIds->keys()->all());
            foreach ($unresolved as $slug) {
                $missingCrops[$slug] = true;
                $this->command?->warn($label.': missing crop '.$slug.'.');
            }
            $methodSlug = $record['sowing_method_slug'] ?? null;
            $methodId = $methodSlug === null ? null : $methodIds->get($methodSlug);
            if ($methodSlug !== null && $methodId === null) {
                $missingMethods[$methodSlug] = true;
                $this->command?->warn($label.': missing sowing method '.$methodSlug.'.');
            } elseif ($methodSlug === null && isset($record['sowing_method_id'])) {
                $counts['Invalid records']++;
                $this->command?->warn($label.': a sowing method slug is required to resolve the source reference.');

                continue;
            }
            if ($unresolved !== [] || ($methodSlug !== null && $methodId === null)) {
                continue;
            }

            $ids = $this->sortedIds($cropIds->only($requestedCrops)->all());
            $varietySlug = $record['crop_variety_slug'] ?? null;
            $varietyId = null;
            if (isset($record['crop_variety_id']) || $varietySlug !== null) {
                if ($varietySlug !== null && count($ids) === 1) {
                    $varietyId = CropVariety::query()->where('crop_id', $ids[0])->where('slug', $varietySlug)->where('is_active', true)->value('id');
                }
                if ($varietyId === null) {
                    $counts['Invalid records']++;
                    $this->command?->warn($label.': a variety requires a valid slug and a single matching crop.');

                    continue;
                }
            }

            $attributes = [
                ...Arr::only($record, self::IDENTITY), 'sowing_method_id' => $methodId === null ? null : (int) $methodId,
                'crop_variety_id' => $varietyId === null ? null : (int) $varietyId,
                'farming_type' => $record['farming_type'] ?? null, 'growing_system' => $record['growing_system'] ?? null,
                'configuration_version' => (int) $record['configuration_version'],
            ];
            $signature = $this->signature($attributes);
            $sourceKey = $signature.':'.implode(',', $ids);
            if (isset($seen[$sourceKey])) {
                $counts['Duplicate records skipped']++;

                continue;
            }

            $candidates = $existing->get($signature, collect());
            $matches = $candidates->filter(fn (CropFieldLayout $layout): bool => $this->sortedIds($layout->crops->modelKeys()) === $ids);
            if ($matches->isEmpty() && $ids !== []) {
                // A partial match must share an explicit crop. Empty assignments cannot identify a specific layout.
                $matches = $candidates->filter(fn (CropFieldLayout $layout): bool => $layout->crops->isNotEmpty()
                    && array_diff($layout->crops->modelKeys(), $ids) === []);
            }
            if ($matches->count() > 1) {
                $counts['Ambiguous layout matches']++;
                $this->command?->warn($label.': multiple existing layouts match.');

                continue;
            }

            try {
                [$layout, $changes] = DB::transaction(fn (): array => $this->import($attributes, $record, $ids, $matches->first()), attempts: 3);
            } catch (Throwable $exception) {
                $counts['Failed records']++;
                $failure ??= $exception;
                $this->command?->error($label.': transaction rolled back. '.$exception->getMessage());

                continue;
            }

            $seen[$sourceKey] = true;
            $existing->put($signature, $candidates->reject(fn (CropFieldLayout $candidate): bool => $candidate->is($layout))->push($layout));
            foreach ($changes as $name => $count) {
                $counts[$name] += $count;
            }
            $counts['Active field layouts']++;
        }

        foreach (['Total source records' => count($records), ...$counts, 'Total missing crop slugs' => count($missingCrops),
            'Total missing sowing method slugs' => count($missingMethods)] as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
        $this->command?->info('Missing crop slugs: '.($missingCrops === [] ? 'none' : implode(', ', array_keys($missingCrops))));
        $this->command?->info('Missing sowing method slugs: '.($missingMethods === [] ? 'none' : implode(', ', array_keys($missingMethods))));

        if ($failure !== null) {
            throw new RuntimeException('One or more field layouts could not be imported. Failed transactions were rolled back.', previous: $failure);
        }
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        $rules = [
            'layout' => ['required', 'array'],
            'layout.layout_type' => ['required', Rule::in(array_keys(CropFieldLayoutOptions::layouts()))],
            'layout.crop_scope' => ['required', Rule::in(CropFieldLayoutOptions::CROP_SCOPES)],
            'layout.sowing_method_id' => ['nullable', 'integer', 'min:1'],
            'layout.sowing_method_slug' => ['nullable', 'string', 'max:180'],
            'layout.crop_variety_id' => ['nullable', 'integer', 'min:1'],
            'layout.crop_variety_slug' => ['nullable', 'string', 'max:255'],
            'layout.farming_type' => ['nullable', Rule::in(array_keys(CropFieldLayoutOptions::FARMING_TYPES))],
            'layout.growing_system' => ['nullable', Rule::in(array_keys(CropFieldLayoutOptions::GROWING_SYSTEMS))],
            'layout.configuration_version' => ['required', 'integer', Rule::in([CropFieldLayoutOptions::VERSION])],
            'layout.configuration' => ['required', 'array'],
            'layout.reference_note' => ['nullable', 'string', 'max:16000'],
            'layout.sort_order' => ['required', 'integer', 'between:0,65535'],
            'layout.is_active' => ['required', 'boolean'],
            'layout.translation' => ['required', 'array', 'list', 'size:2'],
            'layout.translation.*' => ['required', 'array'],
            'layout.translation.*.locale' => ['required', 'distinct', Rule::in(['en', 'hi'])],
            'layout.translation.*.title' => ['required', 'string', 'max:200'],
            'layout.translation.*.description' => ['nullable', 'string', 'max:16000'],
            'layout.translation.*.important_considerations' => ['nullable', 'string', 'max:16000'],
            'layout.crops' => ['present', 'required_if:layout.crop_scope,specific', 'prohibited_if:layout.crop_scope,all', 'array', 'list'],
            'layout.crops.*.crop_slug' => ['required', 'distinct', 'string', 'max:255'],
        ];
        foreach (['layout', 'layout.translation.*'] as $prefix) {
            foreach (['created_at', 'updated_at'] as $field) {
                $rules[$prefix.'.'.$field] = ['nullable', 'date_format:Y-m-d H:i:s.u,Y-m-d H:i:s'];
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $record
     * @param  list<int>  $ids
     * @return array{CropFieldLayout, array<string, int>}
     */
    private function import(array $attributes, array $record, array $ids, ?CropFieldLayout $existing): array
    {
        $layout = $existing === null
            ? new CropFieldLayout([...$attributes, ...Arr::only($record, ['reference_note', 'sort_order'])])
            : CropFieldLayout::query()->lockForUpdate()->findOrFail($existing->id);
        if ($existing === null) {
            $this->applyTimestamps($layout, $record);
        }
        $layout->is_active = true;
        $layout->save();

        $locales = $layout->translations()->pluck('locale')->all();
        $inserted = $skipped = 0;
        foreach ($record['translation'] as $values) {
            if (in_array($values['locale'], $locales, true)) {
                $skipped++;

                continue;
            }
            $translation = $layout->translations()->make(Arr::only($values, ['locale', ...CropFieldLayout::TRANSLATED_FIELDS]));
            $this->applyTimestamps($translation, $values);
            $translation->save();
            $inserted++;
        }

        $changes = $layout->crops()->syncWithoutDetaching($ids);

        return [$layout->load('crops:id'), [
            'Field layouts inserted' => (int) $layout->wasRecentlyCreated,
            'Existing field layouts reused' => (int) ! $layout->wasRecentlyCreated,
            'Translations inserted' => $inserted, 'Translations skipped' => $skipped,
            'Crop associations inserted' => count($changes['attached']), 'Crop associations skipped' => count($ids) - count($changes['attached']),
        ]];
    }

    /** @param array<string, mixed> $attributes */
    private function signature(array $attributes): string
    {
        return hash('sha256', json_encode($this->canonicalize($attributes), JSON_THROW_ON_ERROR));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map($this->canonicalize(...), $value);
    }

    /** @param array<int|string, int|string> $ids @return list<int> */
    private function sortedIds(array $ids): array
    {
        $ids = array_map('intval', array_values($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** @param array<string, mixed> $record */
    private function applyTimestamps(Model $model, array $record): void
    {
        foreach (['created_at', 'updated_at'] as $field) {
            if (isset($record[$field])) {
                $model->{$field} = $record[$field];
            }
        }
    }
}
