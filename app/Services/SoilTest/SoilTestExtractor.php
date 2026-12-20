<?php

namespace App\Services\SoilTest;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Mayaram\LaravelOcr\Facades\LaravelOcr;
use Throwable;

/**
 * Reads candidate Soil Test values from one report file with Tesseract (mayaram/laravel-ocr). It
 * saves nothing: the farmer checks every candidate in the results form before it is saved.
 *
 * - Only the 12 registry parameters, matched by the printed names in config/soil_test.php
 *   (`extraction`). Values are kept as printed and read with the manual-entry value parser.
 * - Units, bases and methods come only from what is printed, and only when the state-aware
 *   options allow them; nothing is guessed. Ranges, conflicts and values outside the limits are
 *   `ambiguous` and never averaged or picked.
 * - Photos are read from a grayscale, enlarged copy. A number without a recognized unit (pH
 *   excepted) is `ambiguous`; when more than half of the candidates have none, the read fails as
 *   `low_quality` and keeps no candidates.
 * - Reference ranges, ratings, the recommendation area and personal details are never read.
 *
 * Result: `{status: read|failed, error, candidates, not_reported, metadata, warnings}`.
 */
final class SoilTestExtractor
{
    /** A number with an optional comparison sign, as SoilTestParameters::parse() reads it. */
    private const NUMBER = '(?:<=|>=|≤|≥|<|>|~|≈)?\s*(?:\d+(?:\.\d+)?|\.\d+)';

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    private const ENGLISH_MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /**
     * OCRs the file (image or PDF) and parses its text. OCR errors become a failure code, never an exception.
     * A photo is read from a prepared copy, deleted afterwards.
     *
     * @return array<string, mixed>
     */
    public function extract(string $path, ?int $stateId = null): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return self::failed('unreadable');
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($extension, self::EXTENSIONS, true)) {
            return self::failed('unsupported_file');
        }

        $prepared = null;
        try {
            $prepared = $extension === 'pdf' ? null : self::prepared($path);
            $ocr = LaravelOcr::extract($prepared ?? $path, [
                'language' => config('soil_test.extraction.language'),
                'psm' => (int) config('soil_test.extraction.psm'),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return self::failed(self::errorCode($exception, $extension));
        } finally {
            if ($prepared !== null && is_file($prepared)) {
                unlink($prepared);
            }
        }

        return $this->parse((string) ($ocr['text'] ?? ''), $stateId);
    }

    /**
     * Turns report text into candidates. Pure: no OCR, no writes.
     *
     * @return array<string, mixed>
     */
    public function parse(string $text, ?int $stateId = null): array
    {
        $lines = self::readableLines(self::normalize($text));
        if ($lines === []) {
            return self::failed('unreadable');
        }

        $definitions = collect(SoilTestParameters::definitions($stateId))->keyBy('code');
        $readings = [];
        $notReported = [];
        foreach ($lines as $index => [$page, $line]) {
            foreach (self::segments($line) as [$code, $label, $rest]) {
                $source = $line;
                $next = $lines[$index + 1][1] ?? null;
                if (self::valueText($rest) === '' && $next !== null && self::segments($next) === []) {
                    // A table cell wrapped onto the next line.
                    $rest = $next;
                    $source .= ' '.$next;
                }
                $reading = self::reading($code, $label, $rest, $definitions[$code], $page, $source);
                if ($reading === 'not_reported') {
                    $notReported[$code] = true;
                } elseif (is_array($reading)) {
                    $readings[$code][] = $reading;
                }
            }
        }

        $candidates = [];
        $warnings = [];
        foreach (SoilTestParameters::codes() as $code) {
            if (! isset($readings[$code])) {
                continue;
            }
            [$candidate, $candidateWarnings] = self::combine($code, $readings[$code]);
            $candidates[] = $candidate;
            $warnings = [...$warnings, ...$candidateWarnings];
        }
        if ($candidates === []) {
            return self::failed('no_values_found');
        }
        $unitless = array_filter($candidates, self::missingUnit(...));
        if (count($unitless) > count($candidates) * (float) config('soil_test.extraction.max_unitless_share')) {
            return self::failed('low_quality');
        }
        foreach (array_keys($unitless) as $index) {
            $candidates[$index]['reading_status'] = 'ambiguous';
        }

        return [
            'status' => 'read',
            'error' => null,
            'candidates' => $candidates,
            'not_reported' => array_values(array_diff(array_intersect(SoilTestParameters::codes(), array_keys($notReported)),
                array_column($candidates, 'parameter_code'))),
            'metadata' => self::metadata($lines),
            'warnings' => $warnings,
        ];
    }

    /**
     * A grayscale PNG copy of the photo, enlarged by `upscale` up to `max_width` pixels, in the
     * temporary directory. Small printed text is read far better this way; contrast and
     * sharpening made it worse.
     */
    private static function prepared(string $path): string
    {
        $image = ImageManager::gd()->read($path)->greyscale();
        $width = min((int) round($image->width() * (float) config('soil_test.extraction.upscale')), (int) config('soil_test.extraction.max_width'));
        if ($width > $image->width()) {
            $image->scale(width: $width);
        }
        $target = sys_get_temp_dir().DIRECTORY_SEPARATOR.'soil-test-ocr-'.Str::uuid().'.png';
        $image->toPng()->save($target);

        return $target;
    }

    /**
     * A number read without a recognized unit, for a parameter that has units. Values left empty
     * (ranges, conflicts) and words ("BDL") are not counted.
     *
     * @param  array<string, mixed>  $candidate
     */
    private static function missingUnit(array $candidate): bool
    {
        return $candidate['unit_code'] === null && $candidate['reported_value'] !== null
            && (SoilTestParameters::parse($candidate['reported_value'])['numeric_value'] ?? null) !== null;
    }

    /** @return array<string, mixed> */
    private static function failed(string $error): array
    {
        return ['status' => 'failed', 'error' => $error, 'candidates' => [], 'not_reported' => [],
            'metadata' => ['test_date' => null, 'laboratory_name' => null, 'report_number' => null], 'warnings' => []];
    }

    private static function errorCode(Throwable $exception, string $extension): string
    {
        $message = $exception->getMessage();

        return match (true) {
            str_contains($message, 'Unsupported file format') => 'unsupported_file',
            // A scanned PDF needs Imagick; a PDF with text is read without it.
            $extension === 'pdf' && ! extension_loaded('imagick') => 'ocr_unavailable',
            preg_match('/timed?\s*out/i', $message) === 1 => 'timeout',
            preg_match('/not found|not installed|cannot find/i', $message) === 1 => 'ocr_unavailable',
            default => 'unreadable',
        };
    }

    /** Devanagari digits and subscripts as ASCII digits, `%%` as `%`, and single spaces. Pages stay split by form feeds. */
    private static function normalize(string $text): string
    {
        $text = strtr($text, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9',
            '₀' => '0', '₁' => '1', '₂' => '2', '₃' => '3', '₄' => '4', '₅' => '5', '₆' => '6', '₇' => '7', '₈' => '8', '₉' => '9', "\r" => '']);
        $text = (string) preg_replace('/%{2,}/u', '%', $text);

        return (string) preg_replace('/[^\S\n\f]+/u', ' ', $text);
    }

    /**
     * The lines that may be read, with their page: up to the recommendation area, without lines
     * about fertilizer products or personal details.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function readableLines(string $text): array
    {
        $lines = [];
        foreach (explode("\f", $text) as $index => $page) {
            foreach (explode("\n", $page) as $line) {
                $line = trim($line);
                if (self::contains($line, config('soil_test.extraction.section_end'))) {
                    return $lines;
                }
                if ($line !== '' && ! self::contains($line, config('soil_test.extraction.skip_line'))) {
                    $lines[] = [$index + 1, $line];
                }
            }
        }

        return $lines;
    }

    /**
     * The parameters named on a line: `[code, printed label, text after it up to the next parameter]`.
     * Overlapping names keep the longest; names of one parameter next to each other ("Available
     * Phosphorus (P2O5)") form one label.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function segments(string $line): array
    {
        $matches = [];
        foreach (config('soil_test.extraction.parameters') as $code => $names) {
            foreach ($names['aliases'] as $alias) {
                preg_match_all('/'.self::wordPattern($alias).'/iu', $line, $found, PREG_OFFSET_CAPTURE);
                foreach ($found[0] as [$text, $offset]) {
                    $matches[] = [$offset, $offset + strlen($text), $code];
                }
            }
            foreach ($names['symbols'] ?? [] as $symbol) {
                $quoted = preg_quote($symbol, '/');
                preg_match_all('/\(\s*'.$quoted.'\s*\)|^(?:\d+[.)]?\s+)?\K'.$quoted.'(?=\s*[:\-–]?\s*'.self::NUMBER.')/u', $line, $found, PREG_OFFSET_CAPTURE);
                foreach ($found[0] as [$text, $offset]) {
                    $matches[] = [$offset, $offset + strlen($text), $code];
                }
            }
        }
        usort($matches, fn (array $a, array $b): int => [$a[0], $b[1]] <=> [$b[0], $a[1]]);

        $labels = [];
        foreach ($matches as [$start, $end, $code]) {
            $last = end($labels);
            if ($last !== false && $start < $last[1]) {
                continue;
            }
            if ($last !== false && $last[2] === $code && preg_match('/\d/', substr($line, $last[1], $start - $last[1])) !== 1) {
                $labels[array_key_last($labels)][1] = $end;

                continue;
            }
            $labels[] = [$start, $end, $code];
        }

        $segments = [];
        foreach ($labels as $index => [$start, $end, $code]) {
            $next = $labels[$index + 1][0] ?? strlen($line);
            $segments[] = [$code, substr($line, $start, $end - $start), substr($line, $end, $next - $end)];
        }

        return $segments;
    }

    /**
     * The value area after a label: without ratios ("1:2.5"), temperatures ("25 °C"), the reference
     * range and leading separators.
     */
    private static function valueText(string $rest): string
    {
        $rest = (string) preg_replace(['/\d+(?:\.\d+)?\s*:\s*\d+(?:\.\d+)?/u', '/\d+\s*°\s*C\b/u'], ' ', $rest);
        foreach (config('soil_test.extraction.range_markers') as $marker) {
            if (preg_match('/'.self::wordPattern($marker).'/iu', $rest, $match, PREG_OFFSET_CAPTURE) === 1) {
                $rest = substr($rest, 0, $match[0][1]);
            }
        }

        return trim((string) preg_replace('/^[\s:|)\]]+/u', '', $rest));
    }

    /**
     * One printed result: a reading, 'not_reported', or null when the text holds no value.
     *
     * @param  array<string, mixed>  $definition  the parameter's options (SoilTestParameters::definitions())
     * @return array<string, mixed>|string|null
     */
    private static function reading(string $code, string $label, string $rest, array $definition, int $page, string $line): array|string|null
    {
        $value = self::valueText($rest);
        if ($value === '' || self::startsNotReported($value)) {
            return 'not_reported';
        }
        $value = (string) preg_replace('/^[\-–—]+\s*/u', '', $value);

        $warnings = [];
        $qualitative = implode('|', array_map(fn (string $word): string => preg_quote($word, '/'), SoilTestParameters::QUALITATIVE));
        if (preg_match('/^('.$qualitative.')(?![\pL\pM])/iu', $value, $match) === 1) {
            $reported = $match[1];
            $after = '';
        } elseif (preg_match('/^([^\d<>≤≥~≈]*)('.self::NUMBER.')/u', $value, $match) === 1) {
            $reported = SoilTestParameters::clean($match[2]);
            $after = substr($value, strlen($match[0]));
            if (preg_match('/^\s*(?:[\-–—]|to|से)\s*\d/iu', $after) === 1) {
                $warnings[] = 'value_range';
            }
        } else {
            return null;
        }

        $unit = self::unit($code, $definition, $match[1] ?? '', $after, $label);
        $parsed = SoilTestParameters::parse($reported);
        if ($parsed !== null && $parsed['numeric_value'] !== null && $warnings === []
            && (float) $parsed['numeric_value'] > SoilTestParameters::max($code, $unit)) {
            $warnings[] = 'value_out_of_range';
        }
        if ($unit === null && $warnings === [] && ($parsed['numeric_value'] ?? null) !== null) {
            $warnings[] = 'unit_unrecognized';
        }

        return [
            'parameter_code' => $code,
            'reported_value' => in_array('value_range', $warnings, true) ? null : $reported,
            'unit_code' => $unit,
            'reporting_basis' => self::basis($label, $definition),
            'test_method' => self::method($line, $definition),
            'evidence' => self::evidence($line),
            'page' => $page,
            'warnings' => $warnings,
        ];
    }

    private static function startsNotReported(string $value): bool
    {
        foreach (config('soil_test.extraction.not_reported') as $marker) {
            if (preg_match('/^'.preg_quote($marker, '/').'(?![\pL\pM])\s*(?!'.self::NUMBER.')/iu', $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The printed unit, after the value first, then in the label ("Nitrogen (kg/ha)"). pH is unitless.
     * Null when no allowed unit is printed.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function unit(string $code, array $definition, string $before, string $after, string $label): ?string
    {
        if (SoilTestParameters::isUnitless($code)) {
            return 'unitless';
        }
        $allowed = array_column($definition['units'], 'code');
        $after = (string) preg_replace('/\d.*$/su', '', $after);
        foreach ([$after, $before.' '.$label] as $text) {
            $found = self::firstUnit($text);
            if ($found !== null) {
                return in_array($found, $allowed, true) ? $found : null;
            }
        }

        return null;
    }

    private static function firstUnit(string $text): ?string
    {
        $first = null;
        foreach (config('soil_test.extraction.units') as $unit => $aliases) {
            foreach ($aliases as $alias) {
                $pattern = str_replace([' ', '\/'], ['\s*', '\s*\/\s*'], preg_quote($alias, '/'));
                if (preg_match('/(?<![\pL\pM])'.$pattern.'(?![\pL\pM])/iu', $text, $match, PREG_OFFSET_CAPTURE) === 1
                    && ($first === null || $match[0][1] < $first[1])) {
                    $first = [$unit, $match[0][1]];
                }
            }
        }

        return $first[0] ?? null;
    }

    /**
     * A basis printed in the label (P2O5, K2O), when the parameter allows it.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function basis(string $label, array $definition): ?string
    {
        $allowed = array_column($definition['basis_options'], 'code');
        foreach (config('soil_test.extraction.bases') as $basis => $aliases) {
            if (in_array($basis, $allowed, true) && self::contains($label, $aliases)) {
                return $basis;
            }
        }

        return null;
    }

    /**
     * A test method printed on the line (config/soil_test.php `methods` aliases), when the options list it.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function method(string $line, array $definition): ?string
    {
        foreach (array_column($definition['method_options'], 'code') as $method) {
            if (self::contains($line, config("soil_test.methods.$method.aliases", []))) {
                return $method;
            }
        }

        return null;
    }

    /**
     * One candidate per parameter. Different values for one parameter are ambiguous: no value is picked.
     *
     * @param  list<array<string, mixed>>  $readings
     * @return array{0: array<string, mixed>, 1: list<array{code: string, parameter_code: string}>}
     */
    private static function combine(string $code, array $readings): array
    {
        $candidate = $readings[0];
        $codes = $candidate['warnings'];
        if (count(array_unique(array_map(fn (array $reading): string => (string) $reading['reported_value'], $readings))) > 1) {
            $candidate = [...$candidate, 'reported_value' => null, 'unit_code' => SoilTestParameters::isUnitless($code) ? 'unitless' : null];
            $codes = ['value_conflict'];
        }
        $ambiguous = array_intersect($codes, ['value_range', 'value_out_of_range', 'value_conflict']) !== [];
        unset($candidate['warnings']);

        return [
            [...$candidate, 'reading_status' => $ambiguous ? 'ambiguous' : 'clear'],
            array_map(fn (string $warning): array => ['code' => $warning, 'parameter_code' => $code], $codes),
        ];
    }

    /**
     * Test date, laboratory and report number, as printed. Lines with personal details were already left out.
     *
     * @param  list<array{0: int, 1: string}>  $lines
     * @return array{test_date: ?string, laboratory_name: ?string, report_number: ?string}
     */
    private static function metadata(array $lines): array
    {
        $after = function (string $field) use ($lines): ?array {
            foreach (config("soil_test.extraction.metadata.$field") as $label) {
                foreach ($lines as [, $line]) {
                    if (preg_match('/'.self::wordPattern($label).'/iu', $line, $match, PREG_OFFSET_CAPTURE) === 1) {
                        return [$line, trim((string) preg_replace('/^[\s:.\-–]+/u', '', substr($line, $match[0][1] + strlen($match[0][0]))))];
                    }
                }
            }

            return null;
        };

        $date = $after('test_date');
        $lab = $after('laboratory_name');
        $number = $after('report_number');

        return [
            'test_date' => $date === null ? null : self::date($date[1]),
            'laboratory_name' => $lab === null ? null : (mb_substr(self::evidence(str_contains($lab[0], ':') ? $lab[1] : $lab[0]), 0, 200) ?: null),
            'report_number' => $number !== null && preg_match('/^(?:no\.?|नं\.?|संख्या)?\s*[:\-]?\s*([A-Za-z0-9][A-Za-z0-9\/\-]*\d[A-Za-z0-9\/\-]*)/iu', $number[1], $match) === 1
                ? mb_substr($match[1], 0, 100) : null,
        ];
    }

    /** A printed date ("15/11/2026", "15-11-26", "15 Nov 2026", "15 नवंबर 2026") as Y-m-d; never in the future. */
    private static function date(string $text): ?string
    {
        $months = [...self::ENGLISH_MONTHS, ...config('soil_test.extraction.months')];
        if (preg_match('/(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4}|\d{2})(?!\d)/u', $text, $match) === 1) {
            [$day, $month, $year] = [(int) $match[1], (int) $match[2], (int) $match[3]];
        } elseif (preg_match('/(\d{1,2})\s*[\-\s]?\s*([\pL\pM]+)\.?[\s,\-]*(\d{4})/u', $text, $match) === 1) {
            $name = mb_strtolower($match[2]);
            $month = $months[$name] ?? $months[mb_substr($name, 0, 3)] ?? null;
            [$day, $year] = [(int) $match[1], (int) $match[3]];
        } else {
            return null;
        }
        $year = $year < 100 ? 2000 + $year : $year;
        if ($month === null || ! checkdate($month, $day, $year)) {
            return null;
        }
        $date = CarbonImmutable::create($year, $month, $day, 0, 0, 0, config('crop_timeline.timezone'));

        return $date->isAfter(now(config('crop_timeline.timezone'))->endOfDay()) ? null : $date->toDateString();
    }

    /** The printed line for the farmer to compare with: long digit runs (phone, Aadhaar) removed. */
    private static function evidence(string $line): string
    {
        return mb_substr(trim((string) preg_replace(['/\d{10,}/u', '/\s+/u'], ['', ' '], $line)), 0, 200);
    }

    /** @param  list<string>  $words */
    private static function contains(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (preg_match('/'.self::wordPattern($word).'/iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** A printed word or phrase, not inside another word; spaces and slashes may vary. */
    private static function wordPattern(string $word): string
    {
        $pattern = str_replace([' ', '\/'], ['\s*', '\s*\/\s*'], preg_quote($word, '/'));

        return '(?<![\pL\pM])'.$pattern.'(?![\pL\pM])';
    }
}
