<?php

namespace App\Services\SoilTest;

use App\Exceptions\SmartActionConflictException;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropEditDraft;
use App\Models\SoilTest;
use App\Services\CropTimeline\SmartActionUsage;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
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
 * - Writes need an active crop (409). Each may start a pending activity in the same transaction;
 *   it never completes the activity. Whether the action is used is derived from the reports
 *   (SmartActionUsage), never stored.
 * - The farm, crop and area come from the server, never from the request. A new report's sample
 *   area is `unknown`: uploading from a crop does not show where the sample came from (SRS §8.2).
 * - Report files are stored privately; results are entered and confirmed by the farmer.
 * - A report with one eligible file may be read once (SoilTestExtractor): the candidates wait on
 *   the report until the farmer saves the results with their `extraction_attempt_id`. Reading
 *   does not start the activity.
 * - A report can be deleted completely (destroy()): its row, results and reading, then its files
 *   that nothing else lists. The activity status stays: it records what the farmer did.
 * - A just-saved upload whose first reading shows it is not a clear soil test report (read()) is
 *   deleted the same way, and the activity its save started goes back to pending.
 */
class SoilTestService
{
    public const ACTION = 'soil_test';

    /** Reading errors that show the file is not a clear soil test report (not a technical failure). */
    public const DISCARD_ERRORS = ['unreadable', 'no_values_found', 'low_quality'];

    public function __construct(private SoilAssessmentContextResolver $contexts, private SoilTestExtractor $extractor) {}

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
     * It is never copied, so several crops can show the same farm report. `$usable` keeps only some
     * reports in the same order (the Soil Report uses reports with confirmed results).
     *
     * @param  (Closure(SoilTest): bool)|null  $usable
     */
    public function displayed(SoilAssessmentContext $context, ?Closure $usable = null): ?SoilTest
    {
        $reports = $this->reports($context)->get()->when($usable !== null, fn (Collection $reports): Collection => $reports->filter($usable));
        $applicable = fn (string $scope): ?SoilTest => $reports->first(
            fn (SoilTest $test): bool => $test->area_scope === $scope && self::areaMatch($context, $test) === 'applicable');

        return ($context->cycle === null ? null : $reports->firstWhere('farm_crop_cycle_id', $context->cycle->id))
            ?? $applicable('farm') ?? $applicable('crop_area');
    }

    public function find(SoilAssessmentContext $context, string $id): SoilTest
    {
        return $this->reports($context)->findOrFail($id);
    }

    /**
     * One page of the farm's reports: `all`, `farm` (whole farm or saved without a crop) or `crop`
     * (saved on a crop). `$page` overrides the request's page.
     */
    public function history(SoilAssessmentContext $context, string $filter, ?int $page = null): LengthAwarePaginator
    {
        $savedOnCrop = fn (Builder $query): Builder => $query->whereNotNull('farm_crop_cycle_id')
            ->orWhereNotNull('area_snapshot->source_crop_cycle_id');

        return $this->reports($context)
            ->when($filter === 'farm', fn (Builder $query): Builder => $query->where(
                fn (Builder $query): Builder => $query->where('area_scope', 'farm')->orWhereNot($savedOnCrop)))
            ->when($filter === 'crop', fn (Builder $query): Builder => $query->where('area_scope', '!=', 'farm')->where($savedOnCrop))
            ->paginate((int) config('soil_test.history_per_page'), page: $page);
    }

    /**
     * Why this crop cannot delete the report, or null when it can: `read_only` (the crop is no
     * longer active), `other_crop` (saved on another active crop) or `historical_crop` (saved on a
     * completed or cancelled crop). This crop's report, a whole-farm report and a report whose crop
     * was deleted can be deleted.
     */
    public static function deleteBlocker(SoilAssessmentContext $context, SoilTest $test): ?string
    {
        $crop = $test->farmCropCycle;

        return match (true) {
            ! $context->canWrite() => 'read_only',
            $crop === null || $crop->id === $context->cycle?->id || $test->area_scope === 'farm' => null,
            $crop->status === 'active' => 'other_crop',
            default => 'historical_crop',
        };
    }

    /**
     * How many other crops of the farm show each report (report id → count): every crop that is
     * not a draft, completed and cancelled crops too, by the same rule as `displayed()`.
     *
     * @return array<int, int>
     */
    public function sharedWith(SoilAssessmentContext $context): array
    {
        $counts = [];
        $crops = FarmCropCycle::query()->where('farm_id', $context->farm->id)->where('status', '!=', 'draft')
            ->when($context->cycle !== null, fn (Builder $query): Builder => $query->whereKeyNot($context->cycle->id))->get();
        foreach ($crops as $crop) {
            $id = $this->displayed($this->contexts->forCycle($crop))?->id;
            if ($id !== null) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Deletes a report completely: its results and reading with the row in one transaction, then,
     * after commit, each file no other report or crop edit draft lists. A file that cannot be
     * deleted is logged and does not fail the delete. The activity status stays.
     * 404 for a missing report; 409 while it is being read, when stale or when deleteBlocker() refuses.
     *
     * @return array{0: FarmCropActivity, 1: SoilAssessmentContext} the fresh state after the delete
     */
    public function destroy(int $userId, string $activityId, string $testId, string $expectedUpdatedAt): array
    {
        [, $context] = $this->context($userId, $activityId);
        $test = $this->find($context, $testId);
        $lock = Cache::lock('soil-test-extraction:'.$test->id, (int) config('soil_test.extraction.lock_seconds'));
        if (! $lock->get()) {
            throw new SmartActionConflictException('extraction_busy', __('soil_test.conflicts.extraction_busy'));
        }

        try {
            $files = DB::transaction(function () use ($userId, $activityId, $testId, $expectedUpdatedAt): array {
                [, $context] = $this->writableContext($userId, $activityId);
                $test = $this->lockReport($context, $testId);
                $blocker = self::deleteBlocker($context, $test);
                if ($blocker !== null) {
                    throw new SmartActionConflictException($blocker, __("soil_test.conflicts.$blocker"));
                }
                if ($expectedUpdatedAt !== self::version($test)) {
                    throw new SmartActionConflictException('stale_revision', __('soil_test.conflicts.stale_revision'));
                }

                return $this->deleteReport($test);
            });
        } finally {
            $lock->release();
        }
        $this->deleteUnusedFiles((int) $testId, $files);

        return $this->context($userId, $activityId);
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
                    $starts = $activity->tracksStatus() && $activity->status === 'pending';
                    $activity->markRecordAdded();
                    if ($starts && $test->fileRefs() !== []) {
                        // If the first reading shows the upload is not a soil test report, it is deleted
                        // and this start undone (read()).
                        $test->forceFill(['extraction_result' => ['started_activity' => ['id' => $activity->id,
                            'started_at' => $activity->refresh()->started_at?->format('Y-m-d H:i:s')]]])->save();
                    }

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
            $attemptId = $input['extraction_attempt_id'] ?? null;
            if ($attemptId !== null && ($test->extraction_status !== 'review_required' || ($test->extraction_result['attempt_id'] ?? null) !== $attemptId)) {
                throw new SmartActionConflictException('stale_extraction', __('soil_test.conflicts.stale_extraction'));
            }
            $this->saveResults($test, $input['results'], $attemptId === null ? null : $test->extraction_result);
            // A report keeps a file or at least one result (SRS §11.1).
            if ($test->fileRefs() === [] && ! $test->results()->exists()) {
                throw ValidationException::withMessages(['results' => [__('soil_test.validation.required')]]);
            }
            if ($attemptId !== null) {
                $test->forceFill(['extraction_status' => 'completed']);
            }
            $test->touch();
            $activity->markRecordAdded();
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
                    $test->forceFill(['report_files' => [...$test->fileRefs(), ...$this->putFiles($context, $files, $paths)]]);
                    // Candidates read from the old file no longer describe the report.
                    if (in_array($test->extraction_status, ['review_required', 'failed'], true)) {
                        $test->forceFill(['extraction_status' => 'not_requested', 'extraction_result' => ['warnings' => [['code' => 'files_changed']]],
                            'extraction_error' => null, 'extraction_attempts' => 0]);
                    }
                    $test->save();
                    $activity->markRecordAdded();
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
     * Reads the report's file in this request and stores the candidates on the report. A report
     * already read from the same file returns the stored reading without OCR. A shared report needs
     * no confirmation: reading changes no result. Returns the report and whether OCR ran.
     *
     * A reading that shows the file is not a clear soil test report (DISCARD_ERRORS) deletes a
     * just-saved upload (discardable()) instead of storing the failure: the report is null and the
     * fourth value is the error. Technical failures (OCR unavailable, timeout) are stored as before.
     *
     * @return array{0: SoilAssessmentContext, 1: ?SoilTest, 2: bool, 3: ?string}
     */
    public function read(int $userId, string $activityId, string $testId): array
    {
        [, $context] = $this->writableContext($userId, $activityId);
        $test = $this->find($context, $testId);
        $lock = Cache::lock('soil-test-extraction:'.$test->id, (int) config('soil_test.extraction.lock_seconds'));
        if (! $lock->get()) {
            throw new SmartActionConflictException('extraction_busy', __('soil_test.conflicts.extraction_busy'));
        }

        try {
            $test->refresh();
            $file = $test->fileRefs()[0] ?? null;
            if (in_array($test->extraction_status, ['review_required', 'completed'], true)
                && ($test->extraction_result['file_id'] ?? null) === ($file['id'] ?? false)) {
                return [$context, $test, false, null];
            }
            $reason = self::extractionBlocker($test);
            if ($reason !== null) {
                throw ValidationException::withMessages(['extraction' => [__("soil_test.extraction.reasons.$reason")]]);
            }

            $path = Storage::disk(config('soil_test.files.disk'))->path($file['storage_key']);
            $result = $this->extractor->extract($path, $context->farm->state_id);
            if (in_array($result['error'], self::DISCARD_ERRORS, true) && $this->discard($userId, $activityId, $testId)) {
                return [$context, null, true, $result['error']];
            }
            $read = $result['status'] === 'read';
            // Reading changes no result, so the report's version (`updated_at`) stays.
            $test->timestamps = false;
            $test->forceFill([
                'extraction_status' => $read ? 'review_required' : 'failed',
                'extraction_result' => ['file_id' => $file['id'], 'attempt_id' => $read ? (string) Str::uuid() : null,
                    ...Arr::only($result, ['candidates', 'not_reported', 'metadata', 'warnings'])],
                'extraction_model' => 'tesseract:'.config('soil_test.extraction.language'),
                'extraction_error' => $result['error'],
                'extracted_at' => now(),
                'extraction_attempts' => $test->extraction_attempts + 1,
            ])->save();
            $test->timestamps = true;
        } finally {
            $lock->release();
        }

        return [$context, $this->find($context, $testId), true, null];
    }

    /**
     * Deletes a just-saved upload whose first reading failed (discardable()) and puts back the
     * activity status its save started. False when the report does not qualify; it is then kept.
     */
    private function discard(int $userId, string $activityId, string $testId): bool
    {
        $files = DB::transaction(function () use ($userId, $activityId, $testId): ?array {
            [, $context] = $this->writableContext($userId, $activityId);
            $test = $this->lockReport($context, $testId);
            if (! self::discardable($context, $test)) {
                return null;
            }
            $files = $this->deleteReport($test);
            $this->undoActivityStart($test->extraction_result['started_activity'] ?? null);

            return $files;
        });
        if ($files === null) {
            return false;
        }
        $this->deleteUnusedFiles((int) $testId, $files);

        return true;
    }

    /**
     * A report that may be deleted after a failed reading: never read before, without results,
     * deletable from this crop, and saved within `discard_within_minutes`. An older file-only report
     * may have been kept on purpose, so it stays.
     */
    private static function discardable(SoilAssessmentContext $context, SoilTest $test): bool
    {
        return $test->extraction_status === 'not_requested' && $test->extraction_attempts === 0
            && ! $test->results()->exists() && self::deleteBlocker($context, $test) === null
            && $test->created_at->greaterThanOrEqualTo(now()->subMinutes((int) config('soil_test.extraction.discard_within_minutes')));
    }

    /**
     * Puts the activity a deleted upload's save started back to pending, only while nothing else has
     * changed it (the reopen rule): still in progress since that same moment, with no note,
     * and none of its record-saving smart actions used. A status the farmer set any other way stays.
     *
     * @param  array{id: int, started_at: ?string}|null  $started  the report's `extraction_result.started_activity`
     */
    private function undoActivityStart(?array $started): void
    {
        $activity = $started === null ? null : FarmCropActivity::query()->with(['template', 'cycle'])->lockForUpdate()->find($started['id']);
        if ($activity === null || $activity->status !== 'in_progress' || $activity->started_at?->format('Y-m-d H:i:s') !== $started['started_at']) {
            return;
        }
        $hasRecords = $activity->notes()->exists()
            || app(SmartActionUsage::class)->forCycle($activity->cycle, $activity->template->smart_actions ?? []) !== [];
        if (! $hasRecords) {
            $activity->forceFill(['status' => 'pending', 'started_at' => null])->save();
        }
    }

    /**
     * Deletes the report's results and row (its reading is in the row). Call inside a transaction,
     * then deleteUnusedFiles() with the returned files after commit.
     *
     * @return list<array{id: string, storage_key: string}>
     */
    private function deleteReport(SoilTest $test): array
    {
        $test->results()->delete();
        $test->delete();

        return $test->fileRefs();
    }

    /**
     * Why the report cannot be read now, or null when it can: `disabled`, `no_file`,
     * `too_many_files`, `unsupported_file`, `file_too_large`, `too_many_pages`, `image_too_small`,
     * `already_read` or `retries_exhausted`.
     */
    public static function extractionBlocker(SoilTest $test): ?string
    {
        $config = config('soil_test.extraction');
        $files = $test->fileRefs();
        $file = $files[0] ?? null;

        return match (true) {
            ! $config['enabled'] => 'disabled',
            $file === null => 'no_file',
            count($files) > $config['max_files'] => 'too_many_files',
            ! in_array($file['mime_type'], $config['mime_types'], true) => 'unsupported_file',
            ($file['size'] ?? 0) > $config['max_kb'] * 1024 => 'file_too_large',
            in_array($test->extraction_status, ['review_required', 'completed'], true) => 'already_read',
            $test->extraction_status === 'failed' && $test->extraction_attempts > $config['max_retries'] => 'retries_exhausted',
            default => self::fileBlocker($file['mime_type'], (int) ($file['size'] ?? 0), self::storedPath($file)),
        };
    }

    /**
     * Why one readable file cannot be read, from its content, or null: `file_too_large`,
     * `too_many_pages` (PDF) or `image_too_small` (photo). Shared by a stored report file and an
     * upload (StoreSoilTestRequest refuses a single file-only upload that cannot be read).
     */
    public static function fileBlocker(string $mimeType, int $bytes, ?string $path): ?string
    {
        $config = config('soil_test.extraction');

        return match (true) {
            $bytes > $config['max_kb'] * 1024 => 'file_too_large',
            $mimeType === 'application/pdf' => self::pdfPages($path) > $config['max_pages'] ? 'too_many_pages' : null,
            default => self::imagePixels($path) < $config['min_pixels'] ? 'image_too_small' : null,
        };
    }

    /** @param  array{storage_key: string}  $file */
    private static function storedPath(array $file): ?string
    {
        $disk = Storage::disk(config('soil_test.files.disk'));

        return $disk->exists($file['storage_key']) ? $disk->path($file['storage_key']) : null;
    }

    /** Width × height of a photo. PHP_INT_MAX when it cannot be measured; the reading then decides. */
    private static function imagePixels(?string $path): int
    {
        $size = $path === null ? false : rescue(fn (): array|false => getimagesize($path), false, false);

        return $size === false ? PHP_INT_MAX : $size[0] * $size[1];
    }

    /**
     * The pages of a PDF, counted from its page objects. 0 when they cannot be counted (compressed
     * object streams); the package then reads what it can.
     */
    private static function pdfPages(?string $path): int
    {
        return $path === null ? 0 : (int) preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', (string) file_get_contents($path));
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
     * With the reading being confirmed (`$extraction`), a value equal to its candidate is
     * `ocr_extracted`, a changed one `ocr_corrected`, one without a candidate `manual`; each keeps
     * the attempt and, for a candidate, what was read (`source_reference`).
     *
     * @param  array<string, array<string, mixed>>  $results
     * @param  array<string, mixed>|null  $extraction  the report's `extraction_result`
     */
    private function saveResults(SoilTest $test, array $results, ?array $extraction = null): void
    {
        $confirmedAt = now();
        $candidates = collect($extraction['candidates'] ?? [])->filter(fn (array $candidate): bool => $candidate['reported_value'] !== null)
            ->keyBy('parameter_code');
        foreach ($results as $code => $result) {
            if (filter_var($result['remove'] ?? false, FILTER_VALIDATE_BOOL)) {
                $test->results()->where('parameter_code', $code)->delete();

                continue;
            }
            $candidate = $candidates->get($code);
            $provenance = ['entry_source' => 'manual', 'source_reference' => null, 'confirmed_at' => $confirmedAt];
            if ($extraction !== null) {
                $provenance['source_reference'] = ['extraction_attempt_id' => $extraction['attempt_id']];
            }
            if ($candidate !== null) {
                $read = Arr::only($candidate, ['reported_value', 'unit_code', 'reporting_basis', 'test_method']);
                $provenance['entry_source'] = self::sameAsRead($code, $result, $read) ? 'ocr_extracted' : 'ocr_corrected';
                $provenance['source_reference'] += ['read' => $read, 'evidence' => $candidate['evidence'], 'page' => $candidate['page']];
            }
            self::writeResult($test, $code, $result, $provenance);
        }
    }

    /**
     * Whether the farmer kept the candidate as read: the same value, unit, basis and method.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $read
     */
    private static function sameAsRead(string $code, array $result, array $read): bool
    {
        $unit = SoilTestParameters::isUnitless($code) ? 'unitless' : ($result['unit_code'] ?? null);

        return SoilTestParameters::clean($result['reported_value']) === SoilTestParameters::clean((string) $read['reported_value'])
            && $unit === (SoilTestParameters::isUnitless($code) ? 'unitless' : $read['unit_code'])
            && ($result['reporting_basis'] ?? null) === $read['reporting_basis']
            && ($result['test_method'] ?? null) === $read['test_method'];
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

    /**
     * Deletes a deleted report's files that no other report or crop edit draft lists. Failures are
     * logged with ids only.
     *
     * @param  list<array{id: string, storage_key: string}>  $files
     */
    private function deleteUnusedFiles(int $testId, array $files): void
    {
        $disk = Storage::disk(config('soil_test.files.disk'));
        foreach ($files as $file) {
            $context = ['soil_test_id' => $testId, 'file_id' => $file['id']];
            try {
                if (SoilTest::referencesFile($file['storage_key'])
                    || FarmCropEditDraft::query()->where('draft_data->soil_test->report_file', $file['storage_key'])->exists()) {
                    continue;
                }
                if (! $disk->delete($file['storage_key'])) {
                    Log::warning('Soil test report file cleanup failed.', $context);
                }
            } catch (Throwable $exception) {
                Log::warning('Soil test report file cleanup failed.', [...$context, 'exception_type' => $exception::class]);
            }
        }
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
