<?php

namespace App\Services\SoilTest\Extraction;

use App\Models\SoilTest;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\Tesseract\TesseractProcessAdapter;
use DateTimeImmutable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Reads private Soil Test report files with local Tesseract and extracts only evidence-backed fields.
 * Candidate values are never written to soil_test_results here.
 */
class SoilTestOcrReader
{
    private const DIGITS = ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9'];

    /** @var array<string, list<string>> */
    private const LABELS = [
        'soil_ph' => ['soil\\s*pH', '(?<![\\pL])pH(?![\\pL])', 'मिट्टी\\s*का\\s*पीएच', 'पीएच'],
        'electrical_conductivity' => ['electrical\\s+conductivity', '(?<![\\pL])EC(?![\\pL])', 'विद्युत\\s*चालकता'],
        'organic_carbon' => ['organic\\s+carbon', '(?<![\\pL])OC(?![\\pL])', 'जैविक\\s*कार्बन'],
        'nitrogen' => ['available\\s+nitrogen', '(?<![\\pL])nitrogen(?![\\pL])', '(?<![\\pL])N(?![\\pL])', 'उपलब्ध\\s*नाइट्रोजन'],
        'phosphorus' => ['available\\s+phosphorus', 'phosphorus', '(?<![\\pL])P2?O5(?![\\pL])', '(?<![\\pL])P(?![\\pL])', 'उपलब्ध\\s*फास्फोरस', 'फास्फोरस'],
        'potassium' => ['available\\s+potassium', 'potassium', '(?<![\\pL])K2?O(?![\\pL])', '(?<![\\pL])K(?![\\pL])', 'उपलब्ध\\s*पोटैशियम', 'पोटैशियम'],
        'sulphur' => ['extractable\\s+sulphur', 'available\\s+sulphur', 'sulphur', 'sulfur', '(?<![\\pL])S(?![\\pL])', 'गंधक'],
        'zinc' => ['extractable\\s+zinc', '(?<![\\pL])zinc(?![\\pL])', '(?<![\\pL])Zn(?![\\pL])', 'जस्ता'],
        'iron' => ['extractable\\s+iron', '(?<![\\pL])iron(?![\\pL])', '(?<![\\pL])Fe(?![\\pL])', 'लोहा'],
        'copper' => ['extractable\\s+copper', '(?<![\\pL])copper(?![\\pL])', '(?<![\\pL])Cu(?![\\pL])', 'तांबा'],
        'manganese' => ['extractable\\s+manganese', '(?<![\\pL])manganese(?![\\pL])', '(?<![\\pL])Mn(?![\\pL])', 'मैंगनीज'],
        'boron' => ['extractable\\s+boron', '(?<![\\pL])boron(?![\\pL])', '(?<![\\pL])B(?![\\pL])', 'बोरॉन'],
    ];

    private const UNITS = [
        '/\bkg\s*\/\s*(?:ha|hectare)\b/i' => 'kg_ha',
        '/\bmg\s*\/\s*kg\b/i' => 'mg_kg',
        '/\bg\s*\/\s*kg\b/i' => 'g_kg',
        '/\bppm\b|पीपीएम/u' => 'ppm',
        '/%|percent|प्रतिशत/iu' => 'percent',
        '/\bdS\s*\/\s*m\b/i' => 'ds_m',
        '/\bmS\s*\/\s*cm\b|\bmmhos?\s*\/\s*cm\b/i' => 'ms_cm',
        '/\b(?:u|µ|μ)S\s*\/\s*cm\b/i' => 'us_cm',
    ];

    public function __construct(private TesseractProcessAdapter $tesseract) {}

    /**
     * @return array{status: string, error: ?string, model: string, text: string, pages: list<array{file_id: string, page: int, text: string}>, metadata: array<string, ?string>, candidates: list<array<string, mixed>>, not_reported: list<string>, warnings: list<string>}
     */
    public function extract(SoilTest $test): array
    {
        $files = $test->fileRefs();
        $limit = (int) config('soil_test_extraction.limits.max_files');
        if ($files === []) {
            return $this->failed('no_files');
        }
        if (count($files) > $limit) {
            return $this->failed('too_many_files');
        }

        $pages = [];
        foreach ($files as $file) {
            $pages = [...$pages, ...$this->readFile($file)];
        }

        $text = collect($pages)->pluck('text')->implode("\n");
        $text = mb_substr($text, 0, (int) config('soil_test_extraction.limits.max_text_chars'));
        $parsed = $this->parsePages($pages, $text);

        return [
            'status' => $parsed['error'] === null ? 'review_required' : 'failed',
            'error' => $parsed['error'],
            'model' => 'tesseract-local',
            'text' => $text,
            'pages' => $pages,
            'metadata' => $parsed['metadata'],
            'candidates' => $parsed['candidates'],
            'not_reported' => $parsed['not_reported'],
            'warnings' => $parsed['warnings'],
        ];
    }

    /**
     * Parse OCR text independently of Tesseract so extraction rules can be tested without invoking a binary.
     *
     * @param  list<array{file_id: string, page: int, text: string}>  $pages
     * @return array{error: ?string, metadata: array<string, ?string>, candidates: list<array<string, mixed>>, not_reported: list<string>, warnings: list<string>}
     */
    public function parsePages(array $pages, ?string $fullText = null): array
    {
        $text = $fullText ?? collect($pages)->pluck('text')->implode("\n");
        $found = [];
        $notReported = [];
        $warnings = [];

        foreach ($pages as $page) {
            foreach (preg_split('/\R/u', $page['text']) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                foreach (self::LABELS as $code => $labels) {
                    $match = $this->matchParameter($line, $labels);
                    if ($match === null) {
                        continue;
                    }

                    [$matchedText, $offset] = $match;
                    $tail = trim(substr($line, $offset + strlen($matchedText)));
                    $tail = ltrim($tail, " \t:=|-\xE2\x80\x93\xE2\x80\x94");
                    if ($this->isNotReported($tail)) {
                        $notReported[] = $code;

                        continue 2;
                    }

                    $candidate = $this->candidate($code, $line, $tail, $page);
                    if ($candidate !== null) {
                        $found[$code][] = $candidate;
                    }

                    continue 2;
                }
            }
        }

        $candidates = [];
        foreach (SoilTestParameters::codes() as $code) {
            if (! isset($found[$code])) {
                continue;
            }
            $group = $found[$code];
            $candidate = $group[0];
            $fingerprints = array_unique(array_map(
                fn (array $item): string => json_encode([$item['reported_value'], $item['unit_code'], $item['reporting_basis']]),
                $group,
            ));
            if (count($fingerprints) > 1) {
                $candidate['reading_status'] = 'ambiguous';
                $candidate['issues'][] = 'conflicting_values';
            }
            $candidates[] = $candidate;
        }

        $metadata = $this->metadata($text, $warnings);
        $identified = preg_match('/soil\s+test|soil\s+analysis|मिट्टी\s*(?:की)?\s*जांच/iu', $text) === 1
            || $candidates !== [];
        $error = match (true) {
            ! $identified => 'not_a_soil_report',
            $candidates === [] => 'no_values_found',
            default => null,
        };

        return [
            'error' => $error,
            'metadata' => $metadata,
            'candidates' => $candidates,
            'not_reported' => array_values(array_unique($notReported)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * @param  array{id: string, storage_key: string, mime_type: ?string, size: ?int, name: string}  $file
     * @return list<array{file_id: string, page: int, text: string}>
     */
    private function readFile(array $file): array
    {
        $disk = Storage::disk(config('soil_test.files.disk'));
        $path = $file['storage_key'] ?? null;
        if (! is_string($path) || ! $disk->exists($path)) {
            throw new RuntimeException('file_missing');
        }

        $bytes = $disk->get($path);
        $maxBytes = (int) config('soil_test_extraction.limits.max_file_size_mb') * 1024 * 1024;
        if (strlen($bytes) > $maxBytes) {
            throw new RuntimeException('file_too_large');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)
            || $mime !== ($file['mime_type'] ?? null)) {
            throw new RuntimeException('unsupported_file');
        }

        if ($mime === 'application/pdf') {
            return $this->readPdf($bytes, (string) ($file['id'] ?? ''));
        }

        $suffix = match ($mime) {
            'image/jpeg' => '.jpg',
            'image/png' => '.png',
            'image/webp' => '.webp',
        };
        $imagePath = $this->temporaryFile($bytes, $suffix);
        try {
            $text = $this->runTesseract($imagePath);
        } finally {
            if (is_file($imagePath)) {
                unlink($imagePath);
            }
        }

        return [['file_id' => (string) ($file['id'] ?? ''), 'page' => 1, 'text' => $text]];
    }

    /**
     * @return list<array{file_id: string, page: int, text: string}>
     */
    private function readPdf(string $bytes, string $fileId): array
    {
        try {
            $document = (new Parser)->parseContent($bytes);
            $pages = array_values($document->getPages());
        } catch (Throwable) {
            $pages = [];
        }

        if (count($pages) > (int) config('soil_test_extraction.limits.max_pages')) {
            throw new RuntimeException('too_many_pages');
        }
        if ($pages === []) {
            return $this->readScannedPdf($bytes, $fileId);
        }

        $output = [];
        foreach ($pages as $index => $page) {
            $text = trim($page->getText());
            if ($text === '') {
                $text = $this->readScannedPdfPage($bytes, $index);
            }
            $output[] = ['file_id' => $fileId, 'page' => $index + 1, 'text' => $text];
        }

        return $output;
    }

    /**
     * @return list<array{file_id: string, page: int, text: string}>
     */
    private function readScannedPdf(string $bytes, string $fileId): array
    {
        if (! class_exists(\Imagick::class)) {
            throw new RuntimeException('pdf_conversion_unavailable');
        }

        try {
            $image = new \Imagick;
            $image->pingImageBlob($bytes);
            $count = $image->getNumberImages();
            $image->clear();
            if ($count > (int) config('soil_test_extraction.limits.max_pages')) {
                throw new RuntimeException('too_many_pages');
            }
            if ($count < 1) {
                throw new RuntimeException('pdf_conversion_unavailable');
            }
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('pdf_conversion_unavailable');
        }

        $pages = [];
        for ($index = 0; $index < $count; $index++) {
            $pages[] = ['file_id' => $fileId, 'page' => $index + 1, 'text' => $this->readScannedPdfPage($bytes, $index)];
        }

        return $pages;
    }

    private function readScannedPdfPage(string $bytes, int $index): string
    {
        if (! class_exists(\Imagick::class)) {
            throw new RuntimeException('pdf_conversion_unavailable');
        }

        $imagePath = null;
        try {
            $image = new \Imagick;
            $image->setResolution(200, 200);
            $image->readImageBlob($bytes);
            $image->setIteratorIndex($index);
            $page = $image->getImage();
            $page->setImageFormat('png');
            $imagePath = $this->temporaryFile($page->getImageBlob(), '.png');
            $page->clear();
            $image->clear();

            return $this->runTesseract($imagePath);
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('pdf_conversion_unavailable');
        } finally {
            if ($imagePath !== null && is_file($imagePath)) {
                unlink($imagePath);
            }
        }
    }

    private function runTesseract(string $imagePath): string
    {
        $text = $this->tesseract->read(
            $imagePath,
            (int) config('soil_test_extraction.limits.tesseract_timeout'),
        );

        return mb_substr($text, 0, (int) config('soil_test_extraction.limits.max_text_chars'));
    }

    private function temporaryFile(string $bytes, string $suffix): string
    {
        $path = tempnam(sys_get_temp_dir(), 'soil-ocr-');
        if ($path === false) {
            throw new RuntimeException('temporary_storage_unavailable');
        }
        $target = $path.$suffix;
        if (! rename($path, $target) || file_put_contents($target, $bytes, LOCK_EX) === false) {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_file($target)) {
                unlink($target);
            }
            throw new RuntimeException('temporary_storage_unavailable');
        }

        return $target;
    }

    /**
     * @param  list<string>  $labels
     * @return array{0: string, 1: int}|null
     */
    private function matchParameter(string $line, array $labels): ?array
    {
        foreach ($labels as $label) {
            if (preg_match('/'.$label.'/iu', $line, $matches, PREG_OFFSET_CAPTURE) === 1) {
                return [$matches[0][0], $matches[0][1]];
            }
        }

        return null;
    }

    /**
     * @param  array{file_id: string, page: int, text: string}  $page
     * @return array<string, mixed>|null
     */
    private function candidate(string $code, string $line, string $tail, array $page): ?array
    {
        $tail = strtr($tail, self::DIGITS);
        $tail = preg_replace('/^\s*\([^)]{1,30}\)\s*/u', '', $tail) ?? $tail;
        $valuePattern = '/^(<=|>=|≤|≥|<|>|~|≈)?\s*(\d+(?:[.,]\d+)?|\.\d+)(?:\s*[-–—]\s*(?:\d+(?:[.,]\d+)?|\.\d+))?|^(trace|not\s+detected|nd|bdl|below\s+detection\s+limit|ट्रेस|पता\s+नहीं\s+चला)/iu';
        if (preg_match($valuePattern, $tail, $matches) !== 1) {
            return null;
        }

        $reported = SoilTestParameters::clean(str_replace(',', '.', $matches[0]));
        $printedUnit = null;
        foreach (self::UNITS as $pattern => $unit) {
            if (preg_match($pattern, $tail, $unitMatch, PREG_OFFSET_CAPTURE) === 1) {
                $printedUnit = [$unit, $unitMatch[0][0]];
                break;
            }
        }
        $unitCode = SoilTestParameters::isUnitless($code) ? 'unitless' : null;
        $issues = [];
        if ($printedUnit !== null && $printedUnit[0] !== 'unitless') {
            if (in_array($printedUnit[0], SoilTestParameters::units($code), true)) {
                $unitCode = $printedUnit[0];
            } else {
                $issues[] = 'unit_unrecognized';
            }
        } elseif (! SoilTestParameters::isUnitless($code)) {
            $issues[] = 'unit_missing';
        }

        $basis = $this->explicitBasis($code, $line);
        $parsed = SoilTestParameters::parse($reported);
        if ($parsed === null) {
            $issues[] = preg_match('/\d\s*[-–—]\s*\d/u', $reported) === 1 ? 'range_like' : 'value_unclear';
        } elseif (SoilTestParameters::valueError($code, $reported, $unitCode) !== null) {
            $issues[] = 'out_of_limits';
        }

        return [
            'parameter_code' => $code,
            'reported_value' => $parsed === null ? null : $reported,
            'numeric_value' => $parsed['numeric_value'] ?? null,
            'qualifier' => $parsed['qualifier'] ?? null,
            'unit_code' => $unitCode,
            'reporting_basis' => $basis,
            'test_method' => null,
            'reading_status' => $issues === [] ? 'clear' : 'ambiguous',
            'issues' => array_values(array_unique($issues)),
            'source' => ['file_id' => $page['file_id'], 'page' => $page['page'], 'text' => mb_substr($line, 0, 200)],
        ];
    }

    private function explicitBasis(string $code, string $line): ?string
    {
        $basis = match ($code) {
            'phosphorus' => preg_match('/P\s*2\s*O\s*5|P₂O₅/iu', $line) === 1 ? 'p2o5' : (preg_match('/(?<![A-Za-z])P(?![A-Za-z0-9])/iu', $line) === 1 ? 'p' : null),
            'potassium' => preg_match('/K\s*2\s*O|K₂O/iu', $line) === 1 ? 'k2o' : (preg_match('/(?<![A-Za-z])K(?![A-Za-z0-9])/iu', $line) === 1 ? 'k' : null),
            'nitrogen' => preg_match('/available\s+nitrogen/iu', $line) === 1 ? 'available_n' : null,
            default => null,
        };

        return $basis !== null && in_array($basis, SoilTestParameters::basisOptions($code), true) ? $basis : null;
    }

    private function isNotReported(string $tail): bool
    {
        return preg_match('/^(?:n\/?a|n\.a\.|[-–—]+|nil|not\s+(?:available|tested)|उपलब्ध\s+नहीं)(?:\s|$)/iu', $tail) === 1;
    }

    /**
     * @param  list<string>  $warnings
     * @return array<string, ?string>
     */
    private function metadata(string $text, array &$warnings): array
    {
        $metadata = ['test_date' => null, 'sample_collected_at' => null, 'laboratory_name' => null, 'report_number' => null];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if ($metadata['laboratory_name'] === null && preg_match('/(?:laboratory|lab\s+name)\s*[:=-]\s*(.{2,200})/iu', $line, $match) === 1) {
                $metadata['laboratory_name'] = trim($match[1]);
            }
            if ($metadata['report_number'] === null && preg_match('/(?:report\s*(?:no|number|#))\s*[:=-]?\s*([A-Za-z0-9\/-]{2,100})/iu', $line, $match) === 1) {
                $metadata['report_number'] = trim($match[1]);
            }
            if ($metadata['test_date'] === null && preg_match('/(?:test|analysis)\s+date\s*[:=-]\s*([0-9०-९.\/-]{6,10})/iu', $line, $match) === 1) {
                $metadata['test_date'] = $this->date($match[1], $warnings);
            }
            if ($metadata['sample_collected_at'] === null && preg_match('/(?:sample\s+collected|collection)\s+date\s*[:=-]\s*([0-9०-९.\/-]{6,10})/iu', $line, $match) === 1) {
                $metadata['sample_collected_at'] = $this->date($match[1], $warnings);
            }
        }
        if ($metadata['test_date'] !== null && $metadata['sample_collected_at'] !== null && $metadata['sample_collected_at'] > $metadata['test_date']) {
            $metadata['sample_collected_at'] = null;
            $warnings[] = 'date_invalid';
        }

        return $metadata;
    }

    /** @param list<string> $warnings */
    private function date(string $value, array &$warnings): ?string
    {
        $value = strtr($value, self::DIGITS);
        foreach (['!Y-m-d', '!d-m-Y', '!d/m/Y', '!d.m.Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || $errors['warning_count'] + $errors['error_count'] === 0)) {
                $result = $date->format('Y-m-d');
                if ($result <= now(config('crop_timeline.timezone'))->toDateString() && $result >= '1950-01-01') {
                    return $result;
                }
            }
        }
        $warnings[] = 'date_invalid';

        return null;
    }

    /** @return array{status: string, error: string, model: string, text: string, pages: list<never>, metadata: array<string, never>, candidates: list<never>, not_reported: list<never>, warnings: list<never>} */
    private function failed(string $code): array
    {
        return ['status' => 'failed', 'error' => $code, 'model' => 'tesseract-local', 'text' => '',
            'pages' => [], 'metadata' => [], 'candidates' => [], 'not_reported' => [], 'warnings' => []];
    }
}
