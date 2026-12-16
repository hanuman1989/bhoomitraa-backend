<?php

namespace Database\Seeders;

use App\Http\Requests\Admin\SaveFertilizerNutrientsRequest;
use App\Http\Requests\Admin\StoreFertilizerStepOneRequest;
use App\Models\Fertilizer;
use App\Models\FertilizerNutrient;
use App\Models\KnowledgeSource;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use JsonException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Imports reference fertilizers from database/data/fertilizers as verified, active, completed records.
 *
 * Create-only and safe to repeat: a fertilizer is matched by slug, a nutrient by fertilizer and nutrient code, and a
 * translation by fertilizer and locale. Existing rows are never updated or deleted; differences are reported instead.
 */
class FertilizerSeeder extends Seeder
{
    public const FILE = 'data/fertilizers/bhoomitraa_fertilizers.json';

    /** Master columns copied from each JSON object; nested arrays and anything else never reach the fertilizers table. */
    private const MASTER_FIELDS = ['slug', 'fertilizer_code', 'fertilizer_type', 'form', 'brand_name', 'manufacturer_name', 'grade',
        'default_unit_code', 'reference_pack_quantity', 'reference_pack_unit_code', 'application_method', 'composition_notes',
        'source_id', 'verification_status', 'is_active', 'requested_is_active', 'setup_status', 'completed_step'];

    /**
     * Status of every newly inserted fertilizer, replacing the JSON's status values. requested_is_active matches is_active
     * so a later media save in the Fertilizer Manager keeps the record active.
     */
    private const DEFAULT_STATUS = ['verification_status' => 'verified', 'is_active' => true, 'requested_is_active' => true,
        'setup_status' => 'completed', 'completed_step' => 5];

    public function run(): void
    {
        $path = database_path(self::FILE);
        $records = $this->validatedRecords($this->readFertilizers($path));

        try {
            DB::transaction(function () use ($path, $records): void {
                $summary = $this->import($records);
                DB::afterCommit(fn () => $this->report($path, count($records), $summary));
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new RuntimeException(basename(self::FILE).' [import]: a matching fertilizer slug or code, nutrient or translation was created '
                .'by another process during the import. The import was rolled back and nothing was imported; run the seeder again.', previous: $exception);
        }
    }

    /** @return list<mixed> */
    private function readFertilizers(string $path): array
    {
        $file = basename($path);
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException($file.' [file]: file is missing or unreadable at '.$path.'.');
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException($file.' [file]: could not read file.');
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException($file.' [JSON]: '.$exception->getMessage(), previous: $exception);
        }
        if (! is_array($data) || ! array_key_exists('fertilizers', $data) || ! is_array($data['fertilizers']) || ! array_is_list($data['fertilizers'])) {
            throw new UnexpectedValueException($file.' [root]: expected an object with a "fertilizers" list.');
        }

        return $data['fertilizers'];
    }

    /**
     * Validates every record, and the records against each other and the database, before anything is written.
     *
     * @param  list<mixed>  $records
     * @return list<array<string, mixed>>
     */
    private function validatedRecords(array $records): array
    {
        $file = basename(self::FILE);
        $lookups = ['fertilizer_type' => $this->codeLookup(Fertilizer::TYPES), 'form' => $this->codeLookup(Fertilizer::FORMS)];
        $rules = $this->rules();
        $messages = $this->messages();
        $errors = [];
        $resolved = [];
        $slugs = [];
        $codes = [];
        foreach ($records as $index => $record) {
            $context = $file.' [record '.($index + 1).']';
            if (! is_array($record) || array_is_list($record)) {
                $errors[] = $context.' record: expected a JSON object.';

                continue;
            }
            if (is_string($record['slug'] ?? null) && $record['slug'] !== '') {
                $context = $file.' ['.$record['slug'].']';
            }

            $data = $record;
            foreach ($lookups as $field => $lookup) {
                if (is_string($data[$field] ?? null) && isset($lookup[$data[$field]])) {
                    $data[$field] = $lookup[$data[$field]];
                }
            }
            $fieldErrors = Validator::make($data, $rules, $messages)->errors()->messages();
            foreach (array_diff(array_keys($record), [...self::MASTER_FIELDS, 'nutrients', 'translations']) as $field) {
                $fieldErrors[$field][] = 'Unsupported field.';
            }
            if ($fieldErrors === []) {
                $fieldErrors = $this->recordErrors($data);
            }
            if ($fieldErrors === [] && isset($slugs[$data['slug']])) {
                $fieldErrors['slug'][] = 'Duplicate slug in the JSON file.';
            }
            if ($fieldErrors === [] && $data['fertilizer_code'] !== null && isset($codes[$data['fertilizer_code']])) {
                $fieldErrors['fertilizer_code'][] = 'Duplicate fertilizer code in the JSON file (also used by '.$codes[$data['fertilizer_code']].').';
            }
            foreach ($fieldErrors as $field => $fieldMessages) {
                $errors[] = $context.' '.$field.' = '.$this->describe(data_get($record, $field)).': '.implode(' ', $fieldMessages);
            }
            if ($fieldErrors === []) {
                $slugs[$data['slug']] = true;
                if ($data['fertilizer_code'] !== null) {
                    $codes[$data['fertilizer_code']] = $data['slug'];
                }
                $resolved[] = $data;
            }
        }
        $errors = [...$errors, ...$this->databaseConflicts($resolved)];

        if ($errors !== []) {
            throw new UnexpectedValueException('Fertilizer import aborted; nothing was imported. '.count($errors).' validation error(s):'.PHP_EOL.implode(PHP_EOL, $errors));
        }

        return $resolved;
    }

    /**
     * Draft-level rules reused from the Fertilizer Manager. Finalization and publication rules are not applied here.
     *
     * @return array<string, array<mixed>>
     */
    private function rules(): array
    {
        // Uniqueness against existing rows is handled by slug reuse and databaseConflicts(), not by the request's unique rules.
        $master = array_map(
            fn (array $fieldRules): array => ['present', ...array_values(array_filter($fieldRules, fn (mixed $rule): bool => ! $rule instanceof Unique))],
            Arr::except(StoreFertilizerStepOneRequest::fieldRules(), 'name'),
        );

        return [
            ...$master,
            'composition_notes' => ['present', 'nullable', 'string', 'max:65535'],
            'source_id' => ['present', 'nullable', 'integer:strict', Rule::exists('knowledge_sources', 'id')],
            // Checked for valid values only; new fertilizers are stored with DEFAULT_STATUS instead.
            'verification_status' => ['required', 'string', Rule::in(KnowledgeSource::VERIFICATION_STATUSES)],
            'is_active' => ['required', $this->booleanRule()],
            'requested_is_active' => ['required', $this->booleanRule()],
            'setup_status' => ['required', 'string', Rule::in(['draft', 'completed'])],
            'completed_step' => ['required', 'integer:strict', 'between:1,5'],
            ...SaveFertilizerNutrientsRequest::fieldRules(),
            'nutrients.*' => ['required', 'array:nutrient_code,content_value,content_unit_code,group'],
            'nutrients.*.group' => ['sometimes', 'string'],
            'translations' => ['present', 'array', 'list'],
            'translations.*' => ['required', 'array:locale,name,description,usage_instructions'],
            'translations.*.locale' => ['required', 'string', Rule::in(Fertilizer::requiredLocales())],
            'translations.*.name' => ['required', 'string', 'max:200'],
            'translations.*.description' => ['present', 'nullable', 'string', 'max:65535'],
            'translations.*.usage_instructions' => ['present', 'nullable', 'string', 'max:65535'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        $allowed = fn (array $values): string => 'Use one of: '.implode(', ', $values).'.';

        return [
            'fertilizer_type.in' => 'Not a configured fertilizer type. '.$allowed(array_map([Str::class, 'headline'], Fertilizer::TYPES)),
            'form.in' => 'Not a configured fertilizer form. '.$allowed(array_map([Str::class, 'headline'], Fertilizer::FORMS)),
            'default_unit_code.in' => 'Not a configured unit code. '.$allowed(Fertilizer::UNIT_CODES),
            'reference_pack_unit_code.in' => 'Not a configured unit code. '.$allowed(Fertilizer::UNIT_CODES),
            'application_method.in' => 'Not a configured application method. '.$allowed(Fertilizer::APPLICATION_METHODS),
            'nutrients.*.nutrient_code.in' => 'Not a configured nutrient code (phosphorus and potassium are reported as P2O5 and K2O). '.$allowed(FertilizerNutrient::codes()),
            'nutrients.*.content_unit_code.in' => 'Not a configured content unit. '.$allowed(FertilizerNutrient::contentUnits()),
            'translations.*.locale.in' => 'Not a supported language. '.$allowed(Fertilizer::requiredLocales()),
        ];
    }

    /**
     * Checks that need a structurally valid record: pack consistency, nutrient composition and translation locales.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>
     */
    private function recordErrors(array $data): array
    {
        $fertilizer = (new Fertilizer)->fill(Arr::only($data, (new Fertilizer)->getFillable()));
        $errors = $fertilizer->basicErrors();

        $nutrientGroups = config('soil_test.fertilizers.nutrients');
        $seen = [];
        foreach ($data['nutrients'] as $index => $row) {
            if (isset($seen[$row['nutrient_code']])) {
                $errors['nutrients.'.$index.'.nutrient_code'][] = 'Duplicate nutrient code; a fertilizer lists each nutrient once.';
            }
            $seen[$row['nutrient_code']] = true;
            // Grouping lives in backend configuration; a supplied group is only checked, never stored.
            if (array_key_exists('group', $row) && $row['group'] !== $nutrientGroups[$row['nutrient_code']]) {
                $errors['nutrients.'.$index.'.group'][] = 'Does not match the configured group "'.$nutrientGroups[$row['nutrient_code']].'" for '.$row['nutrient_code'].'.';
            }
        }
        // Empty composition is allowed for drafts; finalization still requires nutrients where the type needs them.
        $rows = array_map(fn (array $row): array => Arr::only($row, ['nutrient_code', 'content_value', 'content_unit_code']), $data['nutrients']);
        if ($rows !== [] && count($seen) === count($rows)) {
            $errors = [...$errors, ...SaveFertilizerNutrientsRequest::compositionErrors($fertilizer, $rows)];
        }

        $locales = [];
        foreach ($data['translations'] as $index => $row) {
            if (isset($locales[$row['locale']])) {
                $errors['translations.'.$index.'.locale'][] = 'Duplicate translation locale.';
            }
            $locales[$row['locale']] = true;
        }
        if (! isset($locales[config('languages.default')])) {
            $errors['translations'][] = 'A '.config('languages.default').' translation with a name is required.';
        }

        return $errors;
    }

    /**
     * A new fertilizer's code must not belong to another existing fertilizer.
     *
     * @param  list<array<string, mixed>>  $records
     * @return list<string>
     */
    private function databaseConflicts(array $records): array
    {
        $existingSlugs = Fertilizer::query()->whereIn('slug', array_column($records, 'slug'))->pluck('slug')->flip();
        $newCodes = [];
        foreach ($records as $record) {
            if ($record['fertilizer_code'] !== null && ! $existingSlugs->has($record['slug'])) {
                $newCodes[$record['fertilizer_code']] = $record['slug'];
            }
        }
        $taken = Fertilizer::query()->whereIn('fertilizer_code', array_keys($newCodes))->pluck('slug', 'fertilizer_code');

        $errors = [];
        foreach ($newCodes as $code => $slug) {
            if ($taken->has($code)) {
                $errors[] = basename(self::FILE).' ['.$slug.'] fertilizer_code = '.$this->describe($code).': already used by the existing fertilizer "'.$taken[$code].'".';
            }
        }

        return $errors;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array{fertilizers_inserted: int, fertilizers_reused: int, nutrients_inserted: int, nutrients_preserved: int, translations_inserted: int, translations_preserved: int, without_nutrients: int, conflicts: list<string>}
     */
    private function import(array $records): array
    {
        $summary = ['fertilizers_inserted' => 0, 'fertilizers_reused' => 0, 'nutrients_inserted' => 0, 'nutrients_preserved' => 0,
            'translations_inserted' => 0, 'translations_preserved' => 0, 'without_nutrients' => 0, 'conflicts' => []];

        foreach ($records as $record) {
            $context = basename(self::FILE).' ['.$record['slug'].']';
            $master = [...Arr::only($record, self::MASTER_FIELDS), ...self::DEFAULT_STATUS];
            $fertilizer = Fertilizer::query()->with(['nutrients', 'translations'])->firstWhere('slug', $record['slug']);
            if ($fertilizer === null) {
                $fertilizer = new Fertilizer;
                $fertilizer->forceFill($master)->save();
                $fertilizer->setRelations(['nutrients' => new Collection, 'translations' => new Collection]);
                $summary['fertilizers_inserted']++;
            } else {
                $summary['fertilizers_reused']++;
                $summary['conflicts'] = [...$summary['conflicts'], ...$this->conflicts($fertilizer, Arr::except($master, 'slug'), $context)];
            }

            if ($record['nutrients'] === []) {
                $summary['without_nutrients']++;
            }
            foreach ($record['nutrients'] as $row) {
                $values = ['content_value' => (string) $row['content_value'], 'content_unit_code' => $row['content_unit_code']];
                // One row per nutrient code: an existing row in any content unit is kept as it is.
                $existing = $fertilizer->nutrients->firstWhere('nutrient_code', $row['nutrient_code']);
                if ($existing === null) {
                    $fertilizer->nutrients()->create(['nutrient_code' => $row['nutrient_code'], ...$values]);
                    $summary['nutrients_inserted']++;
                } else {
                    $summary['nutrients_preserved']++;
                    $summary['conflicts'] = [...$summary['conflicts'], ...$this->conflicts($existing, $values, $context.' nutrients.'.$row['nutrient_code'])];
                }
            }

            foreach ($record['translations'] as $row) {
                $values = Arr::only($row, ['name', 'description', 'usage_instructions']);
                $existing = $fertilizer->translations->firstWhere('locale', $row['locale']);
                if ($existing === null) {
                    $fertilizer->translations()->create(['locale' => $row['locale'], ...$values]);
                    $summary['translations_inserted']++;
                } else {
                    $summary['translations_preserved']++;
                    $summary['conflicts'] = [...$summary['conflicts'], ...$this->conflicts($existing, $values, $context.' translations.'.$row['locale'])];
                }
            }
        }

        return $summary;
    }

    /**
     * @param  array{fertilizers_inserted: int, fertilizers_reused: int, nutrients_inserted: int, nutrients_preserved: int, translations_inserted: int, translations_preserved: int, without_nutrients: int, conflicts: list<string>}  $summary
     */
    private function report(string $path, int $processed, array $summary): void
    {
        $lines = [
            'Fertilizer Seeder completed successfully.',
            '',
            'JSON file: '.$path,
            'Fertilizers processed: '.$processed,
            'Fertilizers inserted: '.$summary['fertilizers_inserted'],
            'Fertilizers reused: '.$summary['fertilizers_reused'],
            'Nutrients inserted: '.$summary['nutrients_inserted'],
            'Nutrients preserved: '.$summary['nutrients_preserved'],
            'Translations inserted: '.$summary['translations_inserted'],
            'Translations preserved: '.$summary['translations_preserved'],
            'Images inserted: 0',
            'Fertilizers without nutrient composition: '.$summary['without_nutrients'],
            'Conflicts preserved for administrator review: '.count($summary['conflicts']),
            '',
            'Total records inserted: '.($summary['fertilizers_inserted'] + $summary['nutrients_inserted'] + $summary['translations_inserted']),
        ];
        foreach ($lines as $line) {
            $this->command?->info($line);
        }
        foreach ($summary['conflicts'] as $conflict) {
            $this->command?->warn($conflict);
        }
    }

    /**
     * Configured codes keyed by themselves and by their display label, e.g. "Water Soluble" => "water_soluble".
     *
     * @param  list<string>  $codes
     * @return array<string, string>
     */
    private function codeLookup(array $codes): array
    {
        $lookup = [];
        foreach ($codes as $code) {
            $lookup[$code] = $code;
            $lookup[Str::headline($code)] = $code;
        }

        return $lookup;
    }

    private function booleanRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! in_array($value, [false, true, 0, 1], true)) {
                $fail('The '.$attribute.' field must be a JSON boolean or 0/1.');
            }
        };
    }

    private function describe(mixed $value): string
    {
        return Str::limit((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 80);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function conflicts(Model $model, array $values, string $context): array
    {
        $comparison = (clone $model)->forceFill($values);

        return array_map(
            fn (string $field): string => $context.' '.$field.': differs from JSON; existing value preserved for administrator review.',
            array_keys($comparison->getDirty()),
        );
    }
}
