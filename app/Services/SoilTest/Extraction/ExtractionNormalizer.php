<?php

namespace App\Services\SoilTest\Extraction;

use App\Services\SoilTest\Extraction\Data\ExtractionFile;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;
use App\Services\SoilTest\SoilTestParameters;
use DateTimeImmutable;

/**
 * Turns provider answers into the reading the farmer checks. The same for every provider:
 *
 * - only the 12 registry parameters; the value as printed, read by the same parser as manual entry
 * - units mapped to the parameter's allowed codes, never guessed; pH is always `unitless`
 * - anything doubtful stays visible but is marked to check (`ambiguous` with issues), never fixed
 * - several answers (one per file) are merged; different values for one parameter are never averaged
 *
 * Nothing is saved here and no provider is called.
 */
final class ExtractionNormalizer
{
    private const DIGITS = ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9'];

    /** Printed units (lower case, without spaces and dots) → unit code. */
    private const UNITS = [
        'kg/ha' => 'kg_ha', 'kgha-1' => 'kg_ha', 'kg/hectare' => 'kg_ha', 'किग्रा/हे' => 'kg_ha', 'किग्रा/हेक्टेयर' => 'kg_ha', 'किग्रा/हेक्टर' => 'kg_ha',
        'mg/kg' => 'mg_kg', 'mgkg-1' => 'mg_kg', 'मिग्रा/किग्रा' => 'mg_kg',
        'g/kg' => 'g_kg', 'gkg-1' => 'g_kg', 'ग्रा/किग्रा' => 'g_kg',
        'ppm' => 'ppm', 'पीपीएम' => 'ppm',
        '%' => 'percent', 'percent' => 'percent', 'प्रतिशत' => 'percent',
        'ds/m' => 'ds_m', 'dsm-1' => 'ds_m', 'डेसीसाइमन/मी' => 'ds_m', 'डेसीसीमेंस/मी' => 'ds_m',
        'ms/cm' => 'ms_cm', 'mscm-1' => 'ms_cm', 'mmhos/cm' => 'ms_cm', 'mmho/cm' => 'ms_cm',
        'us/cm' => 'us_cm', 'uscm-1' => 'us_cm',
    ];

    private const MONTHS = [
        'जनवरी' => 'January', 'फ़रवरी' => 'February', 'फरवरी' => 'February', 'मार्च' => 'March', 'अप्रैल' => 'April', 'अप्रेल' => 'April',
        'मई' => 'May', 'जून' => 'June', 'जुलाई' => 'July', 'अगस्त' => 'August', 'सितंबर' => 'September', 'सितम्बर' => 'September',
        'अक्टूबर' => 'October', 'अक्तूबर' => 'October', 'नवंबर' => 'November', 'नवम्बर' => 'November', 'दिसंबर' => 'December', 'दिसम्बर' => 'December',
    ];

    /** What a report prints for a parameter it did not test. Such a row is "not reported", never a value. */
    private const NOT_REPORTED = ['na', 'n/a', 'n.a.', '-', '--', '—', 'nil', 'not available', 'not tested', 'उपलब्ध नहीं है', 'उपलब्ध नहीं'];

    private const DATE_FORMATS = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'j F Y', 'j M Y', 'F j, Y', 'M j, Y', 'd/m/y', 'd-m-y', 'd.m.y'];

    /**
     * @param  list<array{files: list<ExtractionFile>, output: ExtractionOutput}>  $reads  each answer with the files it was asked about
     * @return array{status: string, error: ?string, model: string, usage: array<string, int|null>, document: array{readable: bool, multiple_samples_detected: bool}, metadata: array<string, mixed>, candidates: list<array<string, mixed>>, not_reported: list<string>, warnings: list<string>}
     */
    public function normalize(array $reads): array
    {
        $documents = array_map(fn (array $read): array => $read['output']->document, $reads);
        $base = ['model' => $reads[0]['output']->model, 'usage' => self::usage($reads)];
        $reports = array_filter($reads, fn (array $read): bool => self::isSoilReport($read['output']->document));
        if ($reports === []) {
            $unreadable = collect($documents)->every(fn (array $document): bool => ($document['readable'] ?? false) !== true
                || ($document['document_type'] ?? null) === 'unreadable');

            return $this->failed($base, $unreadable ? 'unreadable' : 'not_a_soil_report');
        }

        $warnings = [];
        $found = [];
        $notTested = [];
        foreach ($reports as $read) {
            foreach ($read['output']->document['candidates'] ?? [] as $raw) {
                if (is_array($raw) && self::saysNotReported($raw['reported_value'] ?? null)) {
                    $notTested[] = $raw['parameter_code'] ?? null;

                    continue;
                }
                $candidate = is_array($raw) ? $this->candidate($raw, $read['files']) : null;
                if ($candidate === null) {
                    $warnings[] = 'unknown_parameter';

                    continue;
                }
                $found[$candidate['parameter_code']][] = $candidate;
            }
        }
        // Registry order; a parameter read from several files becomes one candidate.
        $candidates = array_values(array_filter(array_map(
            fn (string $code): ?array => isset($found[$code]) ? $this->merge($found[$code]) : null, SoilTestParameters::codes())));
        if (! collect($candidates)->contains(fn (array $candidate): bool => $candidate['reported_value'] !== null)) {
            return $this->failed($base, 'no_values_found');
        }

        $multipleSamples = collect($documents)->contains(fn (array $document): bool => ($document['multiple_samples_detected'] ?? false) === true);
        if ($multipleSamples) {
            $warnings[] = 'multiple_samples_detected';
        }
        $reported = array_column($candidates, 'parameter_code');
        $notReported = collect($documents)->flatMap(fn (array $document): array => (array) ($document['not_reported'] ?? []))
            ->merge($notTested)->intersect(SoilTestParameters::codes())->diff($reported)->unique()->values()->all();

        return [
            ...$base,
            'status' => 'review_required',
            'error' => null,
            'document' => ['readable' => true, 'multiple_samples_detected' => $multipleSamples],
            'metadata' => $this->metadata($documents, $warnings),
            'candidates' => $candidates,
            'not_reported' => $notReported,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * One printed result, or null for a parameter outside the registry.
     *
     * @param  array<string, mixed>  $raw
     * @param  list<ExtractionFile>  $files
     * @return array<string, mixed>|null
     */
    private function candidate(array $raw, array $files): ?array
    {
        $code = $raw['parameter_code'] ?? null;
        if (! is_string($code) || ! in_array($code, SoilTestParameters::codes(), true)) {
            return null;
        }

        $value = self::cleanValue($raw['reported_value'] ?? null);
        $status = in_array($raw['reading_status'] ?? null, ['clear', 'ambiguous'], true) ? $raw['reading_status'] : 'unreadable';
        if ($status === 'unreadable') {
            // Left blank for the farmer; the printed text is still shown as a hint.
            $value = null;
        }
        $issues = [];
        $unit = $this->unit($code, $raw['reported_unit'] ?? null, $issues);
        if ($value !== null) {
            $issues = [...$issues, ...$this->valueIssues($code, $value, $unit)];
        }
        if ($issues !== [] && $status === 'clear') {
            $status = 'ambiguous';
        }
        $parsed = $value === null ? null : SoilTestParameters::parse($value);
        $file = $files[$raw['file_index'] ?? 0] ?? $files[0];
        $page = $raw['page'] ?? null;

        return [
            'parameter_code' => $code,
            'reported_value' => $value,
            'numeric_value' => $parsed['numeric_value'] ?? null,
            'qualifier' => $parsed['qualifier'] ?? null,
            'unit_code' => $unit,
            'reporting_basis' => self::basis($code, $raw['reporting_basis'] ?? null),
            'test_method' => self::text($raw['test_method'] ?? null, 150),
            'reading_status' => $status,
            'issues' => $issues,
            'source' => ['file_id' => $file->fileId, 'page' => is_int($page) && $page > 0 ? $page : null, 'text' => self::text($raw['evidence'] ?? null, 200)],
        ];
    }

    /**
     * Readings of one parameter from several answers. Equal values merge; different values keep the
     * first, marked to check. A value that was read beats one that was not.
     *
     * @param  list<array<string, mixed>>  $found
     * @return array<string, mixed>
     */
    private function merge(array $found): array
    {
        $read = array_values(array_filter($found, fn (array $candidate): bool => $candidate['reported_value'] !== null));
        if ($read === []) {
            return $found[0];
        }
        $first = $read[0];
        $same = fn (array $candidate): bool => [$candidate['reported_value'], $candidate['unit_code'], $candidate['reporting_basis']]
            === [$first['reported_value'], $first['unit_code'], $first['reporting_basis']];
        if (! collect($read)->every($same)) {
            $first['reading_status'] = 'ambiguous';
            $first['issues'][] = 'conflicting_values';
        }

        return $first;
    }

    /**
     * The unit code for the printed unit, checked against the parameter's allowed units. A unit
     * that is not printed stays null ("Unit not known"); one that is not allowed is null with an issue.
     *
     * @param  list<string>  $issues
     */
    private function unit(string $code, mixed $printed, array &$issues): ?string
    {
        if (SoilTestParameters::isUnitless($code)) {
            return 'unitless';
        }
        if (! is_string($printed) || trim($printed) === '') {
            return null;
        }
        $key = str_replace([' ', '.', '⁻¹', 'µ', 'μ'], ['', '', '-1', 'u', 'u'], mb_strtolower(trim($printed)));
        $unit = self::UNITS[$key] ?? null;
        if ($unit === null || ! in_array($unit, SoilTestParameters::units($code), true)) {
            $issues[] = 'unit_unrecognized';

            return null;
        }

        return $unit;
    }

    /** @return list<string> why a printed value needs a check: a range, an unclear value, or a value out of limits */
    private function valueIssues(string $code, string $value, ?string $unit): array
    {
        if (preg_match('/\d\s*[-–—]\s*\d/u', $value) === 1) {
            return ['range_like'];
        }
        if (SoilTestParameters::valueError($code, $value, $unit) === null) {
            return [];
        }

        return [SoilTestParameters::parse($value) === null ? 'value_unclear' : 'out_of_limits'];
    }

    /**
     * Report details, each from the first answer that printed it. A date that cannot be read, lies
     * in the future, or puts sampling after testing is dropped with a warning.
     *
     * @param  list<array<string, mixed>>  $documents
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    private function metadata(array $documents, array &$warnings): array
    {
        $printed = fn (string $key): mixed => collect($documents)->map(fn (array $document): mixed => $document['metadata'][$key] ?? null)
            ->first(fn (mixed $value): bool => $value !== null && $value !== '');
        $tested = $this->date($printed('test_date'), $warnings);
        $sampled = $this->date($printed('sample_collected_at'), $warnings);
        if ($tested !== null && $sampled !== null && $sampled > $tested) {
            $sampled = null;
            $warnings[] = 'date_invalid';
        }

        return [
            'test_date' => $tested,
            'sample_collected_at' => $sampled,
            'laboratory_name' => self::text($printed('laboratory_name'), 200),
            'report_number' => self::text($printed('report_number'), 100),
            'sample_reference' => self::text($printed('sample_reference'), 100),
            'sample_depth_from_cm' => self::depth($printed('sample_depth_from_cm')),
            'sample_depth_to_cm' => self::depth($printed('sample_depth_to_cm')),
        ];
    }

    /** @param  list<string>  $warnings */
    private function date(mixed $printed, array &$warnings): ?string
    {
        if (! is_string($printed) || trim($printed) === '') {
            return null;
        }
        $text = trim(strtr(strtr($printed, self::DIGITS), self::MONTHS));
        $today = now(config('crop_timeline.timezone'))->toDateString();
        foreach (self::DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat("!$format", $text);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || $errors['warning_count'] + $errors['error_count'] === 0)) {
                $iso = $date->format('Y-m-d');
                if ($iso <= $today && $iso >= '1950-01-01') {
                    return $iso;
                }
                break;
            }
        }
        $warnings[] = 'date_invalid';

        return null;
    }

    /** The value as printed, without OCR noise: Devanagari digits, "%%" and extra spaces. */
    private static function cleanValue(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $text = SoilTestParameters::clean(str_replace('%%', '%', strtr((string) $value, self::DIGITS)));

        return $text === '' ? null : mb_substr($text, 0, 100);
    }

    private static function saysNotReported(mixed $value): bool
    {
        return is_string($value) && in_array(mb_strtolower(trim($value)), self::NOT_REPORTED, true);
    }

    /** The printed basis ("P₂O₅", "K2O", "Available N") as one of the parameter's basis codes, else null. Never guessed. */
    private static function basis(string $code, mixed $printed): ?string
    {
        if (! is_string($printed)) {
            return null;
        }
        $key = fn (string $text): string => str_replace([' ', '_', '₂', '₅'], ['', '', '2', '5'], mb_strtolower($text));

        return collect(SoilTestParameters::basisOptions($code))->first(fn (string $basis): bool => $key($basis) === $key($printed));
    }

    private static function text(mixed $value, int $max): ?string
    {
        $text = is_string($value) ? SoilTestParameters::clean($value) : '';

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private static function depth(mixed $value): ?float
    {
        return is_numeric($value) && $value >= 0 && $value <= 1000 ? round((float) $value, 2) : null;
    }

    /** @param  array<string, mixed>  $document */
    private static function isSoilReport(array $document): bool
    {
        return ($document['readable'] ?? false) === true && ($document['document_type'] ?? null) === 'soil_test_report';
    }

    /**
     * @param  list<array{output: ExtractionOutput}>  $reads
     * @return array{pages: int, input_tokens: ?int, output_tokens: ?int, duration_ms: int}
     */
    private static function usage(array $reads): array
    {
        $sum = fn (string $key): ?int => collect($reads)->every(fn (array $read): bool => ($read['output']->usage[$key] ?? null) === null)
            ? null : (int) collect($reads)->sum(fn (array $read): int => (int) ($read['output']->usage[$key] ?? 0));

        return ['pages' => (int) $sum('pages'), 'input_tokens' => $sum('input_tokens'), 'output_tokens' => $sum('output_tokens'),
            'duration_ms' => (int) $sum('duration_ms')];
    }

    /**
     * @param  array{model: string, usage: array<string, int|null>}  $base
     * @return array<string, mixed>
     */
    private function failed(array $base, string $code): array
    {
        return [...$base, 'status' => 'failed', 'error' => $code, 'document' => ['readable' => $code !== 'unreadable', 'multiple_samples_detected' => false],
            'metadata' => [], 'candidates' => [], 'not_reported' => [], 'warnings' => []];
    }
}
