<?php

namespace App\Services\SoilTest;

use App\Exceptions\SmartActionConflictException;
use App\Models\FarmCropActivity;
use App\Models\SoilTest;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Soil Test reports opened from a Crop Timeline activity: which report to show, the farm's history
 * and the writes (a new report, its results, more files).
 *
 * - Lookups are owner-scoped through the activity (404 for another farmer, 422 when the template
 *   does not offer the action). Reports belong to the activity's farm.
 * - Writes need an active crop (409). Each records the action's usage and may start a pending
 *   activity in the same transaction; it never completes the activity.
 * - The farm, crop and area come from the server, never from the request. A new report's sample
 *   area is `unknown`: uploading from a crop does not show where the sample came from (SRS §8.2).
 * - Report files are read automatically when reading is on (SoilTestExtractionService); only the
 *   farmer's Verify & Save turns what was read into results.
 */
class SoilTestService
{
    public const ACTION = 'soil_test';

    public function __construct(private SoilAssessmentContextResolver $contexts, private SoilTestExtractionService $extractions) {}

    /** @return array{0: FarmCropActivity, 1: SoilAssessmentContext} */
    public function context(int $userId, string $activityId, bool $lock = false): array
    {
        $activity = FarmCropActivity::offering($userId, $activityId, self::ACTION, $lock);

        return [$activity, $this->contexts->forCycle($activity->cycle)];
    }

    /** The farm's reports, newest first: dated reports by test date, then undated ones; ties by saved time and id. */
    public function reports(SoilAssessmentContext $context): Builder
    {
        return SoilTest::query()->where('farm_id', $context->farm->id)->with(['results', 'farmCropCycle.crop.translations'])
            ->orderByRaw('test_date is null')->orderByDesc('test_date')->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * The report shown when the dialog opens: this crop's newest report, else the newest applicable
     * whole-farm report, else the newest applicable report of another crop with the same area.
     * It is never copied, so several crops can show the same farm report.
     */
    public function displayed(SoilAssessmentContext $context): ?SoilTest
    {
        $reports = $this->reports($context)->get();
        $applicable = fn (string $scope): ?SoilTest => $reports->first(
            fn (SoilTest $test): bool => $test->area_scope === $scope && self::areaMatch($context, $test) === 'applicable');

        return ($context->cycle === null ? null : $reports->firstWhere('farm_crop_cycle_id', $context->cycle->id))
            ?? $applicable('farm') ?? $applicable('crop_area');
    }

    public function find(SoilAssessmentContext $context, string $id): SoilTest
    {
        return $this->reports($context)->findOrFail($id);
    }

    /** One page of the farm's reports: `all`, `farm` (whole farm or saved without a crop) or `crop` (saved on a crop). */
    public function history(SoilAssessmentContext $context, string $filter): LengthAwarePaginator
    {
        $savedOnCrop = fn (Builder $query): Builder => $query->whereNotNull('farm_crop_cycle_id')
            ->orWhereNotNull('area_snapshot->source_crop_cycle_id');

        return $this->reports($context)
            ->when($filter === 'farm', fn (Builder $query): Builder => $query->where(
                fn (Builder $query): Builder => $query->where('area_scope', 'farm')->orWhereNot($savedOnCrop)))
            ->when($filter === 'crop', fn (Builder $query): Builder => $query->where('area_scope', '!=', 'farm')->where($savedOnCrop))
            ->paginate((int) config('soil_test.history_per_page'));
    }

    /** 'current_crop', 'farm' (a whole-farm report, or one saved without a crop) or 'previous_crop'. */
    public static function origin(SoilAssessmentContext $context, SoilTest $test): string
    {
        $crop = $test->farm_crop_cycle_id ?? $test->area_snapshot['source_crop_cycle_id'] ?? null;

        return match (true) {
            $crop !== null && $crop === $context->cycle?->id => 'current_crop',
            $test->area_scope === 'farm' || $crop === null => 'farm',
            default => 'previous_crop',
        };
    }

    /**
     * The soil test the Soil Health Report uses: the newest one that describes this area
     * (isApplicable), whatever crop or farm it was saved on.
     */
    public function latestApplicable(SoilAssessmentContext $context): ?SoilTest
    {
        return $this->reports($context)->get()->first(fn (SoilTest $test): bool => self::isApplicable($context, $test));
    }

    /**
     * A test saved on this crop with an unknown sample area counts while the crop's recorded area
     * still matches; any other test only by areaMatch. An unknown-area test of another crop never counts.
     */
    public static function isApplicable(SoilAssessmentContext $context, SoilTest $test): bool
    {
        if ($test->area_scope === 'unknown' && $context->cycle !== null && $test->farm_crop_cycle_id === $context->cycle->id) {
            return $context->applicability($context->areaScope, $test->area_snapshot) === 'applicable';
        }

        return self::areaMatch($context, $test) === 'applicable';
    }

    /**
     * Whether the sample describes this crop's area: 'applicable', 'area_unknown' or 'different_area'.
     * An unknown sample area is never applicable. Farm and crop-area reports follow Soil Assessment's
     * boundary rules: never by equal size or by farm alone.
     */
    public static function areaMatch(SoilAssessmentContext $context, SoilTest $test): string
    {
        if ($test->area_scope === 'unknown') {
            return 'area_unknown';
        }

        return match ($context->applicability($test->area_scope, $test->area_snapshot)) {
            'applicable' => 'applicable',
            'different_area' => 'different_area',
            default => 'area_unknown',
        };
    }

    /** Changes on every write. A write sends it back (`expected_updated_at`), so saving over a newer change is a 409. */
    public static function version(SoilTest $test): string
    {
        return $test->updated_at->toISOString();
    }

    /**
     * Saves a new report on this crop with its files and/or results. A repeated Idempotency-Key
     * returns the first report instead of saving another.
     *
     * @param  array<string, mixed>  $input  validated StoreSoilTestRequest data
     * @param  list<UploadedFile>  $files
     * @return array{0: FarmCropActivity, 1: SoilAssessmentContext, 2: SoilTest}
     */
    public function create(int $userId, string $activityId, array $input, array $files, string $idempotencyKey): array
    {
        $fingerprint = $this->fingerprint([$activityId, Arr::except($input, 'files')], $files);
        $id = $this->once($userId, $idempotencyKey, $fingerprint, function () use ($userId, $activityId, $input, $files): int {
            $paths = [];
            try {
                return DB::transaction(function () use ($userId, $activityId, $input, $files, &$paths): int {
                    [$activity, $context] = $this->writableContext($userId, $activityId);
                    $test = new SoilTest(Arr::only($input, ['test_date', 'sample_collected_at', 'laboratory_name', 'report_number', 'notes']));
                    $test->forceFill(['farm_id' => $context->farm->id, 'farm_crop_cycle_id' => $context->cycle->id,
                        'area_scope' => 'unknown', 'area_snapshot' => $context->areaSnapshot,
                        'report_files' => $this->putFiles($context, $files, $paths) ?: null])->save();
                    $this->saveResults($test, $input['results'] ?? []);
                    $this->extractions->afterUpload($test, $userId);
                    $this->recordUse($activity);

                    return $test->id;
                });
            } catch (Throwable $exception) {
                $this->deleteFiles($paths);
                throw $exception;
            }
        });

        return $this->saved($userId, $activityId, $id);
    }

    /**
     * Adds, corrects or removes results of a report. Listed parameters are saved, `remove` deletes
     * one, and unlisted results stay as they are. Another crop's or the farm's report needs
     * `confirm_shared_correction`; it is never moved to this crop.
     *
     * @param  array<string, mixed>  $input  validated UpdateSoilTestResultsRequest data
     * @return array{0: FarmCropActivity, 1: SoilAssessmentContext, 2: SoilTest}
     */
    public function updateResults(int $userId, string $activityId, string $testId, array $input): array
    {
        DB::transaction(function () use ($userId, $activityId, $testId, $input): void {
            [$activity, $context] = $this->writableContext($userId, $activityId);
            $test = $this->lockReport($context, $testId);
            if ($input['expected_updated_at'] !== self::version($test)) {
                throw new SmartActionConflictException('stale_revision', __('soil_test.conflicts.stale_revision'));
            }
            $this->ensureConfirmed($context, $test, (bool) ($input['confirm_shared_correction'] ?? false));
            $this->saveResults($test, $input['results']);
            // A report keeps a file or at least one result (SRS §11.1).
            if ($test->fileRefs() === [] && ! $test->results()->exists()) {
                throw ValidationException::withMessages(['results' => [__('soil_test.validation.required')]]);
            }
            $this->extractions->afterManualResults($test);
            $test->touch();
            $this->recordUse($activity);
        });

        return $this->saved($userId, $activityId, (int) $testId);
    }

    /**
     * Adds report pages or files to a report. Another crop's or the farm's report needs
     * `confirm_shared_correction`. A repeated Idempotency-Key adds nothing more.
     *
     * @param  array<string, mixed>  $input  validated StoreSoilTestFilesRequest data
     * @param  list<UploadedFile>  $files
     * @return array{0: FarmCropActivity, 1: SoilAssessmentContext, 2: SoilTest}
     */
    public function addFiles(int $userId, string $activityId, string $testId, array $input, array $files, string $idempotencyKey): array
    {
        $fingerprint = $this->fingerprint([$activityId, $testId, Arr::except($input, 'files')], $files);
        $this->once($userId, $idempotencyKey, $fingerprint, function () use ($userId, $activityId, $testId, $input, $files): int {
            $paths = [];
            try {
                DB::transaction(function () use ($userId, $activityId, $testId, $input, $files, &$paths): void {
                    [$activity, $context] = $this->writableContext($userId, $activityId);
                    $test = $this->lockReport($context, $testId);
                    $this->ensureConfirmed($context, $test, (bool) ($input['confirm_shared_correction'] ?? false));
                    $max = (int) config('soil_test.files.max_files');
                    if (count($test->fileRefs()) + count($files) > $max) {
                        throw ValidationException::withMessages(['files' => [__('soil_test.validation.file_limit', ['max' => $max])]]);
                    }
                    $test->forceFill(['report_files' => [...$test->fileRefs(), ...$this->putFiles($context, $files, $paths)]])->save();
                    $this->extractions->afterFilesAdded($test, $userId);
                    $this->recordUse($activity);
                });
            } catch (Throwable $exception) {
                $this->deleteFiles($paths);
                throw $exception;
            }

            return (int) $testId;
        });

        return $this->saved($userId, $activityId, (int) $testId);
    }

    /**
     * Reads a saved report when the farmer asks ("Read values from report", "Try again"). Nothing is
     * saved yet, so no usage is recorded.
     */
    public function startExtraction(int $userId, string $activityId, string $testId): SoilTest
    {
        return DB::transaction(function () use ($userId, $activityId, $testId): SoilTest {
            [, $context] = $this->writableContext($userId, $activityId);
            $test = $this->lockReport($context, $testId);
            $this->extractions->requestByFarmer($test, $userId);

            return $test;
        });
    }

    /**
     * Verify & Save of a reading: the checked values become the report's results, confirmed by the
     * farmer. Like every write it records usage; a repeated confirmation records nothing. A shared
     * report needs `confirm_shared_correction`, as for a manual correction.
     *
     * @param  array<string, mixed>  $input  validated ConfirmSoilTestExtractionRequest data
     * @return array{0: FarmCropActivity, 1: SoilAssessmentContext, 2: SoilTest}
     */
    public function confirmExtraction(int $userId, string $activityId, string $testId, array $input): array
    {
        DB::transaction(function () use ($userId, $activityId, $testId, $input): void {
            [$activity, $context] = $this->writableContext($userId, $activityId);
            $test = $this->lockReport($context, $testId);
            $this->ensureConfirmed($context, $test, (bool) ($input['confirm_shared_correction'] ?? false));
            if ($this->extractions->confirm($test, $userId, $input)) {
                $this->recordUse($activity);
            }
        });

        return $this->saved($userId, $activityId, (int) $testId);
    }

    /**
     * Saves one parameter's result: the reported text as written, the number and sign read from it,
     * its unit, basis and method, and where the value came from.
     *
     * @param  array<string, mixed>  $result
     * @param  array{entry_source: string, source_reference: ?array<string, mixed>, confirmed_at: ?DateTimeInterface}  $provenance
     */
    public static function writeResult(SoilTest $test, string $code, array $result, array $provenance): void
    {
        $reported = SoilTestParameters::clean($result['reported_value']);
        $test->results()->updateOrCreate(['parameter_code' => $code], [
            'reported_value' => $reported,
            ...(SoilTestParameters::parse($reported) ?? ['numeric_value' => null, 'qualifier' => null]),
            'unit_code' => SoilTestParameters::isUnitless($code) ? 'unitless' : ($result['unit_code'] ?? null),
            'reporting_basis' => $result['reporting_basis'] ?? null,
            'test_method' => $result['test_method'] ?? null,
            ...$provenance,
        ]);
    }

    /** @return array{id: string, storage_key: string, mime_type: ?string, size: ?int, name: string} */
    public function file(SoilAssessmentContext $context, string $testId, string $fileId): array
    {
        $ref = collect($this->find($context, $testId)->fileRefs())->firstWhere('id', $fileId);
        abort_if($ref === null, 404);

        return $ref;
    }

    /**
     * Saves each listed result as entered by hand (`entry_source` manual). `remove` deletes that
     * parameter's result. Saving is the farmer's confirmation of exactly the submitted values: they
     * get `confirmed_at`; results not in the request keep their state, and a parameter left out is
     * not tested (never zero).
     *
     * @param  array<string, array<string, mixed>>  $results
     */
    private function saveResults(SoilTest $test, array $results): void
    {
        $confirmedAt = now();
        foreach ($results as $code => $result) {
            if (filter_var($result['remove'] ?? false, FILTER_VALIDATE_BOOL)) {
                $test->results()->where('parameter_code', $code)->delete();

                continue;
            }
            self::writeResult($test, $code, $result, ['entry_source' => 'manual', 'source_reference' => null, 'confirmed_at' => $confirmedAt]);
        }
    }

    /** @return array{0: FarmCropActivity, 1: SoilAssessmentContext, 2: SoilTest} the fresh state after a write */
    private function saved(int $userId, string $activityId, int $id): array
    {
        [$activity, $context] = $this->context($userId, $activityId);

        return [$activity, $context, $this->find($context, (string) $id)];
    }

    /** @return array{0: FarmCropActivity, 1: SoilAssessmentContext} */
    private function writableContext(int $userId, string $activityId): array
    {
        [$activity, $context] = $this->context($userId, $activityId, lock: true);
        if (! $context->canWrite()) {
            throw new SmartActionConflictException('read_only', __('soil_test.conflicts.read_only'));
        }

        return [$activity, $context];
    }

    private function lockReport(SoilAssessmentContext $context, string $id): SoilTest
    {
        return SoilTest::query()->where('farm_id', $context->farm->id)->lockForUpdate()->findOrFail($id);
    }

    /** The farm's report or another crop's report is shared: changing it needs the farmer's confirmation (422). */
    private function ensureConfirmed(SoilAssessmentContext $context, SoilTest $test, bool $confirmed): void
    {
        if (self::origin($context, $test) !== 'current_crop' && ! $confirmed) {
            throw ValidationException::withMessages(['confirm_shared_correction' => [__('soil_test.validation.shared_confirmation')]]);
        }
    }

    private function recordUse(FarmCropActivity $activity): void
    {
        $activity->recordSmartActionUse(self::ACTION);
        $activity->markRecordAdded();
    }

    /**
     * Runs a create once per farmer and Idempotency-Key: repeating the same request returns the
     * first result (the report id) instead of saving again; the key with a different request is a
     * 409. The key is kept in the cache, so no table column is needed.
     */
    private function once(int $userId, string $key, string $fingerprint, Closure $write): int
    {
        $cacheKey = 'soil-test-write:'.hash('sha256', $userId.'|'.$key);

        return Cache::lock("$cacheKey:lock", 60)->block(30, function () use ($cacheKey, $fingerprint, $write): int {
            $first = Cache::get($cacheKey);
            if (is_array($first)) {
                if (! hash_equals($first['fingerprint'], $fingerprint)) {
                    throw new SmartActionConflictException('idempotency', __('soil_test.conflicts.idempotency'));
                }

                return $first['soil_test_id'];
            }
            $id = $write();
            Cache::put($cacheKey, ['fingerprint' => $fingerprint, 'soil_test_id' => $id], now()->addHours((int) config('soil_test.idempotency_hours')));

            return $id;
        });
    }

    /**
     * @param  array<int, mixed>  $request
     * @param  list<UploadedFile>  $files
     */
    private function fingerprint(array $request, array $files): string
    {
        $contents = array_map(fn (UploadedFile $file): string => (string) hash_file('sha256', $file->getRealPath()), $files);

        return hash('sha256', json_encode([$request, $contents], JSON_THROW_ON_ERROR));
    }

    /**
     * Stores the uploaded files privately under the farm and returns their refs. `$paths` collects
     * every stored path, so a failed write can delete them.
     *
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $paths
     * @return list<array{id: string, storage_key: string, mime_type: string, size: int, name: string}>
     */
    private function putFiles(SoilAssessmentContext $context, array $files, array &$paths): array
    {
        $disk = Storage::disk(config('soil_test.files.disk'));
        $directory = config('soil_test.files.directory').'/'.$context->farm->id;
        $refs = [];
        foreach ($files as $file) {
            $id = (string) Str::uuid();
            $path = $disk->putFileAs($directory, $file, $id.'.'.$file->guessExtension(), ['visibility' => 'private']);
            if ($path === false) {
                throw new RuntimeException('Unable to store the soil test report file.');
            }
            $paths[] = $path;
            $refs[] = ['id' => $id, 'storage_key' => $path, 'mime_type' => (string) $file->getMimeType(), 'size' => (int) $file->getSize(),
                'name' => Str::limit(basename($file->getClientOriginalName()), 200, '') ?: basename($path)];
        }

        return $refs;
    }

    /** @param  list<string>  $paths */
    private function deleteFiles(array $paths): void
    {
        $disk = Storage::disk(config('soil_test.files.disk'));
        foreach ($paths as $path) {
            try {
                if (! $disk->delete($path)) {
                    Log::warning('Soil test file cleanup failed.');
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
