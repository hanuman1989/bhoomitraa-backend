<?php

namespace App\Services\SoilTest\Extraction;

use App\Exceptions\SmartActionConflictException;
use App\Jobs\ExtractSoilTestReportJob;
use App\Models\FarmCropActivity;
use App\Models\SoilTest;
use App\Models\SoilTestResult;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class SoilTestExtractionService
{
    public const NOT_REQUESTED = 'not_requested';

    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const REVIEW_REQUIRED = 'review_required';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    private const QUEUE_STUCK_AFTER_SECONDS = 300;

    private const MAX_AUTOMATIC_RECOVERIES = 1;

    public function __construct(private SoilTestService $soilTests) {}

    public function startAfterUpload(int $userId, string $activityId, string $soilTestId): SoilTest
    {
        [, $context] = $this->soilTests->context($userId, $activityId);
        $filesChanged = $this->resetForChangedFiles($userId, $activityId, $soilTestId);
        $test = $this->soilTests->find($context, $soilTestId);
        $status = $test->extraction_status ?? self::NOT_REQUESTED;

        if ($status !== self::NOT_REQUESTED) {
            return $test;
        }

        if (self::notRequestedReason($test, ignoreConfirmedResults: $filesChanged) !== null) {
            return $test;
        }

        try {
            return $this->request($userId, $activityId, $soilTestId, allowConfirmedResults: $filesChanged);
        } catch (ValidationException $exception) {
            if (array_key_exists('extraction', $exception->errors())) {
                return $this->soilTests->find($context, $soilTestId);
            }

            throw $exception;
        }
    }

    public function request(int $userId, string $activityId, string $soilTestId, bool $allowConfirmedResults = false): SoilTest
    {
        $dispatchAttemptId = null;
        $testId = DB::transaction(function () use ($userId, $activityId, $soilTestId, $allowConfirmedResults, &$dispatchAttemptId): int {
            [, $context] = $this->soilTests->context($userId, $activityId, lock: true);
            if (! $context->canWrite()) {
                throw new SmartActionConflictException('read_only', __('soil_test.conflicts.read_only'));
            }
            if (! config('soil_test_extraction.enabled')) {
                throw ValidationException::withMessages(['extraction' => [__('soil_test_extraction.reasons.disabled')]]);
            }
            $test = $this->soilTests->find($context, $soilTestId);
            $locked = SoilTest::query()->where('farm_id', $context->farm->id)->lockForUpdate()->findOrFail($test->id);
            $status = $locked->extraction_status ?? self::NOT_REQUESTED;
            $result = $locked->extraction_result ?? [];
            if ($status === self::REVIEW_REQUIRED) {
                return (int) $locked->id;
            }
            if ($status === self::PENDING) {
                $queuedAt = $result['queued_at'] ?? null;
                if (is_string($queuedAt) && Carbon::parse($queuedAt)->greaterThan(now()->subMinutes(5))) {
                    return (int) $locked->id;
                }
                $attemptId = $result['attempt_id'] ?? null;
                if (! is_string($attemptId) || $attemptId === '') {
                    $this->markFailed($locked, 'queue_unavailable');

                    return (int) $locked->id;
                }
                $result['queued_at'] = now()->toISOString();
                $locked->forceFill(['extraction_result' => $result])->save();
                $dispatchAttemptId = $attemptId;

                return (int) $locked->id;
            }
            if ($status === self::PROCESSING) {
                $leaseExpiresAt = $result['lease_expires_at'] ?? null;
                if (is_string($leaseExpiresAt) && Carbon::parse($leaseExpiresAt)->isFuture()) {
                    return (int) $locked->id;
                }
                $this->markFailed($locked, 'timeout');
                $status = self::FAILED;
                $result = $locked->extraction_result ?? [];
            }
            if ($status === self::COMPLETED) {
                throw ValidationException::withMessages(['extraction' => [__('soil_test_extraction.reasons.already_completed')]]);
            }
            if ($status === self::NOT_REQUESTED && self::hasConfirmedResults($locked) && ! $allowConfirmedResults) {
                throw ValidationException::withMessages(['extraction' => [self::reasonMessage('already_confirmed')]]);
            }
            $manualRetries = (int) ($result['manual_retries'] ?? 0);
            if ($status === self::FAILED && $manualRetries >= (int) config('soil_test_extraction.max_manual_retries')) {
                throw ValidationException::withMessages(['extraction' => [__('soil_test_extraction.reasons.retry_limit')]]);
            }
            $this->assertFilesEligible($locked);

            $attemptId = (string) Str::uuid();
            $result = [
                'attempt_id' => $attemptId,
                'file_fingerprint' => self::fileFingerprint($locked),
                'base_results_revision' => self::resultsRevision($locked),
                'queued_at' => now()->toISOString(),
                'lease_expires_at' => null,
                'automatic_recoveries' => 0,
                'manual_retries' => $status === self::FAILED ? $manualRetries + 1 : $manualRetries,
            ];
            $locked->forceFill([
                'extraction_status' => self::PENDING,
                'extraction_result' => $result,
                'extraction_model' => 'tesseract-local',
                'extraction_error' => null,
                'extracted_at' => null,
            ])->save();

            $dispatchAttemptId = $attemptId;

            return (int) $locked->id;
        });

        if ($dispatchAttemptId !== null) {
            $this->dispatchAfterCommit($testId, $dispatchAttemptId);
        }

        return SoilTest::query()->findOrFail($testId);
    }

    public function recover(): int
    {
        $recovered = 0;
        SoilTest::query()
            ->whereIn('extraction_status', [self::PENDING, self::PROCESSING])
            ->orderBy('id')
            ->lazyById(100)
            ->each(function (SoilTest $test) use (&$recovered): void {
                if ($this->recoverAttempt((int) $test->id)) {
                    $recovered++;
                }
            });

        return $recovered;
    }

    private function recoverAttempt(int $soilTestId): bool
    {
        $attemptId = null;
        $recovered = DB::transaction(function () use ($soilTestId, &$attemptId): bool {
            $test = SoilTest::query()->lockForUpdate()->find($soilTestId);
            if ($test === null) {
                return false;
            }

            $result = $test->extraction_result ?? [];
            $status = $test->extraction_status;
            $attempt = $result['attempt_id'] ?? null;
            if (! is_string($attempt) || $attempt === '') {
                if (in_array($status, [self::PENDING, self::PROCESSING], true)) {
                    $this->markFailed($test, 'queue_unavailable');

                    return true;
                }

                return false;
            }

            if ($status === self::PROCESSING) {
                $leaseExpiresAt = $result['lease_expires_at'] ?? null;
                if (is_string($leaseExpiresAt) && Carbon::parse($leaseExpiresAt)->isFuture()) {
                    return false;
                }

                $this->markFailed($test, 'timeout');

                return true;
            }

            if ($status !== self::PENDING) {
                return false;
            }

            $queuedAt = $result['queued_at'] ?? null;
            if (is_string($queuedAt) && Carbon::parse($queuedAt)->greaterThan(now()->subSeconds(self::QUEUE_STUCK_AFTER_SECONDS))) {
                return false;
            }

            if ((int) ($result['automatic_recoveries'] ?? 0) >= self::MAX_AUTOMATIC_RECOVERIES) {
                $this->markFailed($test, 'queue_unavailable');

                return true;
            }

            $result['automatic_recoveries'] = (int) ($result['automatic_recoveries'] ?? 0) + 1;
            $result['queued_at'] = now()->toISOString();
            $test->forceFill(['extraction_result' => $result])->save();
            $attemptId = $attempt;

            return true;
        });

        if ($recovered && $attemptId !== null) {
            $this->dispatchAfterCommit($soilTestId, $attemptId);
        }

        return $recovered;
    }

    private function dispatchAfterCommit(int $soilTestId, string $attemptId): void
    {
        try {
            if (config('queue.default') === 'sync') {
                throw new RuntimeException('Synchronous queue driver is not supported for soil test extraction.');
            }

            ExtractSoilTestReportJob::dispatch($soilTestId, $attemptId);
        } catch (Throwable $exception) {
            Log::error('Soil test extraction could not be queued.', [
                'soil_test_id' => $soilTestId,
                'attempt_id' => $attemptId,
                'exception' => $exception::class,
                'error_code' => 'queue_unavailable',
            ]);

            DB::transaction(function () use ($soilTestId, $attemptId): void {
                $test = SoilTest::query()->lockForUpdate()->find($soilTestId);
                if ($this->isAttempt($test, $attemptId, [self::PENDING])) {
                    $this->markFailed($test, 'queue_unavailable');
                }
            });
        }
    }

    private function resetForChangedFiles(int $userId, string $activityId, string $soilTestId): bool
    {
        return DB::transaction(function () use ($userId, $activityId, $soilTestId): bool {
            [, $context] = $this->soilTests->context($userId, $activityId, lock: true);
            $test = $this->soilTests->find($context, $soilTestId);
            $locked = SoilTest::query()->where('farm_id', $context->farm->id)->lockForUpdate()->findOrFail($test->id);
            $result = $locked->extraction_result ?? [];
            $previousFingerprint = $result['file_fingerprint'] ?? null;
            if (! is_string($previousFingerprint) || $previousFingerprint === self::fileFingerprint($locked)) {
                return false;
            }

            $locked->forceFill([
                'extraction_status' => self::NOT_REQUESTED,
                'extraction_result' => null,
                'extraction_model' => null,
                'extraction_error' => null,
                'extracted_at' => null,
            ])->save();

            return true;
        });
    }

    public function claim(int $soilTestId, string $attemptId): ?SoilTest
    {
        return DB::transaction(function () use ($soilTestId, $attemptId): ?SoilTest {
            $test = SoilTest::query()->lockForUpdate()->find($soilTestId);
            if (! $this->isAttempt($test, $attemptId, [self::PENDING])) {
                return null;
            }
            $result = $test->extraction_result ?? [];
            $result['lease_expires_at'] = now()->addSeconds((int) config('soil_test_extraction.limits.job_timeout') + 10)->toISOString();
            $test->forceFill([
                'extraction_status' => self::PROCESSING,
                'extraction_result' => $result,
                'extraction_attempts' => (int) $test->extraction_attempts + 1,
            ])->save();

            return $test;
        });
    }

    /** @param array<string, mixed> $reading */
    public function store(int $soilTestId, string $attemptId, array $reading): void
    {
        DB::transaction(function () use ($soilTestId, $attemptId, $reading): void {
            $test = SoilTest::query()->lockForUpdate()->find($soilTestId);
            if (! $this->isAttempt($test, $attemptId, [self::PROCESSING])) {
                return;
            }

            $result = $test->extraction_result ?? [];
            if (($result['file_fingerprint'] ?? null) !== self::fileFingerprint($test)
                || ($result['base_results_revision'] ?? null) !== self::resultsRevision($test)) {
                $this->markFailed($test, 'stale_report');

                return;
            }

            $result = [
                ...$result,
                'lease_expires_at' => null,
                'text' => mb_substr((string) ($reading['text'] ?? ''), 0, (int) config('soil_test_extraction.limits.max_text_chars')),
                'metadata' => (array) ($reading['metadata'] ?? []),
                'candidates' => (array) ($reading['candidates'] ?? []),
                'not_reported' => (array) ($reading['not_reported'] ?? []),
                'warnings' => (array) ($reading['warnings'] ?? []),
            ];
            $failed = ($reading['status'] ?? null) !== self::REVIEW_REQUIRED;
            $error = $failed ? $this->safeError((string) ($reading['error'] ?? 'provider_unavailable')) : null;
            if ($failed) {
                $result['error'] = $error;
            }
            $test->forceFill([
                'extraction_status' => $failed ? self::FAILED : self::REVIEW_REQUIRED,
                'extraction_result' => $result,
                'extraction_model' => 'tesseract-local',
                'extraction_error' => $error,
                'extracted_at' => now(),
            ])->save();
        });
    }

    public function fail(int $soilTestId, string $attemptId, string $code): void
    {
        DB::transaction(function () use ($soilTestId, $attemptId, $code): void {
            $test = SoilTest::query()->lockForUpdate()->find($soilTestId);
            if ($this->isAttempt($test, $attemptId, [self::PENDING, self::PROCESSING])) {
                $this->markFailed($test, $this->safeError($code));
            }
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: FarmCropActivity, 1: SoilAssessmentContext, 2: SoilTest}
     */
    public function confirm(int $userId, string $activityId, string $soilTestId, array $input): array
    {
        return DB::transaction(function () use ($userId, $activityId, $soilTestId, $input): array {
            [$activity, $context] = $this->soilTests->context($userId, $activityId, lock: true);
            $this->soilTests->find($context, $soilTestId);
            if (! $context->canWrite()) {
                throw new SmartActionConflictException('read_only', __('soil_test.conflicts.read_only'));
            }
            $test = SoilTest::query()->where('farm_id', $context->farm->id)->lockForUpdate()->findOrFail($soilTestId);
            $result = $test->extraction_result ?? [];
            $fingerprint = hash('sha256', json_encode($input['results'], JSON_THROW_ON_ERROR));
            $confirmation = $result['confirmation'] ?? null;
            if ($test->extraction_status === self::COMPLETED && ($confirmation['attempt_id'] ?? null) === $input['attempt_id']
                && ($confirmation['accepted_fingerprint'] ?? null) === $fingerprint) {
                return [$activity, $context, $test];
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
            if (SoilTestService::origin($context, $test) !== 'current_crop' && ! ($input['confirm_shared_correction'] ?? false)) {
                throw ValidationException::withMessages(['confirm_shared_correction' => [__('soil_test.validation.shared_confirmation')]]);
            }

            $metadata = array_filter(
                Arr::only($input['metadata'] ?? [], ['test_date', 'sample_collected_at', 'laboratory_name', 'report_number']),
                fn (?string $value): bool => $value !== null && trim($value) !== '',
            );
            $test->forceFill($metadata);
            $candidates = collect($result['candidates'] ?? [])->keyBy('parameter_code');
            $confirmedAt = now();
            foreach ($input['results'] as $code => $value) {
                $candidate = $candidates->get($code);
                SoilTestService::writeResult($test, $code, $value, [
                    'entry_source' => $candidate === null ? 'manual' : (self::sameAsRead($code, $value, $candidate) ? 'tesseract_extracted' : 'tesseract_corrected'),
                    'source_reference' => $candidate === null ? null : [
                        'attempt_id' => $result['attempt_id'],
                        'file_id' => $candidate['source']['file_id'] ?? null,
                        'page' => $candidate['source']['page'] ?? null,
                        'evidence' => $candidate['source']['text'] ?? null,
                    ],
                    'confirmed_at' => $confirmedAt,
                ]);
            }

            $result['confirmation'] = [
                'attempt_id' => $result['attempt_id'],
                'accepted_fingerprint' => $fingerprint,
                'confirmed_at' => $confirmedAt->toISOString(),
            ];
            $test->forceFill([
                'extraction_status' => self::COMPLETED,
                'extraction_result' => $result,
                'extraction_error' => null,
                'verification_status' => 'verified',
            ])->save();

            return [$activity, $context, $test->fresh(['results', 'farmCropCycle.crop.translations'])];
        });
    }

    public static function fileFingerprint(SoilTest $test): string
    {
        return hash('sha256', json_encode(array_map(
            fn (array $file): array => Arr::only($file, ['id', 'storage_key', 'size', 'mime_type']),
            $test->fileRefs(),
        ), JSON_THROW_ON_ERROR));
    }

    public static function resultsRevision(SoilTest $test): string
    {
        $results = $test->results()->orderBy('parameter_code')->get([
            'parameter_code', 'reported_value', 'unit_code', 'reporting_basis', 'test_method',
        ])->toArray();

        return hash('sha256', json_encode($results, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public static function overview(SoilTest $test, bool $writable): array
    {
        $status = $test->extraction_status ?? self::NOT_REQUESTED;
        $result = $test->extraction_result ?? [];
        $reason = $status === self::NOT_REQUESTED ? self::notRequestedReason($test) : null;

        return [
            'status' => $status,
            'status_label' => __("soil_test_extraction.statuses.$status"),
            'attempt_id' => $result['attempt_id'] ?? null,
            'reason' => $reason,
            'reason_label' => $reason === null ? null : self::reasonMessage($reason),
            'can_start' => $writable && config('soil_test_extraction.enabled') && $status === self::NOT_REQUESTED && $reason === null,
            'can_retry' => $writable && config('soil_test_extraction.enabled') && $status === self::FAILED
                && (int) ($result['manual_retries'] ?? 0) < (int) config('soil_test_extraction.max_manual_retries'),
            'can_confirm' => $writable && $status === self::REVIEW_REQUIRED,
        ];
    }

    /** @return array<string, mixed> */
    public static function summary(SoilTest $test, bool $writable): array
    {
        $status = $test->extraction_status ?? self::NOT_REQUESTED;
        $result = $test->extraction_result ?? [];

        return [
            ...self::overview($test, $writable),
            'report_revision' => $status === self::REVIEW_REQUIRED ? SoilTestService::version($test) : null,
            'error' => $test->extraction_error,
            'error_label' => $test->extraction_error === null ? null : self::reasonMessage($test->extraction_error),
            'text' => $result['text'] ?? null,
            'metadata' => $result['metadata'] ?? null,
            'candidates' => $result['candidates'] ?? [],
            'not_reported' => $result['not_reported'] ?? [],
            'warnings' => $result['warnings'] ?? [],
            'model' => $test->extraction_model,
            'attempts' => (int) $test->extraction_attempts,
        ];
    }

    public static function reasonMessage(string $code): string
    {
        return __("soil_test_extraction.reasons.$code", [
            'max' => $code === 'too_many_pages' ? config('soil_test_extraction.limits.max_pages')
                : ($code === 'too_many_files' ? config('soil_test_extraction.limits.max_files') : config('soil_test_extraction.limits.max_file_size_mb')),
        ]);
    }

    public static function safeError(string $code): string
    {
        $allowed = [
            'no_files', 'file_missing', 'file_too_large', 'too_many_files', 'too_many_pages', 'unsupported_file',
            'pdf_conversion_unavailable', 'tesseract_unavailable', 'tesseract_failed', 'temporary_storage_unavailable',
            'not_a_soil_report', 'no_values_found', 'provider_unavailable', 'stale_report', 'timeout', 'queue_unavailable',
        ];

        return in_array($code, $allowed, true) ? $code : 'provider_unavailable';
    }

    private function assertFilesEligible(SoilTest $test): void
    {
        $reason = self::fileEligibilityReason($test);
        if ($reason !== null) {
            throw ValidationException::withMessages(['extraction' => [self::reasonMessage($reason)]]);
        }
    }

    private static function notRequestedReason(SoilTest $test, bool $ignoreConfirmedResults = false): ?string
    {
        if (! config('soil_test_extraction.enabled')) {
            return 'disabled';
        }

        $reason = self::fileEligibilityReason($test);
        if ($reason !== null) {
            return $reason;
        }

        if (! $ignoreConfirmedResults && self::hasConfirmedResults($test)) {
            return 'already_confirmed';
        }

        return null;
    }

    private static function fileEligibilityReason(SoilTest $test): ?string
    {
        $files = $test->fileRefs();
        if ($files === []) {
            return 'no_files';
        }
        if (count($files) > (int) config('soil_test_extraction.limits.max_files')) {
            return 'too_many_files';
        }
        $maxBytes = (int) config('soil_test_extraction.limits.max_file_size_mb') * 1024 * 1024;
        foreach ($files as $file) {
            if (! in_array($file['mime_type'] ?? null, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
                return 'unsupported_file';
            }
            if ((int) ($file['size'] ?? 0) > $maxBytes) {
                return 'file_too_large';
            }
        }
        if (collect($files)->contains(fn (array $file): bool => ($file['mime_type'] ?? null) === 'application/pdf') && count($files) > 1) {
            return 'unsupported_file';
        }

        return null;
    }

    private static function hasConfirmedResults(SoilTest $test): bool
    {
        if ($test->relationLoaded('results')) {
            return $test->results->contains(fn (SoilTestResult $result): bool => $result->confirmed_at !== null);
        }

        return $test->results()->whereNotNull('confirmed_at')->exists();
    }

    /** @param list<string> $statuses */
    private function isAttempt(?SoilTest $test, string $attemptId, array $statuses): bool
    {
        return $test !== null && in_array($test->extraction_status, $statuses, true)
            && ($test->extraction_result['attempt_id'] ?? null) === $attemptId;
    }

    private function markFailed(SoilTest $test, string $code): void
    {
        $result = $test->extraction_result ?? [];
        $result['lease_expires_at'] = null;
        $result['error'] = $code;
        $test->forceFill([
            'extraction_status' => self::FAILED,
            'extraction_result' => $result,
            'extraction_error' => $code,
            'extracted_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, ?string>  $value
     * @param  array<string, mixed>  $candidate
     */
    private static function sameAsRead(string $code, array $value, array $candidate): bool
    {
        $unit = SoilTestParameters::isUnitless($code) ? 'unitless' : ($value['unit_code'] ?? null);

        return SoilTestParameters::clean((string) ($value['reported_value'] ?? '')) === ($candidate['reported_value'] ?? null)
            && $unit === ($candidate['unit_code'] ?? null)
            && ($value['reporting_basis'] ?? null) === ($candidate['reporting_basis'] ?? null);
    }
}
