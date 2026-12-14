<?php

namespace Database\Seeders;

use App\Models\SoilAssessmentType;
use Illuminate\Database\Seeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use RuntimeException;
use Throwable;

class SoilAssessmentTypeSeeder extends Seeder
{
    /** Initial catalog only; runtime options are read from the database. */
    public const OPTIONS = [
        'soil_texture' => ['loamy', 'silt', 'silty_clay_loam', 'silty_clay', 'loamy_sand', 'clay_loam',
            'clayey', 'sandy_loam', 'sandy_clay', 'sandy_clay_loam', 'silt_loam', 'sandy', 'other', 'unknown'],
        'soil_color' => ['black', 'dark_brown', 'brown', 'light_brown', 'reddish_brown', 'red', 'yellowish_brown',
            'yellow', 'gray', 'whitish', 'other', 'unknown'],
        'water_behavior' => ['dries_very_fast', 'dries_quickly', 'normal_retention', 'retains_moisture', 'surface_runoff', 'water_accumulates', 'unknown'],
        'crop_performance' => ['very_good', 'good', 'average', 'slow_growth', 'poor', 'uneven_growth', 'unknown'],
        'soil_moisture' => ['very_dry', 'dry', 'slightly_moist', 'moist', 'highly_moist', 'wet', 'waterlogged', 'unknown'],
        'soil_problems' => ['soil_compaction', 'surface_white_crust', 'waterlogging', 'soil_erosion', 'stony_soil', 'surface_crusting',
            'deep_cracks', 'excessive_stickiness', 'hard_clods', 'shallow_soil', 'subsoil_hardpan', 'excessive_dust', 'soil_debris',
            'other', 'no_problem', 'unknown'],
    ];

    /** Asset references verified against the existing frontend; special cards retain their icon keys. */
    public const FILE = 'data/soil-assessment-types/soil_assessment_types_with_translations.json';

    public function run(): void
    {
        $filePath = database_path(self::FILE);
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('Soil assessment JSON is missing or unreadable: '.$filePath);
        }
        try {
            $records = File::json($filePath, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid soil assessment JSON: '.$exception->getMessage(), previous: $exception);
        }
        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('The soil assessment JSON must contain a list of records.');
        }

        $slugs = [];
        foreach ($records as $record) {
            if (is_string($record['slug'] ?? null) && trim($record['slug']) !== '') {
                $slugs[] = $record['slug'];
            }
        }
        [$keys, $existing] = $this->slugLookups(array_values(array_unique([...$slugs, ...SoilAssessmentType::RESERVED])));
        $reservedKeys = array_flip(array_intersect_key($keys, array_flip(SoilAssessmentType::RESERVED)));
        $seen = [];
        $duplicates = [];
        $counts = ['Total JSON records' => count($records), 'Unique JSON slugs' => count(array_unique(array_intersect_key($keys, array_flip($slugs)))),
            'Assessment types inserted' => 0, 'English translations inserted' => 0, 'Hindi translations inserted' => 0,
            'Total translations inserted' => 0, 'Existing database slugs skipped' => 0, 'Duplicate JSON slugs skipped' => 0,
            'Invalid records skipped' => 0, 'Failed records' => 0];

        $this->command?->warn('The import checks ordinary slugs globally and reserved slugs per assessment type. The schema enforces uniqueness per assessment type.');
        foreach ($records as $index => $record) {
            $validator = Validator::make(['option' => $record], [
                'option' => ['required', 'array'],
                'option.assessment_type' => ['required', Rule::in(SoilAssessmentType::CATEGORIES)],
                'option.slug' => ['required', 'string', 'max:100'],
                'option.image' => ['present', 'nullable', 'string', 'max:500'],
                'option.sort_order' => ['required', 'integer', 'between:0,4294967295'],
                'option.status' => ['required', 'boolean'],
                'option.created_at' => ['required', 'date_format:Y-m-d H:i:s.u,Y-m-d H:i:s'],
                'option.updated_at' => ['required', 'date_format:Y-m-d H:i:s.u,Y-m-d H:i:s'],
                'option.translation' => ['required', 'array', 'list', 'size:2'],
                'option.translation.*' => ['required', 'array:locale,title,short_description,description'],
                'option.translation.*.locale' => ['required', 'distinct', Rule::in(array_keys(config('languages.supported'))), Rule::in(['en', 'hi'])],
                'option.translation.*.title' => ['required', 'string', 'max:150'],
                'option.translation.*.short_description' => ['present', 'nullable', 'string', 'max:65535'],
                'option.translation.*.description' => ['present', 'nullable', 'string', 'max:65535'],
            ]);
            if ($validator->fails()) {
                $counts['Invalid records skipped']++;
                $this->command?->warn('Invalid record #'.($index + 1).': '.implode(' ', $validator->errors()->all()));

                continue;
            }

            $record = $validator->validated()['option'];
            $slug = $record['slug'];
            $key = $keys[$slug];
            $type = $record['assessment_type'];
            $isReserved = isset($reservedKeys[$key]);
            $identity = $isReserved ? $type.':'.$key : $key;
            if (isset($seen[$identity])) {
                $counts['Duplicate JSON slugs skipped']++;
                $duplicates[$slug] = true;

                continue;
            }
            $seen[$identity] = true;
            if ($isReserved ? isset($existing[$key][$type]) : isset($existing[$key])) {
                $counts['Existing database slugs skipped']++;

                continue;
            }

            try {
                DB::transaction(function () use ($record): void {
                    $option = new SoilAssessmentType(Arr::only($record, ['assessment_type', 'slug', 'image', 'sort_order', 'status']));
                    $option->created_at = $record['created_at'];
                    $option->updated_at = $record['updated_at'];
                    $option->save();
                    $option->translations()->createMany($record['translation']);
                }, attempts: 3);
            } catch (Throwable $exception) {
                if ($exception instanceof UniqueConstraintViolationException && SoilAssessmentType::query()->where('slug', $slug)
                    ->when($isReserved, fn ($query) => $query->where('assessment_type', $type))->exists()) {
                    $counts['Existing database slugs skipped']++;

                    continue;
                }

                $counts['Failed records']++;
                $this->report($counts, $duplicates);

                throw new RuntimeException("Failed to import soil assessment type {$slug}. Its writes were rolled back.", previous: $exception);
            }

            $existing[$key][$type] = true;
            $counts['Assessment types inserted']++;
            $counts['English translations inserted']++;
            $counts['Hindi translations inserted']++;
            $counts['Total translations inserted'] += 2;
        }

        $this->report($counts, $duplicates);
    }

    /**
     * Use the stored column's MySQL/MariaDB collation for both existing and source slugs.
     * The SQLite migration uses binary string comparisons.
     *
     * @param  list<string>  $slugs
     * @return array{array<string, int|string>, array<int|string, array<string, true>>}
     */
    private function slugLookups(array $slugs): array
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || $slugs === []) {
            $existing = SoilAssessmentType::query()->get(['slug', 'assessment_type'])->groupBy('slug')
                ->map(fn ($rows): array => array_fill_keys($rows->pluck('assessment_type')->all(), true))->all();

            return [array_combine($slugs, $slugs), $existing];
        }

        $column = DB::selectOne('SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['soil_assessment_types', 'slug']);
        if ($column === null || ! preg_match('/^\w+$/D', $column->charset) || ! preg_match('/^\w+$/D', $column->collation)) {
            throw new RuntimeException('Could not resolve the soil assessment slug collation.');
        }

        $rows = DB::table('soil_assessment_types')->select('slug', 'assessment_type');
        foreach ($slugs as $slug) {
            $rows->unionAll(DB::query()->selectRaw('? AS slug, NULL AS assessment_type', [$slug]));
        }
        $ranked = DB::query()->fromSub($rows, 'import_slugs')
            ->selectRaw("slug, assessment_type, DENSE_RANK() OVER (ORDER BY CONVERT(slug USING {$column->charset}) COLLATE {$column->collation}) AS slug_key")
            ->get();

        return [
            $ranked->whereNull('assessment_type')->pluck('slug_key', 'slug')->all(),
            $ranked->whereNotNull('assessment_type')->groupBy('slug_key')
                ->map(fn ($rows): array => array_fill_keys($rows->pluck('assessment_type')->all(), true))->all(),
        ];
    }

    /** @param array<string, int> $counts @param array<string, true> $duplicates */
    private function report(array $counts, array $duplicates): void
    {
        $counts['Total records skipped'] = $counts['Existing database slugs skipped'] + $counts['Duplicate JSON slugs skipped'] + $counts['Invalid records skipped'];
        foreach ($counts as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
        $this->command?->info('Duplicate slugs: '.($duplicates === [] ? 'none' : implode(', ', array_keys($duplicates))));
    }
}
