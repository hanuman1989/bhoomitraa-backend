<?php

namespace App\Jobs\SoilTest;

use App\Services\SoilTest\Extraction\Data\ExtractionFile;
use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;
use App\Services\SoilTest\Extraction\Exceptions\ProviderTransientException;
use App\Services\SoilTest\Extraction\ExtractionFilePreparer;
use App\Services\SoilTest\Extraction\ExtractionNormalizer;
use App\Services\SoilTest\Extraction\ExtractionProviderManager;
use App\Services\SoilTest\Extraction\ExtractionSchema;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads one attempt of a Soil Test report: claim → prepare the files → ask the pinned provider →
 * normalize → store the candidates (or the failure). It never writes results; the farmer does that
 * with Verify & Save. A temporary error waits and tries again; a permanent one fails the reading.
 */
final class ExtractSoilTestReportJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Above the provider request timeout (90 s) plus preparing the files. Keep the queue's `retry_after` above it. */
    public int $timeout = 120;

    public bool $failOnTimeout = true;

    /** A queued or waiting job blocks a second dispatch of the same attempt (see recover()). */
    public int $uniqueFor = 600;

    public function __construct(public int $soilTestId, public string $attemptId)
    {
        $this->onQueue(config('soil_test_extraction.queue'));
    }

    public function uniqueId(): string
    {
        return $this->attemptId;
    }

    public function tries(): int
    {
        return (int) config('soil_test_extraction.limits.max_attempts');
    }

    public function handle(SoilTestExtractionService $extractions, ExtractionFilePreparer $preparer,
        ExtractionProviderManager $providers, ExtractionNormalizer $normalizer): void
    {
        $test = $extractions->claim($this->soilTestId, $this->attemptId);
        if ($test === null) {
            return;
        }

        try {
            $key = (string) $test->extraction_result['provider'];
            $provider = $providers->provider($key);
            $files = $preparer->prepare($test);
            // A provider that reads one file per call is asked once per file; the normalizer merges the answers.
            $batches = $providers->readsManyFiles($key) ? [$files] : array_map(fn (ExtractionFile $file): array => [$file], $files);
            $reads = array_map(fn (array $batch): array => [
                'files' => $batch,
                'output' => $provider->extract(new ExtractionInput($this->attemptId, (string) $test->extraction_result['model'],
                    $batch, ExtractionSchema::jsonSchema(), ExtractionSchema::instructions())),
            ], $batches);
            $extractions->store($test->id, $this->attemptId, $normalizer->normalize($reads));
        } catch (ProviderTransientException $exception) {
            $delay = $extractions->backOff($test->id, $this->attemptId, $exception->errorCode);
            if ($delay !== null) {
                $this->release($delay);
            }
        } catch (ProviderPermanentException $exception) {
            $extractions->fail($test->id, $this->attemptId, $exception->errorCode);
        } catch (Throwable $exception) {
            report($exception);
            $extractions->fail($test->id, $this->attemptId, 'provider_unavailable');
        }
    }

    /** The worker stopped the job (timeout): the reading fails; the farmer can try again or enter the values. */
    public function failed(?Throwable $exception): void
    {
        app(SoilTestExtractionService::class)->fail($this->soilTestId, $this->attemptId, 'timeout');
    }
}
