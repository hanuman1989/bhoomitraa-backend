<?php

namespace App\Services\SoilTest;

use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Rates a lab result against its parameter's one current standard in config/soil_test_standards.php,
 * where the standard's key is the parameter code (SRS §10).
 *
 * A standard is used only when it is verified, active and complete. A result is compared only when
 * its unit, reporting basis and test method match the standard exactly (a printed method may also be
 * one of its approved aliases) and every applicability restriction is known to hold: a missing value
 * is unknown, never a wildcard. Nothing is converted or rounded; a qualified value ("< 0.1") is rated
 * only when its whole possible range falls in one status, and a value in a gap between the
 * published ranges stays unclassified.
 */
final class SoilTestClassifier
{
    public const CLASSIFIED = 'classified';

    public const UNCLASSIFIED = 'unclassified';

    /** Qualifier → the interval a reported value stands for: [lower bound kind, upper bound kind]. */
    private const INTERVALS = [
        'eq' => ['closed', 'closed'],
        'lt' => ['zero', 'open'],
        'lte' => ['zero', 'closed'],
        'gt' => ['open', 'unbounded'],
        'gte' => ['closed', 'unbounded'],
    ];

    /** Crop restrictions a standard may carry, and the crop field each one checks. */
    private const CROP_RESTRICTIONS = ['crop_ids' => 'crop_id', 'crop_variety_ids' => 'crop_variety_id', 'season_ids' => 'season_id',
        'irrigation_conditions' => 'irrigation_condition'];

    /**
     * The soil reaction each class of the soil_ph standard names (Methods Manual 2011, Table 14), for
     * a standard restricted to one reaction (phosphorus: alkaline). Read only from a classified pH of
     * the same sample; never inferred from anything else.
     */
    private const SOIL_REACTIONS = [
        'acidic' => ['extremely_acidic', 'strongly_acidic', 'moderately_acidic', 'slightly_acidic'],
        'neutral' => ['neutral'],
        'alkaline' => ['moderately_alkaline', 'strongly_alkaline'],
    ];

    /** @return array<string, mixed>|null the configured current standard of a parameter, approved or not */
    public static function standard(string $parameterCode): ?array
    {
        $standard = config('soil_test_standards.standards', [])[$parameterCode] ?? null;

        return is_array($standard) ? $standard : null;
    }

    /**
     * Why a parameter's current standard cannot classify, or null when it can: `no_standard` (none
     * configured, or its definition is incomplete), `not_verified` or `inactive`.
     */
    public static function unavailableReason(string $parameterCode): ?string
    {
        $standard = self::standard($parameterCode);

        return match (true) {
            $standard === null || ! self::isValid($parameterCode, $standard) => 'no_standard',
            ($standard['is_verified'] ?? false) !== true => 'not_verified',
            ($standard['is_active'] ?? false) !== true => 'inactive',
            default => null,
        };
    }

    /** @return array<string, array<string, mixed>> approved standards keyed by their parameter code */
    public static function approvedStandards(): array
    {
        $approved = [];
        foreach (array_keys(config('soil_test_standards.standards', [])) as $code) {
            if (is_string($code) && self::unavailableReason($code) === null) {
                $approved[$code] = self::standard($code);
            }
        }

        return $approved;
    }

    /**
     * The statuses a soil-test rule may compare with, per parameter: those of its approved standard.
     *
     * @return array<string, list<string>>
     */
    public static function ruleStatuses(): array
    {
        return array_map(fn (array $standard): array => array_column($standard['classification_ranges'], 'status'), self::approvedStandards());
    }

    /**
     * Rates a confirmed result against its parameter's current standard: approval, then unit, basis
     * and method, then applicability, then the ranges. `standard_code` names the standard the value
     * was compared with, also when it could not be rated; null when no standard could be used.
     *
     * @param  array<string, mixed>  $result  a soil_test_results row as an array
     * @param  array<string, mixed>  $crop  crop_id, crop_variety_id, season_id, region_ids, irrigation_condition; [] for a farm
     * @param  list<array<string, mixed>>  $sample  the results of the same soil test (with `confirmed`), for a soil-reaction restriction
     * @return array{state: string, status: ?string, standard_code: ?string, reason: ?string}
     */
    public static function classify(array $result, array $crop = [], array $sample = []): array
    {
        $code = (string) $result['parameter_code'];
        $unavailable = self::unavailableReason($code);
        if ($unavailable !== null) {
            return self::unclassified($unavailable);
        }
        $standard = self::standard($code);
        $reason = self::mismatch($result, $standard) ?? self::applicabilityReason($standard['applicability'] ?? [], $crop, $sample);

        return $reason === null ? self::rate($result, $code, $standard) : self::unclassified($reason, $code);
    }

    /**
     * The exact definition a result was compared with, as a report keeps it: what each status meant
     * when the report was made, even after the configured standard changes.
     *
     * @return array<string, mixed>|null
     */
    public static function definition(string $parameterCode): ?array
    {
        $standard = self::standard($parameterCode);
        if ($standard === null) {
            return null;
        }

        return [
            ...Arr::only($standard, ['unit_code', 'reporting_basis', 'test_method', 'source', 'source_reference', 'classification_ranges']),
            'source_title' => config('soil_test_standards.sources.'.($standard['source'] ?? '').'.title'),
            'applicability' => $standard['applicability'] ?? [],
            'fingerprint' => self::fingerprint($standard),
        ];
    }

    /**
     * SHA-256 of what gives a status its meaning and its dose association: unit, basis, method,
     * applicability, ranges and compatible nutrients. Approval flags, labels and notes are left out;
     * numbers are compared by value (280 equals 280.0).
     *
     * @param  array<string, mixed>  $standard
     */
    public static function fingerprint(array $standard): string
    {
        $number = static fn (mixed $value): ?string => $value === null ? null : (string) self::decimal($value)->strippedOfTrailingZeros();
        $nutrients = $standard['compatible_nutrient_codes'] ?? [];
        sort($nutrients);

        return hash('sha256', json_encode([
            'unit_code' => $standard['unit_code'] ?? null,
            'reporting_basis' => $standard['reporting_basis'] ?? null,
            'test_method' => $standard['test_method'] ?? null,
            'applicability' => $standard['applicability'] ?? [],
            'classification_ranges' => array_map(static fn (array $range): array => [$range['status'] ?? null,
                $range['min_operator'] ?? null, $number($range['min_value'] ?? null), $range['max_operator'] ?? null, $number($range['max_value'] ?? null)],
                $standard['classification_ranges'] ?? []),
            'compatible_nutrient_codes' => $nutrients,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * A retired standard (config/soil_test_standards_archive.php): readable for references saved
     * before the parameter-keyed configuration, never used to classify.
     *
     * @return array<string, mixed>|null
     */
    public static function retiredStandard(string $code): ?array
    {
        $standard = config('soil_test_standards_archive.standards', [])[$code] ?? null;

        return is_array($standard) ? $standard : null;
    }

    /** Whether a retired standard means exactly what its parameter's current standard means. */
    public static function isEquivalentToCurrent(string $retiredCode): bool
    {
        $retired = self::retiredStandard($retiredCode);
        $current = self::standard((string) ($retired['parameter_code'] ?? ''));

        return $retired !== null && $current !== null && self::fingerprint($retired) === self::fingerprint($current);
    }

    /**
     * Whether a configured definition is complete: its key is a soil test parameter; its unit, basis
     * and method are ones the registries allow; its source resolves; its ranges are ordered without
     * overlap. A gap between published ranges is allowed: a value there stays unclassified.
     *
     * @param  array<string, mixed>  $standard
     */
    public static function isValid(string $code, array $standard): bool
    {
        return self::hasValidShape($code, $standard) && self::fitsRegistry($code, $standard) && self::hasValidRanges($code, $standard);
    }

    /**
     * The first field that does not match: unit, then basis, then method. Null when all match.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $standard
     */
    private static function mismatch(array $result, array $standard): ?string
    {
        foreach (['unit' => 'unit_code', 'basis' => 'reporting_basis', 'method' => 'test_method'] as $name => $field) {
            if (($result[$field] ?? null) === null) {
                return "{$name}_unknown";
            }
            $matches = $field === 'test_method' ? self::isMethod($result[$field], $standard[$field]) : $result[$field] === $standard[$field];
            if (! $matches) {
                return "{$name}_mismatch";
            }
        }

        return null;
    }

    /** The reported method is the standard's method: its code or one of its approved aliases, ignoring case and spacing. */
    private static function isMethod(string $reported, string $method): bool
    {
        $names = array_map(mb_strtolower(...), [$method, ...config('soil_test_standards.method_aliases', [])[$method] ?? []]);

        return in_array(mb_strtolower(SoilTestParameters::clean($reported)), $names, true);
    }

    /**
     * `not_applicable` when a restriction is known not to hold; `applicability_unknown` when the
     * soil reaction it needs is not known from the same sample; null when every restriction holds.
     *
     * @param  array<string, mixed>  $restrictions
     * @param  array<string, mixed>  $crop
     * @param  list<array<string, mixed>>  $sample
     */
    private static function applicabilityReason(array $restrictions, array $crop, array $sample): ?string
    {
        foreach (self::CROP_RESTRICTIONS as $restriction => $field) {
            if (($restrictions[$restriction] ?? []) !== [] && ! in_array($crop[$field] ?? null, $restrictions[$restriction], true)) {
                return 'not_applicable';
            }
        }
        if (($restrictions['region_ids'] ?? []) !== [] && array_intersect($restrictions['region_ids'], $crop['region_ids'] ?? []) === []) {
            return 'not_applicable';
        }
        if (isset($restrictions['soil_reaction'])) {
            $reaction = self::soilReaction($crop, $sample);
            if ($reaction === null) {
                return 'applicability_unknown';
            }
            if ($reaction !== $restrictions['soil_reaction']) {
                return 'not_applicable';
            }
        }

        return null;
    }

    /**
     * The sample's soil reaction from its confirmed pH, classified by the approved soil_ph standard;
     * null when the pH is not tested, not confirmed or not classified.
     *
     * @param  array<string, mixed>  $crop
     * @param  list<array<string, mixed>>  $sample
     */
    private static function soilReaction(array $crop, array $sample): ?string
    {
        foreach ($sample as $other) {
            if ($other['parameter_code'] === 'soil_ph' && ($other['confirmed'] ?? false) === true) {
                // The pH is rated without the sample, so a restriction can never depend on itself.
                $status = self::classify($other, $crop)['status'];
                foreach (self::SOIL_REACTIONS as $reaction => $statuses) {
                    if (in_array($status, $statuses, true)) {
                        return $reaction;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $standard
     * @return array{state: string, status: ?string, standard_code: ?string, reason: ?string}
     */
    private static function rate(array $result, string $code, array $standard): array
    {
        $qualifier = $result['qualifier'] ?? null;
        if ($result['numeric_value'] === null) {
            return self::unclassified('no_number', $code);
        }
        if (! isset(self::INTERVALS[$qualifier])) {
            return self::unclassified('approximate', $code);
        }
        foreach ($standard['classification_ranges'] as $range) {
            if (self::rangeHolds($range, BigDecimal::of((string) $result['numeric_value']), self::INTERVALS[$qualifier])) {
                return ['state' => self::CLASSIFIED, 'status' => $range['status'], 'standard_code' => $code, 'reason' => null];
            }
        }

        return self::unclassified($qualifier === 'eq' ? 'outside_ranges' : 'crosses_boundary', $code);
    }

    /**
     * Whether every value the reported number may stand for lies inside the range.
     *
     * @param  array{min_value: int|float|string|null, min_operator: ?string, max_value: int|float|string|null, max_operator: ?string}  $range
     * @param  array{0: string, 1: string}  $interval
     */
    private static function rangeHolds(array $range, BigDecimal $value, array $interval): bool
    {
        [$lower, $upper] = $interval;
        // Results are never negative, so "< 0.1" stands for 0 up to 0.1.
        $low = $lower === 'zero' ? BigDecimal::zero() : $value;
        $lowIncluded = $lower !== 'open';
        if ($range['min_value'] !== null) {
            $comparison = $low->compareTo((string) $range['min_value']);
            if ($comparison < 0 || ($comparison === 0 && $range['min_operator'] === '>' && $lowIncluded)) {
                return false;
            }
        }
        if ($range['max_value'] === null) {
            return true;
        }
        if ($upper === 'unbounded') {
            return false;
        }
        $comparison = $value->compareTo((string) $range['max_value']);

        return $comparison < 0 || ($comparison === 0 && ($range['max_operator'] === '<=' || $upper === 'open'));
    }

    /** @return array{state: string, status: null, standard_code: ?string, reason: string} */
    private static function unclassified(string $reason, ?string $standardCode = null): array
    {
        return ['state' => self::UNCLASSIFIED, 'status' => null, 'standard_code' => $standardCode, 'reason' => $reason];
    }

    /**
     * The definition carries only known keys, no parameter_code (the key is the parameter), and a
     * method of the method registry (`method_aliases`). Statuses are snake_case codes that fit the
     * stored soil_status column.
     *
     * @param  array<string, mixed>  $standard
     */
    private static function hasValidShape(string $code, array $standard): bool
    {
        if (! in_array($code, SoilTestParameters::codes(), true)
            || array_diff(array_keys($standard), ['compatible_nutrient_codes', 'unit_code', 'reporting_basis', 'test_method',
                'source', 'source_reference', 'review_notes', 'labels', 'is_verified', 'is_active', 'classification_ranges', 'applicability']) !== []) {
            return false;
        }
        $rules = [
            'compatible_nutrient_codes' => ['present', 'array', 'list'],
            'compatible_nutrient_codes.*' => ['required', Rule::in(FertilizerRecommendationNutrient::doseCodes()), 'distinct'],
            'unit_code' => ['required', Rule::in(config('soil_test.units'))],
            'reporting_basis' => ['required', 'string', 'max:20'],
            'test_method' => ['required', 'string', 'max:150', Rule::in(array_keys(config('soil_test_standards.method_aliases', [])))],
            'source' => ['required', Rule::in(array_keys(config('soil_test_standards.sources', [])))],
            'source_reference' => ['required', 'string', 'max:1000'],
            'review_notes' => ['sometimes', 'required', 'string', 'max:2000'],
            'labels' => ['sometimes', 'array'], 'labels.en' => ['required_with:labels', 'string', 'max:200'],
            'labels.*' => ['required', 'string', 'max:200'],
            'is_verified' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'],
            'classification_ranges' => ['required', 'array', 'list', 'min:1'],
            'classification_ranges.*' => ['required', 'array:status,min_value,max_value,min_operator,max_operator'],
            'classification_ranges.*.status' => ['required', 'string', 'max:30', 'regex:/\A[a-z][a-z_]*\z/', 'distinct'],
            'classification_ranges.*.min_value' => ['present', 'nullable', 'numeric'],
            'classification_ranges.*.max_value' => ['present', 'nullable', 'numeric'],
            'classification_ranges.*.min_operator' => ['present', 'nullable', Rule::in(['>', '>='])],
            'classification_ranges.*.max_operator' => ['present', 'nullable', Rule::in(['<', '<='])],
            'applicability' => ['sometimes', 'array:crop_ids,crop_variety_ids,season_ids,region_ids,irrigation_conditions,soil_reaction'],
            'applicability.irrigation_conditions' => ['sometimes', 'array', 'list'],
            'applicability.irrigation_conditions.*' => ['required', Rule::in(FertilizerRecommendation::IRRIGATION_CONDITIONS), 'distinct'],
            'applicability.soil_reaction' => ['sometimes', Rule::in(array_keys(self::SOIL_REACTIONS))],
        ];
        foreach (['crop_ids', 'crop_variety_ids', 'season_ids', 'region_ids'] as $field) {
            $rules["applicability.$field"] = ['sometimes', 'array', 'list'];
            $rules["applicability.$field.*"] = ['required', 'integer', 'min:1', 'distinct'];
        }
        if (Validator::make($standard, $rules)->fails()) {
            return false;
        }

        return ! Validator::make(config('soil_test_standards.sources.'.$standard['source'], []), [
            'title' => ['required', 'string'], 'url' => ['required', 'url:http,https'],
        ])->fails();
    }

    /**
     * The unit and reporting basis are ones the parameter registry (config/soil_test.php) allows.
     *
     * @param  array<string, mixed>  $standard
     */
    private static function fitsRegistry(string $code, array $standard): bool
    {
        $parameter = config('soil_test.parameters.'.$code);

        return in_array($standard['unit_code'], $parameter['units'], true)
            && in_array($standard['reporting_basis'], $parameter['standard_bases'] ?? [], true);
    }

    /**
     * Ranges start at zero, never overlap, never run below zero and reach the parameter's largest
     * value (SRS CL-04). A gap between two ranges is allowed: the source publishes it (pH 5.5–5.6).
     *
     * @param  array<string, mixed>  $standard
     */
    private static function hasValidRanges(string $code, array $standard): bool
    {
        $ranges = $standard['classification_ranges'];
        foreach ($ranges as $range) {
            if (($range['min_value'] === null) !== ($range['min_operator'] === null)
                || ($range['max_value'] === null) !== ($range['max_operator'] === null)) {
                return false;
            }
            foreach (['min_value', 'max_value'] as $bound) {
                if ($range[$bound] !== null && (! is_finite((float) $range[$bound]) || self::decimal($range[$bound])->isLessThan(0))) {
                    return false;
                }
            }
        }
        usort($ranges, static function (array $left, array $right): int {
            if ($left['min_value'] === null || $right['min_value'] === null) {
                return $left['min_value'] === $right['min_value'] ? 0 : ($left['min_value'] === null ? -1 : 1);
            }

            return self::decimal($left['min_value'])->compareTo(self::decimal($right['min_value']));
        });
        foreach ($ranges as $index => $range) {
            if ($range['min_value'] !== null && $range['max_value'] !== null) {
                $comparison = self::decimal($range['min_value'])->compareTo(self::decimal($range['max_value']));
                if ($comparison > 0 || ($comparison === 0 && ($range['min_operator'] !== '>=' || $range['max_operator'] !== '<='))) {
                    return false;
                }
            }
            if ($index > 0) {
                $previous = $ranges[$index - 1];
                if ($previous['max_value'] === null || $range['min_value'] === null) {
                    return false;
                }
                $comparison = self::decimal($previous['max_value'])->compareTo(self::decimal($range['min_value']));
                // Overlap: the previous range ends after this one starts, or both own the shared boundary.
                if ($comparison > 0 || ($comparison === 0 && $previous['max_operator'] === '<=' && $range['min_operator'] === '>=')) {
                    return false;
                }
            }
        }

        $first = $ranges[0];
        $last = $ranges[array_key_last($ranges)];
        $maximum = self::decimal(config('soil_test.parameters.'.$code.'.max') ?? ($standard['unit_code'] === 'percent' ? 100 : config('soil_test.max_value')));
        if ($first['min_value'] !== null && (! self::decimal($first['min_value'])->isZero() || $first['min_operator'] !== '>=')) {
            return false;
        }

        return $last['max_value'] === null || (self::decimal($last['max_value'])->isGreaterThan($maximum)
            || (self::decimal($last['max_value'])->isEqualTo($maximum) && $last['max_operator'] === '<='));
    }

    /** A configured number as an exact decimal; a float is cast to its string form first, as Brick requires. */
    private static function decimal(int|float|string $value): BigDecimal
    {
        return BigDecimal::of((string) $value);
    }
}
