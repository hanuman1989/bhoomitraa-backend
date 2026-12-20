<?php

namespace App\Services\SoilReport;

use App\Models\SoilTestResult;
use App\Models\SoilTestStandard;
use App\Models\SoilTestStandardRange;
use App\Services\SoilTest\SoilTestParameters;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Rates one confirmed lab value against an approved soil test standard: the state's, else All
 * India's (SoilTestParameters::ratingStandards()). The result's unit, basis and method must fit the
 * standard; nothing is ever converted. The level comes only from the standard's stored ranges.
 *
 * States: `rated` (with the level), `not_comparable` (with a reason), `gap` (between two ranges),
 * `qualitative` (no number, or a bound such as "< 0.1" that spans ranges), `no_standard` and
 * `not_tested`.
 */
final class SoilTestRating
{
    /**
     * @param  SoilTestStandard|null  $standard  rate against this standard only (the fertilizer quantity's standard)
     * @return array{code: string, state: string, reason: ?string, standard_code: ?string, level: ?array{code: string, label: string, light: string, range_label: string}}
     */
    public function rate(string $code, ?SoilTestResult $result, ?int $stateId, ?SoilTestStandard $standard = null): array
    {
        if ($result === null) {
            return self::outcome($code, 'not_tested');
        }
        $standards = $standard === null ? SoilTestParameters::ratingStandards($code, $stateId) : collect([$standard]);
        if ($standards->isEmpty()) {
            return self::outcome($code, 'no_standard');
        }
        $chosen = $this->choose($standards, $result->test_method);
        if (is_string($chosen)) {
            return self::outcome($code, 'not_comparable', $chosen);
        }
        $mismatch = $this->mismatch($chosen, $result);
        if ($mismatch !== null) {
            return self::outcome($code, 'not_comparable', $mismatch, $chosen);
        }
        if ($result->numeric_value === null) {
            return self::outcome($code, 'qualitative', null, $chosen);
        }
        $range = $chosen->ranges->first(fn (SoilTestStandardRange $range): bool => $this->contains($range, $result));
        if ($range === null) {
            return self::outcome($code, in_array($result->qualifier, ['eq', 'approx', null], true) ? 'gap' : 'qualitative', null, $chosen);
        }

        return [...self::outcome($code, 'rated', null, $chosen), 'level' => [
            'code' => $range->status_code, 'label' => __('soil_test.statuses.'.$range->status_code),
            'light' => $range->light(), 'range_label' => $range->label(),
        ]];
    }

    /**
     * The standard whose method fits the result. With one standard a result without a method is
     * compared; with several, the result's method must pick exactly one.
     *
     * @param  Collection<int, SoilTestStandard>  $standards
     */
    private function choose(Collection $standards, ?string $method): SoilTestStandard|string
    {
        if ($method === null || trim($method) === '') {
            return $standards->count() === 1 ? $standards->first() : 'method_missing';
        }

        return $standards->first(fn (SoilTestStandard $standard): bool => $standard->test_method === null
            || self::methodMatches($standard->test_method, $method)) ?? 'method_mismatch';
    }

    /** The same method: its code, its label (en/hi) or a config alias, ignoring case and spacing. */
    private static function methodMatches(string $standardMethod, string $reported): bool
    {
        $normalize = fn (string $text): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
        $names = [$standardMethod, __("soil_test.methods.$standardMethod", [], 'en'), __("soil_test.methods.$standardMethod", [], 'hi'),
            ...config("soil_test.methods.$standardMethod.aliases", [])];

        return in_array($normalize($reported), array_map($normalize, $names), true);
    }

    /** Why the unit or basis does not fit, or null. A missing basis fits; a missing unit does not. */
    private function mismatch(SoilTestStandard $standard, SoilTestResult $result): ?string
    {
        $unit = fn (?string $code): ?string => $code === null ? null : (config("soil_test.report.unit_equivalents.$code") ?? $code);
        $basis = $result->reporting_basis;

        return match (true) {
            $result->unit_code === null => 'unit_missing',
            $unit($result->unit_code) !== $unit($standard->unit_code) => 'unit_mismatch',
            $basis !== null && $basis !== $standard->reporting_basis
                && ! in_array($basis, config("soil_test.report.comparable_bases.{$standard->reporting_basis}", []), true) => 'basis_mismatch',
            default => null,
        };
    }

    /**
     * Whether every value the result allows lies in the range: one number for "7.4" or "~5", from 0
     * up to the number for "< 0.1", from the number up for "> 100". Bounds follow the stored operators.
     */
    private function contains(SoilTestStandardRange $range, SoilTestResult $result): bool
    {
        $value = BigDecimal::of((string) $result->numeric_value);
        [$low, $lowIncluded, $high, $highIncluded] = match ($result->qualifier) {
            'lt' => [BigDecimal::zero(), true, $value, false],
            'lte' => [BigDecimal::zero(), true, $value, true],
            'gt' => [$value, false, null, false],
            'gte' => [$value, true, null, false],
            default => [$value, true, $value, true],
        };
        if ($range->min_value !== null) {
            $min = BigDecimal::of((string) $range->min_value);
            if ($low->isLessThan($min) || ($low->isEqualTo($min) && $lowIncluded && $range->min_operator === '>')) {
                return false;
            }
        }
        if ($range->max_value === null) {
            return true;
        }
        $max = BigDecimal::of((string) $range->max_value);

        return $high !== null && ($high->isLessThan($max) || ($high->isEqualTo($max) && (! $highIncluded || $range->max_operator === '<=')));
    }

    /** @return array{code: string, state: string, reason: ?string, standard_code: ?string, level: null} */
    private static function outcome(string $code, string $state, ?string $reason = null, ?SoilTestStandard $standard = null): array
    {
        return ['code' => $code, 'state' => $state, 'reason' => $reason, 'standard_code' => $standard?->code, 'level' => null];
    }
}
