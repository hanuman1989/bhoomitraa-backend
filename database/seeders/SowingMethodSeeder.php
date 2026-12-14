<?php

namespace Database\Seeders;

use App\Models\Crop;
use App\Models\SowingMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;
use Throwable;

class SowingMethodSeeder extends Seeder
{
    public const FILE = 'data/sowing-methods/sowing_methods_with_translations_images_crops.json';

    private const CONFIGURATION = ['code', 'slug', 'establishment_type', 'crop_scope', 'supports_row_spacing',
        'supports_plant_spacing', 'supports_field_layout', 'machinery_requirement', 'labour_requirement', 'cost_level', 'sort_order'];

    public function run(): void
    {
        $filePath = database_path(self::FILE);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Sowing method JSON is missing or unreadable: '.$filePath);
        }
        try {
            $records = File::json($filePath, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid sowing method JSON: '.$exception->getMessage(), previous: $exception);
        }
        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('The sowing method JSON must contain a list of records.');
        }

        $cropIds = Crop::query()->pluck('id', 'slug');
        $existing = SowingMethod::query()->get(['id', 'slug', 'code']);
        $bySlug = $existing->keyBy(fn (SowingMethod $method): string => strtolower($method->slug));
        $byCode = $existing->keyBy(fn (SowingMethod $method): string => strtolower($method->code));
        $seenSlugs = $seenCodes = $missing = [];
        $counts = array_fill_keys(['Methods inserted', 'Existing methods reused', 'Translations inserted', 'Translations skipped',
            'Images inserted', 'Images skipped', 'Crop associations inserted', 'Crop associations skipped'], 0);
        $counts += ['Duplicate methods skipped' => 0, 'Conflicting methods skipped' => 0, 'Invalid records' => 0, 'Failed records' => 0];

        foreach ($records as $index => $record) {
            $validator = Validator::make(['method' => $record], $this->rules());
            if ($validator->fails()) {
                $counts['Invalid records']++;
                $this->command?->warn('Sowing method #'.($index + 1).': '.implode(' ', $validator->errors()->all()));

                continue;
            }

            $record = $validator->validated()['method'];
            $slug = $record['slug'];
            $code = strtolower($record['code']);
            if (isset($seenSlugs[$slug]) || isset($seenCodes[$code])) {
                $counts['Duplicate methods skipped']++;
                $this->command?->warn("Skipped {$slug}: duplicate slug or code in JSON.");

                continue;
            }
            $seenSlugs[$slug] = $seenCodes[$code] = true;
            $matched = $bySlug->get($slug);
            $codeOwner = $byCode->get($code);
            if ($codeOwner !== null && ! $codeOwner->is($matched)) {
                $counts['Conflicting methods skipped']++;
                $this->command?->warn("Skipped {$slug}: code {$record['code']} belongs to {$codeOwner->slug}.");

                continue;
            }

            try {
                [$methodCounts, $missingCrops] = DB::transaction(fn (): array => $this->import($record, $matched, $cropIds), attempts: 3);
            } catch (Throwable $exception) {
                $counts['Failed records']++;
                $this->report(count($records), $counts, $missing);

                throw new RuntimeException("Sowing method {$slug} failed. Its transaction was rolled back.", previous: $exception);
            }

            foreach ($methodCounts as $label => $count) {
                $counts[$label] += $count;
            }
            foreach ($missingCrops as $cropSlug) {
                $missing[$cropSlug] = true;
                $this->command?->warn("Skipped crop {$cropSlug} for {$slug}: crop does not exist.");
            }
        }

        $this->report(count($records), $counts, $missing);
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        $rules = [
            'method' => ['required', 'array'],
            'method.slug' => ['required', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'method.code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9]+(?:[_-][A-Za-z0-9]+)*$/D'],
            'method.establishment_type' => ['required', Rule::in(SowingMethod::ESTABLISHMENT_TYPES)],
            'method.crop_scope' => ['required', Rule::in(SowingMethod::CROP_SCOPES)],
            'method.machinery_requirement' => ['required', Rule::in(SowingMethod::MACHINERY_REQUIREMENTS)],
            'method.labour_requirement' => ['required', Rule::in(SowingMethod::LABOUR_REQUIREMENTS)],
            'method.cost_level' => ['required', Rule::in(SowingMethod::COST_LEVELS)],
            'method.sort_order' => ['required', 'integer', 'between:0,65535'],
            'method.translation' => ['required', 'array', 'list', 'size:2'],
            'method.translation.*' => ['required', 'array'],
            'method.translation.*.locale' => ['required', 'distinct', Rule::in(['en', 'hi'])],
            'method.images' => ['present', 'array', 'list'],
            'method.images.*' => ['required', 'array'],
            'method.images.*.image' => ['required', 'string', 'max:500', 'not_regex:~(?:^|/)\.\.(?:/|$)|[\x00-\x1F\x7F]~'],
            'method.images.*.sort_order' => ['required', 'integer', 'between:0,65535'],
            'method.crops' => ['present', 'array', 'list'],
            'method.crops.*' => ['required', 'array'],
            'method.crops.*.crop_slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
        ];
        foreach (['supports_row_spacing', 'supports_plant_spacing', 'supports_field_layout'] as $field) {
            $rules['method.'.$field] = ['present', 'nullable', 'boolean'];
        }
        foreach (SowingMethod::TRANSLATED_FIELDS as $field) {
            $rules['method.translation.*.'.$field] = match ($field) {
                'title' => ['required', 'string', 'max:200'],
                'short_description' => ['nullable', 'string', 'max:500'],
                default => ['nullable', 'string', 'max:'.SowingMethod::MAX_TEXT_LENGTH],
            };
        }
        foreach (['method', 'method.translation.*', 'method.images.*'] as $prefix) {
            foreach (['created_at', 'updated_at'] as $field) {
                $rules[$prefix.'.'.$field] = ['nullable', 'date_format:Y-m-d H:i:s.u,Y-m-d H:i:s'];
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  Collection<string, int>  $cropIds
     * @return array{array<string, int>, list<string>}
     */
    private function import(array $record, ?SowingMethod $matched, Collection $cropIds): array
    {
        $method = $matched === null
            ? SowingMethod::query()->where('slug', $record['slug'])->lockForUpdate()->first()
            : SowingMethod::query()->lockForUpdate()->findOrFail($matched->id);
        $created = $method === null;
        if ($created) {
            $method = new SowingMethod(Arr::only($record, self::CONFIGURATION));
            $this->applyTimestamps($method, $record);
        } elseif (strcasecmp($method->code, $record['code']) !== 0) {
            $this->command?->warn("Reused {$method->slug} with its existing code {$method->code}; JSON code is {$record['code']}.");
        }
        $method->is_active = true;
        $method->save();

        $counts = ['Methods inserted' => (int) $created, 'Existing methods reused' => (int) ! $created,
            'Translations inserted' => 0, 'Translations skipped' => 0, 'Images inserted' => 0, 'Images skipped' => 0,
            'Crop associations inserted' => 0, 'Crop associations skipped' => 0];
        foreach ([
            ['translation', 'translations', 'locale', ['locale', ...SowingMethod::TRANSLATED_FIELDS], 'Translations'],
            ['images', 'images', 'image', ['image', 'sort_order'], 'Images'],
        ] as [$source, $relationship, $identity, $fields, $label]) {
            $relation = $method->{$relationship}();
            $seen = $created ? [] : array_fill_keys($relation->pluck($identity)->all(), true);
            foreach ($record[$source] as $values) {
                $key = $values[$identity];
                if (isset($seen[$key])) {
                    $counts[$label.' skipped']++;

                    continue;
                }
                $child = $relation->make(Arr::only($values, $fields));
                $this->applyTimestamps($child, $values);
                $child->save();
                $seen[$key] = true;
                $counts[$label.' inserted']++;
            }
        }

        $missing = [];
        $links = [];
        $seen = $created ? [] : array_fill_keys($method->crops()->pluck('crops.id')->all(), true);
        foreach ($record['crops'] as $crop) {
            $slug = $crop['crop_slug'];
            $id = $cropIds->get($slug);
            if ($id === null) {
                $missing[] = $slug;
                $counts['Crop associations skipped']++;

                continue;
            }
            if (isset($seen[$id])) {
                $counts['Crop associations skipped']++;

                continue;
            }
            $links[] = $id;
            $seen[$id] = true;
        }
        $method->crops()->attach($links);
        $counts['Crop associations inserted'] = count($links);

        return [$counts, array_values(array_unique($missing))];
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

    /** @param array<string, int> $counts @param array<string, true> $missing */
    private function report(int $total, array $counts, array $missing): void
    {
        foreach (['Total sowing methods processed' => $total, ...$counts, 'Total missing crop slugs' => count($missing)] as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
        $this->command?->info('Missing crop slugs: '.($missing === [] ? 'none' : implode(', ', array_keys($missing))));
    }
}
