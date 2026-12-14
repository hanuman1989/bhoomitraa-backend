<?php

namespace App\Services\SoilTest;

use App\Models\SoilTestStandard;
use App\Models\SoilTestStandardRange;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Rates a lab result against the soil test standards in the database (soil_test_standards).
 *
 * Only verified and active standards classify. A standard is chosen for a result by its parameter,
 * then its method (code or an approved alias, config/soil_test.php `methods`), unit and reporting
 * basis, then its region: a standard for the farm's state wins over the All India one. Two
 * candidates at the same level are ambiguous. A missing value is unknown, never a wildcard.
 * Nothing is converted or rounded; a qualified value ("< 0.1") is rated only when its whole
 * possible range falls in one status, and a value in a gap between ranges stays unclassified.
 *
 * The standards are read once per request (`once()`); the save service flushes them after a write.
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

    /** Result field → reason prefix, in the order a standard is matched. */
    private const MATCHED_FIELDS = ['test_method' => 'method', 'unit_code' => 'unit', 'reporting_basis' => 'basis'];

    /** @return Collection<int, SoilTestStandard> every standard with its ranges, regions and nutrients, read once per request */
    public static function standards(): Collection
    {
        return once(function (): Collection {
            $standards = SoilTestStandard::query()->with(['ranges', 'regions:id', 'knowledgeSource:id,title,source_url'])->orderBy('id')->get();
            SoilTestStandard::loadNutrientCodes($standards);

            return $standards;
        });
    }

    /** @return Collection<int, SoilTestStandard> the verified and active standards */
    public static function approvedStandards(): Collection
    {
        return self::standards()->filter(fn (SoilTestStandard $standard): bool => $standard->unavailableReason() === null)->values();
    }

    public static function findByCode(string $code): ?SoilTestStandard
    {
        return self::standards()->firstWhere('code', $code);
    }

    /**
     * Why no standard of a parameter can classify, or null when one can: `no_standard` (none
     * exists), `inactive` (one is verified but none active) or `not_verified`.
     */
    public static function unavailableReason(string $parameterCode): ?string
    {
        $standards = self::standards()->where('parameter_code', $parameterCode);

        return match (true) {
            $standards->isEmpty() => 'no_standard',
            $standards->contains(fn (SoilTestStandard $standard): bool => $standard->unavailableReason() === null) => null,
            $standards->contains('is_verified', true) => 'inactive',
            default => 'not_verified',
        };
    }

    /**
     * The statuses a soil-test rule may compare with, per parameter in registry order: all statuses
     * of the parameter's approved standards.
     *
     * @return array<string, list<string>>
     */
    public static function ruleStatuses(): array
    {
        $statuses = [];
        foreach (SoilTestParameters::codes() as $code) {
            $ranges = self::approvedStandards()->where('parameter_code', $code)->flatMap(fn (SoilTestStandard $standard): Collection => $standard->ranges);
            if ($ranges->isNotEmpty()) {
                $statuses[$code] = $ranges->pluck('status_code')->unique()->values()->all();
            }
        }

        return $statuses;
    }

    /**
     * Rates a confirmed result: the standard is chosen by method, unit, basis and region, then the
     * range holding the value gives the status. `standard_code` names the chosen standard, also when
     * the value could not be rated; `range` is the matched range as the report keeps it.
     *
     * @param  array<string, mixed>  $result  a soil_test_results row as an array
     * @param  array<string, mixed>  $context  `region_ids`: the farm's region chain (village up to country); [] when unknown
     * @return array{state: string, status: ?string, standard_code: ?string, reason: ?string, range: ?array<string, mixed>}
     */
    public static function classify(array $result, array $context = []): array
    {
        $parameterCode = (string) $result['parameter_code'];
        $unavailable = self::unavailableReason($parameterCode);
        if ($unavailable !== null) {
            return self::unclassified($unavailable);
        }
        $candidates = self::approvedStandards()->where('parameter_code', $parameterCode);
        foreach (self::MATCHED_FIELDS as $field => $reason) {
            if (($result[$field] ?? null) === null) {
                return self::unclassified("{$reason}_unknown");
            }
            $candidates = $candidates->filter(fn (SoilTestStandard $standard): bool => self::fieldMatches($field, (string) $result[$field], $standard));
            if ($candidates->isEmpty()) {
                return self::unclassified("{$reason}_mismatch");
            }
        }
        $candidates = self::forRegion($candidates, $context['region_ids'] ?? []);
        if ($candidates->count() !== 1) {
            return self::unclassified($candidates->isEmpty() ? 'not_applicable' : 'ambiguous');
        }

        return self::rate($result, $candidates->first());
    }

    /**
     * The definition a report keeps for a standard it used, so the report keeps its meaning after
     * an admin edits the standard.
     *
     * @return array<string, mixed>|null
     */
    public static function definition(string $standardCode): ?array
    {
        $standard = self::findByCode($standardCode);
        if ($standard === null) {
            return null;
        }

        return [
            ...$standard->only(['parameter_code', 'unit_code', 'reporting_basis', 'test_method', 'region_scope']),
            'source_title' => $standard->knowledgeSource?->title,
            'source_reference' => $standard->knowledgeSource?->source_url,
            'classification_ranges' => $standard->ranges->map(fn (SoilTestStandardRange $range): array => $range->definition())->all(),
        ];
    }

    /** The reported method is the standard's method: its code or one of its aliases, ignoring case and spacing. */
    public static function isMethod(string $reported, ?string $method): bool
    {
        if ($method === null) {
            return false;
        }
        $names = array_map(mb_strtolower(...), [$method, ...config("soil_test.methods.$method.aliases", [])]);

        return in_array(mb_strtolower(SoilTestParameters::clean($reported)), $names, true);
    }

    private static function fieldMatches(string $field, string $reported, SoilTestStandard $standard): bool
    {
        return $field === 'test_method' ? self::isMethod($reported, $standard->test_method) : $reported === $standard->{$field};
    }

    /**
     * The standards for the farm's state when there are any, else the All India ones.
     *
     * @param  Collection<int, SoilTestStandard>  $standards
     * @param  list<int>  $regionIds
     * @return Collection<int, SoilTestStandard>
     */
    private static function forRegion(Collection $standards, array $regionIds): Collection
    {
        $state = $standards->filter(fn (SoilTestStandard $standard): bool => $standard->region_scope === 'specific'
            && array_intersect($standard->regions->modelKeys(), $regionIds) !== []);

        return $state->isNotEmpty() ? $state->values() : $standards->where('region_scope', 'all')->values();
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{state: string, status: ?string, standard_code: ?string, reason: ?string, range: ?array<string, mixed>}
     */
    private static function rate(array $result, SoilTestStandard $standard): array
    {
        $qualifier = $result['qualifier'] ?? null;
        if ($result['numeric_value'] === null) {
            return self::unclassified('no_number', $standard->code);
        }
        if (! isset(self::INTERVALS[$qualifier])) {
            return self::unclassified('approximate', $standard->code);
        }
        $value = BigDecimal::of((string) $result['numeric_value']);
        foreach ($standard->ranges as $range) {
            $definition = $range->definition();
            if (self::rangeHolds($definition, $value, self::INTERVALS[$qualifier])) {
                return ['state' => self::CLASSIFIED, 'status' => $definition['status'], 'standard_code' => $standard->code, 'reason' => null, 'range' => $definition];
            }
        }

        return self::unclassified($qualifier === 'eq' ? 'gap' : 'crosses_boundary', $standard->code);
    }

    /**
     * Whether every value the reported number may stand for lies inside the range.
     *
     * @param  array{min_value: ?string, min_operator: ?string, max_value: ?string, max_operator: ?string}  $range
     * @param  array{0: string, 1: string}  $interval
     */
    private static function rangeHolds(array $range, BigDecimal $value, array $interval): bool
    {
        [$lower, $upper] = $interval;
        // Results are never negative, so "< 0.1" stands for 0 up to 0.1.
        $low = $lower === 'zero' ? BigDecimal::zero() : $value;
        $lowIncluded = $lower !== 'open';
        if ($range['min_value'] !== null) {
            $comparison = $low->compareTo($range['min_value']);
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
        $comparison = $value->compareTo($range['max_value']);

        return $comparison < 0 || ($comparison === 0 && ($range['max_operator'] === '<=' || $upper === 'open'));
    }

    /** @return array{state: string, status: null, standard_code: ?string, reason: string, range: null} */
    private static function unclassified(string $reason, ?string $standardCode = null): array
    {
        return ['state' => self::UNCLASSIFIED, 'status' => null, 'standard_code' => $standardCode, 'reason' => $reason, 'range' => null];
    }
}
