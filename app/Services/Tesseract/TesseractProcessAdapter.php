<?php

namespace App\Services\Tesseract;

use LogicException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class TesseractProcessAdapter
{
    public function read(string $imagePath, ?int $maximumTimeoutSeconds = null): string
    {
        if (! is_file($imagePath)) {
            throw new RuntimeException('image_missing');
        }

        $configuredBinary = trim((string) config('laravel-ocr.drivers.tesseract.binary'));
        $language = trim((string) config('laravel-ocr.drivers.tesseract.language', 'eng'));
        $configuredTimeout = (int) config('laravel-ocr.drivers.tesseract.timeout', 60);
        if ($configuredBinary === ''
            || preg_match('/^[A-Za-z0-9_+-]+$/', $language) !== 1
            || $configuredTimeout < 1
            || $maximumTimeoutSeconds !== null && $maximumTimeoutSeconds < 1) {
            throw new RuntimeException('tesseract_unavailable');
        }

        $isConfiguredPath = str_contains($configuredBinary, DIRECTORY_SEPARATOR)
            || str_contains($configuredBinary, '/')
            || str_contains($configuredBinary, '\\');
        $executable = $isConfiguredPath && is_file($configuredBinary)
            ? $configuredBinary
            : (new ExecutableFinder)->find($configuredBinary);
        if ($executable === null) {
            throw new RuntimeException('tesseract_unavailable');
        }

        $timeout = $maximumTimeoutSeconds === null
            ? $configuredTimeout
            : min($configuredTimeout, $maximumTimeoutSeconds);
        $process = new Process([
            $executable,
            $imagePath,
            'stdout',
            '-l',
            $language,
            '--psm',
            '6',
        ]);
        $process->setTimeout((float) $timeout);

        try {
            $exitCode = $process->run(null, ['OMP_THREAD_LIMIT' => '1']);
        } catch (ProcessTimedOutException $exception) {
            throw new RuntimeException('timeout', 0, $exception);
        } catch (ProcessStartFailedException|LogicException $exception) {
            throw new RuntimeException('tesseract_unavailable', 0, $exception);
        } catch (ProcessSignaledException $exception) {
            throw new RuntimeException('tesseract_failed', 0, $exception);
        }

        if ($exitCode !== 0) {
            throw new RuntimeException('tesseract_failed');
        }

        return trim($process->getOutput());
    }
}
