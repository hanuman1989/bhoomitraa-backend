<?php

namespace App\Jobs;

use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use App\Services\SoilTest\Extraction\SoilTestOcrReader;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExtractSoilTestReportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public int $soilTestId, public string $attemptId)
    {
        $this->timeout = (int) config('soil_test_extraction.limits.job_timeout', 80);
    }

    public function handle(SoilTestExtractionService $extractions, SoilTestOcrReader $reader): void
    {
        $test = $extractions->claim($this->soilTestId, $this->attemptId);
        if ($test === null) {
            return;
        }

        try {
            $reading = $reader->extract($test);
        } catch (Throwable $exception) {
            $code = SoilTestExtractionService::safeError($exception->getMessage());
            Log::error('Soil test OCR processing failed.', [
                'soil_test_id' => $this->soilTestId,
                'attempt_id' => $this->attemptId,
                'exception' => $exception::class,
                'error_code' => $code,
            ]);
            $extractions->fail($this->soilTestId, $this->attemptId, $code);

            return;
        }

        $extractions->store($this->soilTestId, $this->attemptId, $reading);
    }

    public function failed(?Throwable $exception): void
    {
        $code = SoilTestExtractionService::safeError($exception?->getMessage() ?? 'provider_unavailable');
        Log::error('Soil test OCR queue job failed.', [
            'soil_test_id' => $this->soilTestId,
            'attempt_id' => $this->attemptId,
            'exception' => $exception === null ? null : $exception::class,
            'error_code' => $code,
        ]);

        app(SoilTestExtractionService::class)->fail($this->soilTestId, $this->attemptId, $code);
    }
}
