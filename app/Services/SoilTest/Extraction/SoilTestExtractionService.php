<?php

namespace App\Services\SoilTest\Extraction;

use App\Exceptions\SmartActionConflictException;
use App\Jobs\SoilTest\ExtractSoilTestReportJob;
use App\Models\SoilTest;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The reading of a Soil Test report, from upload to the farmer's Verify & Save.
 *
 *   not_requested → pending → processing → review_required → completed
 *                              ↘ failed (retry → pending)
 *
 * - A reading only stores candidates. Results are written only by `confirm()`.
 * - Each reading (attempt) pins its provider and model. No HTTP call runs inside a transaction.
 * - Reading state never changes the report's `updated_at`: that is the revision manual edits send
 *   back, and a worker must not make them fail.
 * - The SoilTestService write methods call the `after*` hooks inside their transactions.
 */
final class SoilTestExtractionService
{
    public const NOT_REQUESTED = 'not_requested';

    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const REVIEW_REQUIRED = 'review_required';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    /** A reading still open: the dialog resumes it, and added pages read the report again. */
    public const OPEN = [self::PENDING, self::PROCESSING, self::REVIEW_REQUIRED, self::FAILED];

    /** Reasons that asking again cannot change: the files themselves cannot be read. */
    private const NOT_ELIGIBLE = ['no_files', 'too_many_pages', 'too_many_images', 'file_too_large', 'unsupported_file'];

    /** Seconds before the second and the third try after a temporary provider error. */
    private const BACKOFF = [30, 120];

    /** A pending reading not picked up within this time is dispatched again by `recover()`. */
    private const STUCK_AFTER_SECONDS = 120;

    public function __construct(private ExtractionFilePreparer $files, private ExtractionProviderManager $providers) {}

    /** A new report was saved: read it when reading is on and its files can be read. */
    public function afterUpload(SoilTest $test, int $userId): void
    {
        if ($test->fileRefs() === []) {
            $this->skip($test, 'manual_entry');

            return;
        }
        $this->begin($test, $userId, 'upload');
    }

    /**
     * Pages were added. While a reading is open the report is read again with every page, so a
     * report uploaded page by page is read as a whole. A finished or never-started reading is left
     * alone; the farmer can start one.
     */
    public function afterFilesAdded(SoilTest $test, int $userId): void
    {
        if (in_array($test->extraction_status, self::OPEN, true)) {
            $this->begin($test, $userId, 'files_added');
        }
    }

    /**
     * Results were entered by hand. An open reading ends, so reopening never brings back values
     * the farmer replaced; changed values lose the "checked by you" confirmation.
     */
    public function afterManualResults(SoilTest $test): void
    {
        if (in_array($test->extraction_status, self::OPEN, true)) {
            $this->skip($test, 'manual_entry');

            return;
        }
        $result = $test->extraction_result;
        if (($result['confirmation'] ?? null) !== null) {
            $result['previous_confirmations'] = self::previousConfirmations($result);
            $result['confirmation'] = null;
            $test->extraction_result = $result;
            $this->persist($test);
        }
    }

    /**
     * The farmer asked to read the report ("Read values from report") or to try again after a
     * failure. A reading in progress is left as it is; anything not allowed is a 422.
     */
    public function requestByFarmer(SoilTest $test, int $userId): void
    {
        if (in_array($test->extraction_status, [self::PENDING, self::PROCESSING, self::REVIEW_REQUIRED], true)) {
            return;
        }
        $failed = $test->extraction_status === self::FAILED;
        $reason = match (true) {
            ! config('soil_test_extraction.enabled') => 'disabled',
            $test->extraction_status === self::COMPLETED => 'already_completed',
            $failed && ! self::retriesLeft($test) => 'retry_limit',
            default => $this->files->ineligibility($test->fileRefs()),
        };
        if ($reason !== null) {
            throw ValidationException::withMessages(['extraction' => [self::reasonMessage($reason)]]);
        }
        $this->begin($test, $userId, $failed ? 'retry' : 'start');
    }

    /**
     * Verify & Save: writes the checked values as the report's results with where they came from,
     * marks the reading confirmed by the farmer and returns true. The same confirmation sent again
     * changes nothing and returns false. A stale attempt, revision or state is a 409.
     *
     * @param  array{attempt_id: string, report_revision: string, metadata?: array<string, ?string>, results: array<string, array<string, ?string>>}  $input
     */
    public function confirm(SoilTest $test, int $userId, array $input): bool
    {
        $result = $test->extraction_result ?? [];
        $accepted = hash('sha256', json_encode($input['results'], JSON_THROW_ON_ERROR));
        $confirmation = $result['confirmation'] ?? null;
        if ($test->extraction_status === self::COMPLETED && ($confirmation['attempt_id'] ?? null) === $input['attempt_id']
            && ($confirmation['accepted_fingerprint'] ?? null) === $accepted) {
            return false;
        }
        if ($test->extraction_status !== self::REVIEW_REQUIRED) {
            throw new SmartActionConflictException('wrong_state', __('soil_test_extraction.conflicts.wrong_state'));
        }
        if (($result['attempt_id'] ?? null) !== $input['attempt_id']) {
            throw new SmartActionConflictException('stale_attempt', __('soil_test_extraction.conflicts.stale_attempt'));
        }
        if (SoilTestService::version($test) !== $input['report_revision']) {
            throw new SmartActionConflictException('stale_revision', __('soil_test_extraction.conflicts.stale_revision'));
        }

        // Details are saved only when sent; blank ones keep what the report has.
        $test->forceFill(array_filter(Arr::only($input['metadata'] ?? [], ['test_date', 'sample_collected_at', 'laboratory_name', 'report_number']),
            fn (?string $value): bool => $value !== null && trim($value) !== ''));

        $candidates = collect($result['candidates'] ?? [])->keyBy('parameter_code');
        $source = $this->providers->source((string) ($result['provider'] ?? ''));
        $confirmedAt = now();
        foreach ($input['results'] as $code => $value) {
            $candidate = $candidates->get($code);
            SoilTestService::writeResult($test, $code, $value, [
                'entry_source' => match (true) {
                    $candidate === null => 'manual',
                    self::sameAsRead($code, $value, $candidate) => "{$source}_extracted",
                    default => "{$source}_corrected",
                },
                'source_reference' => $candidate === null ? null : ['attempt_id' => $result['attempt_id'], 'file_id' => $candidate['source']['file_id'],
                    'page' => $candidate['source']['page'], 'evidence' => $candidate['source']['text']],
                'confirmed_at' => $confirmedAt,
            ]);
        }

        $result['confirmation'] = ['kind' => 'farmer', 'user_id' => $userId, 'at' => $confirmedAt->toISOString(),
            'attempt_id' => $result['attempt_id'], 'accepted_codes' => array_keys($input['results']), 'accepted_fingerprint' => $accepted];
        $test->forceFill(['extraction_status' => self::COMPLETED, 'extraction_result' => $result])->save();

        return true;
    }

    /** The job takes a pending reading: `processing` with a lease. Null when this attempt is not pending. */
    public function claim(int $testId, string $attemptId): ?SoilTest
    {
        return DB::transaction(function () use ($testId, $attemptId): ?SoilTest {
            $test = SoilTest::query()->lockForUpdate()->find($testId);
            if (! self::isAttempt($test, $attemptId, [self::PENDING])) {
                return null;
            }
            $result = $test->extraction_result;
            $result['lease_expires_at'] = now()->addSeconds((int) config('soil_test_extraction.limits.lease_seconds'))->toISOString();
            $test->forceFill(['extraction_status' => self::PROCESSING, 'extraction_result' => $result, 'extraction_attempts' => $test->extraction_attempts + 1]);
            $this->persist($test);

            return $test;
        });
    }

    /**
     * Stores a normalized reading (ExtractionNormalizer): the candidates for the farmer, or the
     * failure. An answer for an old attempt, changed files or changed results is dropped.
     *
     * @param  array<string, mixed>  $reading
     */
    public function store(int $testId, string $attemptId, array $reading): void
    {
        DB::transaction(function () use ($testId, $attemptId, $reading): void {
            $test = SoilTest::query()->lockForUpdate()->find($testId);
            $result = $test?->extraction_result ?? [];
            $current = self::isAttempt($test, $attemptId, [self::PROCESSING])
                && ($result['file_fingerprint'] ?? null) === ExtractionFilePreparer::fingerprint($test->fileRefs())
                && ($result['base_results_revision'] ?? null) === SoilTestService::version($test);
            if (! $current) {
                Log::info('Soil test extraction discarded.', ['attempt_id' => $attemptId]);

                return;
            }

            $result = [...$result, 'lease_expires_at' => null, 'usage' => $reading['usage'],
                ...Arr::only($reading, ['document', 'metadata', 'candidates', 'not_reported', 'warnings'])];
            $test->forceFill([
                'extraction_status' => $reading['status'] === self::FAILED ? self::FAILED : self::REVIEW_REQUIRED,
                'extraction_result' => $result,
                'extraction_model' => Str::limit($reading['model'], 100, ''),
                'extraction_error' => $reading['error'],
                'extracted_at' => now(),
            ]);
            $this->persist($test);
            $this->log($test, $reading['usage']);
        });
    }

    /**
     * A temporary provider error: the reading waits for another try and the seconds to wait are
     * returned. With no tries left it fails and null is returned.
     */
    public function backOff(int $testId, string $attemptId, string $code): ?int
    {
        return DB::transaction(function () use ($testId, $attemptId, $code): ?int {
            $test = SoilTest::query()->lockForUpdate()->find($testId);
            if (! self::isAttempt($test, $attemptId, [self::PROCESSING])) {
                return null;
            }
            if ($test->extraction_attempts >= (int) config('soil_test_extraction.limits.max_attempts')) {
                $this->markFailed($test, $code);

                return null;
            }
            $result = [...$test->extraction_result, 'lease_expires_at' => null, 'queued_at' => now()->toISOString()];
            $test->forceFill(['extraction_status' => self::PENDING, 'extraction_result' => $result]);
            $this->persist($test);

            return self::BACKOFF[$test->extraction_attempts - 1] ?? self::BACKOFF[array_key_last(self::BACKOFF)];
        });
    }

    /** A permanent error: the reading fails with a safe code. The report itself stays saved. */
    public function fail(int $testId, string $attemptId, string $code): void
    {
        DB::transaction(function () use ($testId, $attemptId, $code): void {
            $test = SoilTest::query()->lockForUpdate()->find($testId);
            if (self::isAttempt($test, $attemptId, [self::PENDING, self::PROCESSING])) {
                $this->markFailed($test, $code);
            }
        });
    }

    /**
     * Run every 5 minutes by the scheduler: dispatches readings left pending too long (a lost or
     * failed dispatch), and returns readings whose worker stopped (expired lease) for another try,
     * or fails them when no tries are left. Returns how many readings it touched.
     */
    public function recover(): int
    {
        $touched = 0;
        SoilTest::query()->whereIn('extraction_status', [self::PENDING, self::PROCESSING])->lazyById()
            ->each(function (SoilTest $test) use (&$touched): void {
                $result = $test->extraction_result ?? [];
                $attemptId = (string) ($result['attempt_id'] ?? '');
                if ($test->extraction_status === self::PENDING && self::isBefore($result['queued_at'] ?? null, now()->subSeconds(self::STUCK_AFTER_SECONDS))) {
                    $this->dispatch($test->id, $attemptId);
                    $touched++;
                }
                if ($test->extraction_status === self::PROCESSING && self::isBefore($result['lease_expires_at'] ?? null, now())) {
                    if ($this->backOff($test->id, $attemptId, 'timeout') !== null) {
                        $this->dispatch($test->id, $attemptId);
                    }
                    $touched++;
                }
            });

        return $touched;
    }

    /**
     * The report this crop's dialog resumes when it opens: the newest report saved on the crop,
     * while its reading is still open. Opening never starts a reading.
     */
    public static function resumableReportId(SoilAssessmentContext $context): ?int
    {
        if ($context->cycle === null) {
            return null;
        }
        $newest = SoilTest::query()->where('farm_crop_cycle_id', $context->cycle->id)
            ->latest('created_at')->latest('id')->first(['id', 'extraction_status']);

        return in_array($newest?->extraction_status, self::OPEN, true) ? $newest->id : null;
    }

    /**
     * The reading summary on a report (dialog payload, history, report detail, write responses).
     *
     * @return array{status: string, status_label: string, attempt_id: ?string, reason: ?string, reason_label: ?string, can_start: bool}
     */
    public static function summary(SoilTest $test, bool $writable): array
    {
        $status = $test->extraction_status ?? self::NOT_REQUESTED;
        $reason = $status === self::NOT_REQUESTED ? $test->extraction_error : null;

        return [
            'status' => $status,
            'status_label' => __("soil_test_extraction.statuses.$status"),
            'attempt_id' => $test->extraction_result['attempt_id'] ?? null,
            'reason' => $reason,
            'reason_label' => $reason === null ? null : self::reasonMessage($reason),
            'can_start' => $writable && config('soil_test_extraction.enabled') && $test->fileRefs() !== []
                && $status === self::NOT_REQUESTED && ! in_array($reason, self::NOT_ELIGIBLE, true),
        ];
    }

    /** Try again after a failure: reading is on, the crop is active and retries are left. */
    public static function canRetry(SoilTest $test, bool $writable): bool
    {
        return $writable && config('soil_test_extraction.enabled') && $test->extraction_status === self::FAILED && self::retriesLeft($test);
    }

    /** "Checked by you" while the farmer's confirmation stands, else null. */
    public static function confirmationLabel(SoilTest $test): ?string
    {
        return ($test->extraction_result['confirmation'] ?? null) === null ? null : __('soil_test_extraction.confirmation_label');
    }

    /** The farmer's message for a reason or error code; unknown provider codes get a general message. */
    public static function reasonMessage(string $code): string
    {
        $max = match ($code) {
            'too_many_pages' => config('soil_test_extraction.limits.max_pages'),
            'too_many_images' => config('soil_test_extraction.limits.max_images'),
            'file_too_large' => config('soil_test_extraction.limits.max_file_size_mb'),
            default => null,
        };

        return Lang::has("soil_test_extraction.reasons.$code")
            ? __("soil_test_extraction.reasons.$code", ['max' => $max])
            : __('soil_test_extraction.could_not_read');
    }

    /**
     * Starts a new reading: pins the provider and model, keeps earlier confirmations, and queues the
     * job once the transaction commits. Reading off or files that cannot be read leave the report
     * `not_requested` with the reason.
     */
    private function begin(SoilTest $test, int $userId, string $trigger): void
    {
        $reason = config('soil_test_extraction.enabled') ? $this->files->ineligibility($test->fileRefs()) : 'disabled';
        if ($reason !== null) {
            $this->skip($test, $reason);

            return;
        }

        $previous = $test->extraction_result ?? [];
        $provider = $this->providers->activeKey();
        $attemptId = (string) Str::uuid();
        $test->forceFill([
            'extraction_status' => self::PENDING,
            'extraction_result' => [
                'schema_version' => 1,
                'attempt_id' => $attemptId,
                'provider' => $provider,
                'model' => $this->providers->model($provider),
                'requested' => ['trigger' => $trigger, 'by' => $userId, 'at' => now()->toISOString(),
                    'notice_policy' => config('soil_test_extraction.notice_policy_version')],
                'manual_retries' => ($previous['manual_retries'] ?? 0) + ($trigger === 'retry' ? 1 : 0),
                'file_fingerprint' => ExtractionFilePreparer::fingerprint($test->fileRefs()),
                'base_results_revision' => SoilTestService::version($test),
                'queued_at' => now()->toISOString(),
                'lease_expires_at' => null,
                'document' => null,
                'metadata' => [],
                'candidates' => [],
                'not_reported' => [],
                'warnings' => [],
                'usage' => null,
                'confirmation' => null,
                'previous_confirmations' => self::previousConfirmations($previous),
            ],
            'extraction_model' => null,
            'extraction_error' => null,
            'extracted_at' => null,
            'extraction_attempts' => 0,
        ]);
        $this->persist($test);
        DB::afterCommit(fn () => $this->dispatch($test->id, $attemptId));
    }

    /** No reading: `not_requested` with the reason. Earlier attempt data stays for provenance. */
    private function skip(SoilTest $test, string $reason): void
    {
        $test->forceFill(['extraction_status' => self::NOT_REQUESTED, 'extraction_error' => $reason]);
        $this->persist($test);
    }

    private function markFailed(SoilTest $test, string $code): void
    {
        $test->forceFill(['extraction_status' => self::FAILED, 'extraction_error' => Str::limit($code, 100, ''),
            'extraction_result' => [...$test->extraction_result, 'lease_expires_at' => null]]);
        $this->persist($test);
        $this->log($test, null);
    }

    /** Saves reading state without touching `updated_at`, the report's revision for manual edits. */
    private function persist(SoilTest $test): void
    {
        SoilTest::withoutTimestamps(fn () => $test->save());
    }

    /** A failed dispatch leaves the reading pending; `recover()` dispatches it again. */
    private function dispatch(int $testId, string $attemptId): void
    {
        try {
            ExtractSoilTestReportJob::dispatch($testId, $attemptId);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Ids, provider, status, time, pages and error code only: never report text, evidence or names.
     *
     * @param  array<string, mixed>|null  $usage
     */
    private function log(SoilTest $test, ?array $usage): void
    {
        Log::info('Soil test extraction finished.', [
            'attempt_id' => $test->extraction_result['attempt_id'] ?? null,
            'provider' => $test->extraction_result['provider'] ?? null,
            'model' => $test->extraction_model,
            'status' => $test->extraction_status,
            'duration_ms' => $usage['duration_ms'] ?? null,
            'pages' => $usage['pages'] ?? null,
            'error' => $test->extraction_error,
        ]);
    }

    /** @param  list<string>  $statuses */
    private static function isAttempt(?SoilTest $test, string $attemptId, array $statuses): bool
    {
        return $test !== null && in_array($test->extraction_status, $statuses, true)
            && ($test->extraction_result['attempt_id'] ?? null) === $attemptId;
    }

    private static function retriesLeft(SoilTest $test): bool
    {
        return ($test->extraction_result['manual_retries'] ?? 0) < (int) config('soil_test_extraction.limits.max_manual_retries');
    }

    /**
     * Whether the farmer kept the value as it was read: the same text, unit and basis.
     *
     * @param  array<string, ?string>  $value
     * @param  array<string, mixed>  $candidate
     */
    private static function sameAsRead(string $code, array $value, array $candidate): bool
    {
        $unit = SoilTestParameters::isUnitless($code) ? 'unitless' : ($value['unit_code'] ?? null);

        return SoilTestParameters::clean((string) ($value['reported_value'] ?? '')) === $candidate['reported_value']
            && $unit === $candidate['unit_code'] && ($value['reporting_basis'] ?? null) === $candidate['reporting_basis'];
    }

    /**
     * Earlier confirmations, the current one last, at most five: provenance is never erased.
     *
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    private static function previousConfirmations(array $result): array
    {
        return array_slice(array_values(array_filter([...($result['previous_confirmations'] ?? []), $result['confirmation'] ?? null])), -5);
    }

    private static function isBefore(?string $time, Carbon $limit): bool
    {
        return $time !== null && Carbon::parse($time)->lessThan($limit);
    }
}
