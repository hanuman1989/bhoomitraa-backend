<?php

namespace Database\Seeders;

use App\Models\SoilProblem;
use App\Models\SoilTreatment;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;
use UnexpectedValueException;

abstract class SoilDataSeeder extends Seeder
{
    /**
     * @param  array<string, array<mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    protected function readRecords(string $filename, array $rules): array
    {
        $path = database_path('data/soil/'.$filename);
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException($filename.' [file]: file is missing or unreadable.');
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException($filename.' [file]: could not read file.');
        }

        try {
            $records = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException($filename.' [JSON]: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($records) || ! array_is_list($records) || ! str_starts_with(ltrim($contents), '[')) {
            throw new UnexpectedValueException($filename.' [root]: expected a JSON array of records.');
        }

        $errors = [];
        $identifiers = [];
        $allowedFields = array_unique(array_map(fn (string $field): string => explode('.', $field, 2)[0], array_keys($rules)));
        foreach ($records as $index => $record) {
            $context = $filename.' [record '.($index + 1).']';
            if (! is_array($record) || array_is_list($record)) {
                $errors[] = $context.' record: expected a JSON object.';

                continue;
            }

            $identifier = $record['slug'] ?? null;
            if (isset($record['soil_problem_slug'], $record['soil_treatment_slug'])
                && is_string($record['soil_problem_slug']) && is_string($record['soil_treatment_slug'])) {
                $identifier = $record['soil_problem_slug'].' => '.$record['soil_treatment_slug'];
            }
            if (is_string($identifier)) {
                $context = $filename.' ['.$identifier.']';
                if (isset($identifiers[$identifier])) {
                    $errors[] = $context.' '.(array_key_exists('slug', $record) ? 'slug' : 'soil_problem_slug/soil_treatment_slug').': duplicate entry.';
                }
                $identifiers[$identifier] = true;
            }

            foreach (array_diff(array_keys($record), $allowedFields) as $field) {
                $errors[] = $context.' '.$field.': unsupported field.';
            }
            $validator = Validator::make($record, $rules);
            foreach ($validator->errors()->messages() as $field => $messages) {
                $errors[] = $context.' '.$field.': '.implode(' ', $messages);
            }
        }

        if ($errors !== []) {
            throw new UnexpectedValueException(implode(PHP_EOL, $errors));
        }

        return $records;
    }

    /** @return array<mixed> */
    protected function slugRules(): array
    {
        return ['required', 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'];
    }

    /** @return array<mixed> */
    protected function verificationRules(): array
    {
        return ['required', 'string', 'max:20', Rule::in(SoilProblem::VERIFICATION_STATUSES)];
    }

    /** @return array<mixed> */
    protected function booleanRules(): array
    {
        return ['required', function (string $attribute, mixed $value, Closure $fail): void {
            if (! in_array($value, [false, true, 0, 1], true)) {
                $fail('The '.$attribute.' field must be a JSON boolean or 0/1.');
            }
        }];
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, array<mixed>>
     */
    protected function translationRules(string $key, array $fields, int $textMaxLength): array
    {
        $allowedFields = 'array:locale,'.implode(',', $fields);
        $rules = [$key => ['required', 'array:en,hi']];
        foreach (['en', 'hi'] as $locale) {
            $rules[$key.'.'.$locale] = ['required', $allowedFields];
            $rules[$key.'.'.$locale.'.locale'] = ['required', 'string', 'max:10', Rule::in([$locale]), Rule::in(array_keys(config('languages.supported')))];
            foreach ($fields as $field) {
                $max = match ($field) {
                    'name' => 255,
                    'short_description' => 500,
                    default => $textMaxLength,
                };
                $presence = in_array($field, ['name', 'description'], true) ? ['required'] : ['present', 'nullable'];
                $rules[$key.'.'.$locale.'.'.$field] = [...$presence, 'string', 'max:'.$max];
            }
        }

        return $rules;
    }

    /**
     * Only records returned by readRecords() may be passed here.
     * Existing catalog content is create-only, matching the other master-data seeders.
     *
     * @param  class-string<SoilProblem|SoilTreatment>  $modelClass
     * @param  list<array<string, mixed>>  $records
     */
    protected function seedCatalog(string $modelClass, array $records, string $translationKey, string $filename, string $label): void
    {
        DB::transaction(function () use ($modelClass, $records, $translationKey, $filename, $label): void {
            $masterLabel = $label.'s';
            $counts = [
                $masterLabel => ['created' => 0, 'updated' => 0, 'unchanged' => 0],
                $label.' translations' => ['created' => 0, 'updated' => 0, 'unchanged' => 0],
            ];
            $conflicts = [];

            foreach ($records as $record) {
                $translations = $record[$translationKey];
                unset($record[$translationKey]);
                $master = $modelClass::query()->firstOrNew(['slug' => $record['slug']]);

                if (! $master->exists) {
                    $master->forceFill($record)->save();
                    $counts[$masterLabel]['created']++;
                } else {
                    $counts[$masterLabel]['unchanged']++;
                    $conflicts = [...$conflicts, ...$this->conflicts($master, $record, $filename.' ['.$record['slug'].']')];
                }

                foreach ($translations as $locale => $values) {
                    $translation = $master->translations()->firstOrCreate(['locale' => $locale], $values);
                    $counts[$label.' translations'][$translation->wasRecentlyCreated ? 'created' : 'unchanged']++;
                    if (! $translation->wasRecentlyCreated) {
                        $conflicts = [...$conflicts, ...$this->conflicts($translation, $values, $filename.' ['.$record['slug'].'] '.$translationKey.'.'.$locale)];
                    }
                }
            }

            DB::afterCommit(function () use ($counts, $conflicts): void {
                foreach ($counts as $label => $count) {
                    $this->command?->info(ucfirst($label).': '.$count['created'].' created, '.$count['updated'].' updated, '.$count['unchanged'].' unchanged.');
                }
                foreach ($conflicts as $conflict) {
                    $this->command?->warn($conflict);
                }
            });
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function conflicts(Model $model, array $values, string $context): array
    {
        $comparison = clone $model;
        $comparison->forceFill($values);

        return array_map(
            fn (string $field): string => $context.' '.$field.': differs from JSON; existing value preserved for administrator review.',
            array_keys($comparison->getDirty()),
        );
    }
}
