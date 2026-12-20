<?php

namespace App\Services\SoilTest;

use App\Models\SoilTestResult;
use App\Models\SoilTestStandard;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;

/**
 * The Soil Test parameter registry (config/soil_test.php + lang/{en,hi}/soil_test.php): the 12 lab
 * parameters, their units and reporting bases, how a reported value is read, and its validation.
 * It stores what the report says; it never rates, converts or recommends.
 *
 * The validation rules live here because they use the same registry as the dialog options;
 * StoreSoilTestRequest and UpdateSoilTestResultsRequest both use them. Config decides which units and
 * bases are allowed. The soil test standards only order them and set the default unit.
 */
final class SoilTestParameters
{
    /** Comparison signs a report may put before a number, and the stored qualifier. */
    private const SIGNS = ['<=' => 'lte', '≤' => 'lte', '>=' => 'gte', '≥' => 'gte', '<' => 'lt', '>' => 'gt', '~' => 'approx', '≈' => 'approx'];

    /** Words a lab writes for a result without a number. They are stored as text, never as 0. */
    public const QUALITATIVE = ['trace', 'not detected', 'nd', 'bdl', 'below detection limit'];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(config('soil_test.parameters'));
    }

    public static function isPrimary(string $code): bool
    {
        return config("soil_test.parameters.$code.group") === 'primary';
    }

    /** pH has no unit: it is stored as `unitless` and the farmer never picks one. */
    public static function isUnitless(string $code): bool
    {
        return self::units($code) === ['unitless'];
    }

    /** @return list<string> the allowed unit codes, in config order */
    private static function units(string $code): array
    {
        return config("soil_test.parameters.$code.units", []);
    }

    /** @return list<string> the bases a lab may state, then the bases the standards use (config/soil_test.php) */
    private static function basisOptions(string $code): array
    {
        return array_values(array_unique([...config("soil_test.parameters.$code.lab_bases", []), ...config("soil_test.parameters.$code.standard_bases", [])]));
    }

    /**
     * The test methods of all the parameter's standards, verified or not, active or not, to choose
     * from: so the lab's method is recorded before its standard is approved. A report may still
     * name another method as free text.
     *
     * @return list<string>
     */
    private static function methodOptions(string $code): array
    {
        return self::standards()->where('parameter_code', $code)
            ->pluck('test_method')->filter()->unique()->values()->all();
    }

    /**
     * The statuses a soil-test rule may compare with, per parameter in registry order: all statuses
     * of the parameter's verified and active standards.
     *
     * @return array<string, list<string>>
     */
    public static function ruleStatuses(): array
    {
        $approved = self::standards()->filter(fn (SoilTestStandard $standard): bool => $standard->is_verified && $standard->is_active);
        $statuses = [];
        foreach (self::codes() as $code) {
            $ranges = $approved->where('parameter_code', $code)->flatMap(fn (SoilTestStandard $standard): Collection => $standard->ranges);
            if ($ranges->isNotEmpty()) {
                $statuses[$code] = $ranges->pluck('status_code')->unique()->values()->all();
            }
        }

        return $statuses;
    }

    /** @return Collection<int, SoilTestStandard> every standard with its ranges and states, read once per request */
    private static function standards(): Collection
    {
        return once(fn (): Collection => SoilTestStandard::query()->with(['ranges', 'regions:id'])->orderBy('id')->get());
    }

    /**
     * The standard that sets the default unit and comes first in the options: the state's approved
     * one, else the approved All India one, else any All India one, as a default needs no approval.
     *
     * @param  Collection<int, SoilTestStandard>  $standards  one parameter's standards, lowest id first
     */
    private static function reference(Collection $standards, ?int $stateId): ?SoilTestStandard
    {
        return self::approvedTier($standards, $stateId)->first() ?? $standards->firstWhere('region_scope', 'all');
    }

    /**
     * The approved standards of the first tier that has any: the state's, else All India's, lowest id
     * first. The Soil Report rates a value only against these, never against an unapproved one.
     *
     * @param  Collection<int, SoilTestStandard>  $standards  one parameter's standards, lowest id first
     * @return Collection<int, SoilTestStandard>
     */
    private static function approvedTier(Collection $standards, ?int $stateId): Collection
    {
        $approved = $standards->filter(fn (SoilTestStandard $standard): bool => $standard->is_verified && $standard->is_active);
        $ofState = $stateId === null ? collect() : $approved->filter(fn (SoilTestStandard $standard): bool => $standard->region_scope === 'specific'
            && $standard->regions->contains('id', $stateId));

        return ($ofState->isNotEmpty() ? $ofState : $approved->where('region_scope', 'all'))->values();
    }

    /**
     * The parameter's approved standards for rating a value in the state (Soil Test options order).
     *
     * @return Collection<int, SoilTestStandard>
     */
    public static function ratingStandards(string $code, ?int $stateId): Collection
    {
        return self::approvedTier(self::standards()->where('parameter_code', $code)->values(), $stateId);
    }

    /** One standard by its code, with its ranges, from the same per-request list. */
    public static function standard(string $standardCode): ?SoilTestStandard
    {
        return self::standards()->firstWhere('code', $standardCode);
    }

    /**
     * The same codes, reordered: the reference standard's, then those any standard uses, then the rest.
     *
     * @param  list<string>  $codes
     * @param  Collection<int, string|null>  $used  the codes the parameter's standards use
     * @param  Closure(string): string  $label
     * @return list<array{code: string, label: string, has_standard: bool}>
     */
    private static function options(array $codes, Collection $used, ?string $reference, Closure $label): array
    {
        return collect($codes)
            ->sortBy(fn (string $code): int => match (true) {
                $code === $reference => 0,
                $used->contains($code) => 1,
                default => 2,
            })
            ->map(fn (string $code): array => ['code' => $code, 'label' => $label($code), 'has_standard' => $used->contains($code)])
            ->values()->all();
    }

    private static function unitLabel(?string $unit, ?string $locale = null): ?string
    {
        return $unit === null ? null : __("soil_test.units.$unit", [], $locale);
    }

    /**
     * The registry for the dialog, in registry order. Labels are in the request language, with the
     * other language beside them (`other_*`), as the cards show both. The standards of the state
     * (All India without one) order the options and set the default unit. No basis or method is
     * preselected: it would be saved on reports where the lab never wrote it.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(?int $stateId = null): array
    {
        return array_map(fn (string $code): array => self::definition($code, $stateId), self::codes());
    }

    /** @return array<string, mixed> */
    private static function definition(string $code, ?int $stateId): array
    {
        $other = SoilAssessmentOptions::otherLocale();
        $standards = self::standards()->where('parameter_code', $code);
        $reference = self::reference($standards, $stateId);
        $units = self::isUnitless($code) ? [] : self::units($code);

        return [
            'code' => $code,
            'label' => __("soil_test.parameters.$code.label"),
            'other_label' => __("soil_test.parameters.$code.label", [], $other),
            'short_label' => __("soil_test.parameters.$code.short"),
            'other_short_label' => __("soil_test.parameters.$code.short", [], $other),
            'group' => config("soil_test.parameters.$code.group"),
            'icon' => config("soil_test.parameters.$code.icon"),
            'symbol' => config("soil_test.parameters.$code.symbol"),
            'unitless' => self::isUnitless($code),
            'units' => self::options($units, $standards->pluck('unit_code'), $reference?->unit_code, fn (string $unit): string => self::unitLabel($unit)),
            'default_unit' => in_array($reference?->unit_code, $units, true) ? $reference->unit_code : ($units[0] ?? null),
            'basis_options' => self::options(self::basisOptions($code), $standards->pluck('reporting_basis'), $reference?->reporting_basis,
                fn (string $basis): string => __("soil_test.basis.$basis")),
            'method_options' => self::options(self::methodOptions($code), $standards->pluck('test_method'), $reference?->test_method,
                fn (string $method): string => Lang::has("soil_test.methods.$method") ? __("soil_test.methods.$method") : $method),
            'max' => self::max($code, null),
            'max_decimals' => (int) config('soil_test.max_decimals'),
        ];
    }

    /**
     * Reads a value the way a report writes it: a number with an optional sign ("7.4", "< 0.1",
     * ">=100", "~5") or a qualitative word ("Trace", "Not detected", "ND", "BDL").
     *
     * @return array{numeric_value: ?string, qualifier: ?string}|null null when it is neither
     */
    public static function parse(string $reported): ?array
    {
        $text = self::clean($reported);
        if (in_array(mb_strtolower($text), self::QUALITATIVE, true)) {
            return ['numeric_value' => null, 'qualifier' => null];
        }
        if (preg_match('/^(<=|>=|≤|≥|<|>|~|≈)?\s*(\d+(?:\.\d+)?|\.\d+)$/u', $text, $match) !== 1) {
            return null;
        }

        return ['numeric_value' => $match[2], 'qualifier' => self::SIGNS[$match[1]] ?? 'eq'];
    }

    /** The reported text as saved: trimmed, with single spaces. */
    public static function clean(string $reported): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $reported));
    }

    /** The largest value allowed: the parameter's own limit (pH 14), 100 for a percentage, else the general limit. */
    public static function max(string $code, ?string $unit): int|float
    {
        return config("soil_test.parameters.$code.max") ?? ($unit === 'percent' ? 100 : config('soil_test.max_value'));
    }

    /**
     * Rules for the results of one request, keyed by parameter code (`results.nitrogen.reported_value`).
     * Only submitted parameters are checked. With `$removable`, `{"remove": true}` deletes that result.
     *
     * @param  array<string, mixed>  $results
     * @return array<string, mixed>
     */
    public static function rules(array $results, bool $removable): array
    {
        $fields = ['reported_value', 'unit_code', 'reporting_basis', 'test_method', ...($removable ? ['remove'] : [])];
        $rules = ['results' => ['array', 'array:'.implode(',', self::codes())]];
        foreach (array_intersect(array_keys($results), self::codes()) as $code) {
            $key = "results.$code";
            $rules[$key] = ['array', 'array:'.implode(',', $fields)];
            if ($removable && filter_var($results[$code]['remove'] ?? false, FILTER_VALIDATE_BOOL)) {
                $rules["$key.remove"] = ['accepted'];

                continue;
            }
            $unit = $results[$code]['unit_code'] ?? null;
            $rules["$key.reported_value"] = ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail) use ($code, $unit): void {
                $error = self::valueError($code, (string) $value, is_string($unit) ? $unit : null);
                if ($error !== null) {
                    $fail($error);
                }
            }];
            $rules["$key.unit_code"] = ['nullable', 'string', Rule::in(self::units($code))];
            $rules["$key.reporting_basis"] = self::basisOptions($code) === [] ? ['prohibited'] : ['nullable', 'string', Rule::in(self::basisOptions($code))];
            $rules["$key.test_method"] = ['nullable', 'string', 'max:150'];
            if ($removable) {
                $rules["$key.remove"] = ['sometimes', 'declined'];
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'results.array' => __('soil_test.validation.parameter_invalid'),
            'results.*.array' => __('soil_test.validation.parameter_invalid'),
            'results.*.reported_value.required' => __('soil_test.validation.value_required'),
            'results.*.reported_value.string' => __('soil_test.validation.value_invalid'),
            'results.*.reported_value.max' => __('soil_test.validation.value_max', ['max' => 100]),
            'results.*.unit_code' => __('soil_test.validation.unit_invalid'),
            'results.*.reporting_basis' => __('soil_test.validation.basis_invalid'),
            'results.*.test_method' => __('soil_test.validation.method_max', ['max' => 150]),
        ];
    }

    /** Why a reported value is not accepted, or null when it is. */
    private static function valueError(string $code, string $reported, ?string $unit): ?string
    {
        $parsed = self::parse($reported);
        if ($parsed === null) {
            return __('soil_test.validation.value_invalid');
        }
        $number = $parsed['numeric_value'];
        if ($number === null) {
            return null;
        }
        $decimals = (int) config('soil_test.max_decimals');
        if (strlen((string) strrchr($number, '.')) - 1 > $decimals) {
            return __('soil_test.validation.value_decimals', ['max' => $decimals]);
        }
        $max = self::max($code, $unit);

        return (float) $number > $max ? __('soil_test.validation.value_range', ['min' => 0, 'max' => $max]) : null;
    }

    /**
     * One result for display: labels in both languages, the value exactly as reported, its unit and
     * basis. No rating or conversion.
     *
     * @return array<string, mixed>
     */
    public static function present(SoilTestResult $result): array
    {
        $code = $result->parameter_code;
        $other = SoilAssessmentOptions::otherLocale();

        return [
            'code' => $code,
            'label' => __("soil_test.parameters.$code.label"),
            'other_label' => __("soil_test.parameters.$code.label", [], $other),
            'short_label' => __("soil_test.parameters.$code.short"),
            'other_short_label' => __("soil_test.parameters.$code.short", [], $other),
            'group' => config("soil_test.parameters.$code.group"),
            'reported_value' => $result->reported_value,
            'display_value' => $result->reported_value,
            'numeric_value' => $result->numeric_value,
            'qualifier' => $result->qualifier,
            'unit_code' => $result->unit_code,
            // pH has no unit to show.
            'unit_label' => $result->unit_code === 'unitless' ? null : self::unitLabel($result->unit_code),
            'reporting_basis' => $result->reporting_basis,
            'basis_label' => $result->reporting_basis === null ? null : __("soil_test.basis.{$result->reporting_basis}"),
            'test_method' => $result->test_method,
        ];
    }
}
