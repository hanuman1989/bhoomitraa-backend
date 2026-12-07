<?php

namespace Database\Seeders;

use App\Models\Fertilizer;
use App\Models\SoilTreatment;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use JsonException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class SoilTreatmentFertilizerSeeder extends Seeder
{
    public const FILE = 'data/fertilizers/problem_treatments_fertilizers.json';

    public function run(): void
    {
        $path = database_path(self::FILE);
        $this->command?->info('JSON file: '.$path);

        try {
            $records = $this->records($path);
            DB::transaction(function () use ($records): void {
                $relationship = (new SoilTreatment)->fertilizers();
                $this->assertUniqueConstraint($relationship);
                $groups = collect($records)->groupBy('treatment_id', preserveKeys: true);
                $fertilizerIds = collect($records)->pluck('fertilizer_id')->unique()->values()->all();
                $treatments = SoilTreatment::query()->whereKey($groups->keys()->all())->orderBy('id')->lockForUpdate()->get(['id'])->keyBy('id');
                $existingFertilizerIds = Fertilizer::query()->whereKey($fertilizerIds)->orderBy('id')->lockForUpdate()->pluck('id')->all();
                $missingTreatments = array_values(array_diff($groups->keys()->all(), $treatments->modelKeys()));
                $missingFertilizers = array_values(array_diff($fertilizerIds, $existingFertilizerIds));
                $errors = [];
                foreach ($records as $index => $record) {
                    if (in_array($record['treatment_id'], $missingTreatments, true)) {
                        $errors[] = $this->context($index, $record).' treatment_id: soil treatment does not exist.';
                    }
                    if (in_array($record['fertilizer_id'], $missingFertilizers, true)) {
                        $errors[] = $this->context($index, $record).' fertilizer_id: fertilizer does not exist.';
                    }
                }
                if ($errors !== []) {
                    $this->command?->error('Missing treatment IDs: '.($missingTreatments === [] ? 'none' : implode(', ', $missingTreatments)));
                    $this->command?->error('Missing fertilizer IDs: '.($missingFertilizers === [] ? 'none' : implode(', ', $missingFertilizers)));

                    throw new UnexpectedValueException(implode(PHP_EOL, $errors));
                }

                $preserved = DB::table($relationship->getTable())->count();
                $inserted = 0;
                foreach ($groups as $treatmentId => $group) {
                    try {
                        $changes = $treatments->get($treatmentId)->fertilizers()->syncWithoutDetaching($group->pluck('fertilizer_id')->unique()->values()->all());
                    } catch (Throwable $exception) {
                        throw new RuntimeException($this->context($group->keys()->first(), $group->first())
                            .' import: unable to save this treatment group; the transaction was rolled back.', previous: $exception);
                    }
                    $inserted += count($changes['attached']);
                }

                DB::afterCommit(function () use ($records, $groups, $fertilizerIds, $inserted, $preserved): void {
                    $this->command?->info('Total relationship records found: '.count($records));
                    $this->command?->info('Total unique soil treatments: '.$groups->count());
                    $this->command?->info('Total unique fertilizers: '.count($fertilizerIds));
                    $this->command?->info('New relationships inserted: '.$inserted);
                    $this->command?->info('Existing relationships preserved: '.$preserved);
                    $this->command?->info('Duplicate input records: 0');
                    $this->command?->info('Missing treatment IDs: none');
                    $this->command?->info('Missing fertilizer IDs: none');
                    $this->command?->info('Import status: completed successfully.');
                });
            });
        } catch (Throwable $exception) {
            $this->command?->error('Import status: failed.');

            throw $exception;
        }
    }

    /** @return list<array{treatment_id: int, fertilizer_id: int}> */
    private function records(string $path): array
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
            $records = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException($file.' [JSON]: '.$exception->getMessage(), previous: $exception);
        }
        if (! is_array($records) || ! array_is_list($records) || ! str_starts_with(ltrim($contents), '[')) {
            throw new UnexpectedValueException($file.' [root]: expected a JSON array of relationship objects.');
        }

        $seen = [];
        $duplicates = 0;
        $errors = [];
        foreach ($records as $index => $record) {
            if (! is_array($record) || array_is_list($record)) {
                $errors[] = $this->context($index, []).' record: expected a JSON object with treatment_id and fertilizer_id.';

                continue;
            }
            $context = $this->context($index, $record);
            $fieldErrors = Validator::make($record, [
                'treatment_id' => ['required', 'integer:strict', 'min:1'],
                'fertilizer_id' => ['required', 'integer:strict', 'min:1'],
            ])->errors()->messages();
            foreach ($fieldErrors as $field => $messages) {
                $errors[] = $context.' '.$field.': '.implode(' ', $messages);
            }
            foreach (array_diff(array_keys($record), ['treatment_id', 'fertilizer_id']) as $field) {
                $errors[] = $context.' '.$field.': unsupported field.';
            }
            if ($fieldErrors !== []) {
                continue;
            }
            $pair = $record['treatment_id'].':'.$record['fertilizer_id'];
            if (isset($seen[$pair])) {
                $duplicates++;
                $errors[] = $context.' relationship: duplicate pair; first appears at record '.($seen[$pair] + 1).' (index '.$seen[$pair].').';
            } else {
                $seen[$pair] = $index;
            }
        }
        if ($errors !== []) {
            $this->command?->error('Duplicate input records: '.$duplicates);

            throw new UnexpectedValueException(implode(PHP_EOL, $errors));
        }

        return $records;
    }

    private function assertUniqueConstraint(BelongsToMany $relationship): void
    {
        $keys = [$relationship->getForeignPivotKeyName(), $relationship->getRelatedPivotKeyName()];
        foreach (Schema::getIndexes($relationship->getTable()) as $index) {
            if ($index['unique'] && count($index['columns']) === count($keys) && array_diff($keys, $index['columns']) === []) {
                return;
            }
        }

        throw new RuntimeException(basename(self::FILE).' [schema]: '.$relationship->getTable()
            .' requires a unique constraint on ('.implode(', ', $keys).'). No relationships were imported.');
    }

    /** @param array<string, mixed> $record */
    private function context(int $index, array $record): string
    {
        return basename(self::FILE).' [record '.($index + 1).' (index '.$index.'); treatment_id='
            .json_encode($record['treatment_id'] ?? null, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            .'; fertilizer_id='.json_encode($record['fertilizer_id'] ?? null, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).']';
    }
}
