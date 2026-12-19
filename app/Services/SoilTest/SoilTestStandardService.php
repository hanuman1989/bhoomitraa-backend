<?php

namespace App\Services\SoilTest;

use App\Models\Region;
use App\Models\SoilTestStandard;
use App\Models\SoilTestStandardRange;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Saves soil test standards and changes their approval. A standard, its ranges, regions and
 * nutrients are written together in one transaction. A scientific change (unit, basis, method,
 * regions, nutrients or ranges) makes the standard unverified and inactive again; notes and the
 * knowledge source do not.
 */
final class SoilTestStandardService
{
    /** The fields an update may change; `parameter_code` and `code` never change. */
    private const EDITABLE_FIELDS = ['unit_code', 'reporting_basis', 'test_method', 'region_scope', 'knowledge_source_id', 'review_notes'];

    /** The fields whose change makes a standard unverified and inactive; the admin form reads them from `/options`. */
    public const SCIENTIFIC_FIELDS = ['unit_code', 'reporting_basis', 'test_method', 'region_scope', 'region_ids', 'nutrient_codes', 'ranges'];

    /**
     * @param  array<string, mixed>  $input  validated by StoreSoilTestStandardRequest
     */
    public function create(array $input): SoilTestStandard
    {
        $standard = DB::transaction(function () use ($input): SoilTestStandard {
            $standard = new SoilTestStandard(Arr::only($input, ['parameter_code', ...self::EDITABLE_FIELDS]));
            $standard->code = $this->newCode($standard, $input['region_ids']);
            $standard->save();
            $this->writeRelations($standard, $input);

            return $standard;
        });
        Once::flush();

        return $standard;
    }

    /**
     * @param  array<string, mixed>  $input  validated by UpdateSoilTestStandardRequest; the parameter never changes
     */
    public function update(SoilTestStandard $standard, array $input): SoilTestStandard
    {
        $standard = DB::transaction(function () use ($standard, $input): SoilTestStandard {
            $record = $this->lock($standard);
            $before = $this->scientificData($record);
            $record->fill(Arr::only($input, self::EDITABLE_FIELDS))->save();
            $this->writeRelations($record, $input);
            if ($this->scientificData($record) !== $before) {
                $record->forceFill(['is_verified' => false, 'is_active' => false])->save();
            }

            return $record;
        });
        Once::flush();

        return $standard;
    }

    /** Needs a test method and at least one range, with no overlap. */
    public function verify(SoilTestStandard $standard): SoilTestStandard
    {
        return $this->change($standard, function (SoilTestStandard $record): void {
            $errors = $record->test_method === null ? ['test_method' => __('soil_test_standards.validation.method_required')] : [];
            $ranges = $record->ranges->map(fn (SoilTestStandardRange $range): array => $range->definition())->all();
            if ($ranges === []) {
                $errors['ranges'] = __('soil_test_standards.validation.ranges_required');
            }
            self::fail([...$errors, ...$this->rangeErrors($ranges)]);
            $record->is_verified = true;
        });
    }

    /** An unverified standard cannot stay active. */
    public function unverify(SoilTestStandard $standard): SoilTestStandard
    {
        return $this->change($standard, function (SoilTestStandard $record): void {
            $record->is_verified = false;
            $record->is_active = false;
        });
    }

    /** Needs verification, and no other active standard for the same parameter, method and region. */
    public function activate(SoilTestStandard $standard): SoilTestStandard
    {
        return $this->change($standard, function (SoilTestStandard $record): void {
            if (! $record->is_verified) {
                self::fail(['is_active' => __('soil_test_standards.validation.verification_required')]);
            }
            $conflict = $this->activeConflict($record, lock: true);
            if ($conflict !== null) {
                self::fail(['is_active' => __('soil_test_standards.validation.active_conflict', ['code' => $conflict->code])]);
            }
            $record->is_active = true;
        });
    }

    public function deactivate(SoilTestStandard $standard): SoilTestStandard
    {
        return $this->change($standard, function (SoilTestStandard $record): void {
            $record->is_active = false;
        });
    }

    /** Only an inactive standard that no saved fertilizer recommendation row names. */
    public function delete(SoilTestStandard $standard): void
    {
        DB::transaction(function () use ($standard): void {
            $record = $this->lock($standard);
            if ($record->is_active) {
                self::fail(['is_active' => __('soil_test_standards.validation.delete_active')]);
            }
            if (DB::table('fertilizer_recommendation_nutrients')->where('soil_test_standard_code', $record->code)->exists()) {
                self::fail(['code' => __('soil_test_standards.validation.delete_referenced')]);
            }
            $record->delete();
        });
        Once::flush();
    }

    /**
     * Field errors of a standard's ranges: each range needs a bound, its minimum below its maximum
     * (equal only when both are inclusive), and no two ranges may share a value. A gap is allowed.
     *
     * @param  list<array{min_value: int|float|string|null, min_operator: ?string, max_value: int|float|string|null, max_operator: ?string}>  $ranges
     * @return array<string, string>
     */
    public function rangeErrors(array $ranges): array
    {
        $errors = [];
        foreach ($ranges as $index => $range) {
            if ($range['min_value'] === null && $range['max_value'] === null) {
                $errors["ranges.$index.min_value"] = __('soil_test_standards.validation.bound_required');
            } elseif (! $this->isOrdered($range)) {
                $errors["ranges.$index.max_value"] = __('soil_test_standards.validation.min_below_max');
            }
        }
        if ($errors !== []) {
            return $errors;
        }
        foreach ($ranges as $index => $range) {
            foreach (array_slice($ranges, 0, $index) as $earlier => $other) {
                if ($this->overlaps($other, $range)) {
                    $errors["ranges.$index.min_value"] = __('soil_test_standards.validation.overlap', ['row' => $earlier + 1]);
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * Notes for the admin that do not block saving: gaps between ranges, nutrients other than the
     * parameter's own, and an active standard that already covers the same scope.
     *
     * @return list<string>
     */
    public function warnings(SoilTestStandard $standard): array
    {
        $warnings = $this->gapWarnings($standard->ranges->map(fn (SoilTestStandardRange $range): array => $range->definition())->all());
        $ownNutrient = config('soil_test.parameters.'.$standard->parameter_code.'.nutrient_code');
        foreach (array_diff($standard->nutrientCodes(), [$ownNutrient]) as $code) {
            $warnings[] = __('soil_test_standards.warnings.nutrient_mismatch', ['code' => $code, 'expected' => $ownNutrient]);
        }
        $conflict = $standard->is_active ? null : $this->activeConflict($standard);
        if ($conflict !== null) {
            $warnings[] = __('soil_test_standards.warnings.active_scope', ['code' => $conflict->code]);
        }

        return $warnings;
    }

    /** @param array<string, mixed> $input */
    private function writeRelations(SoilTestStandard $standard, array $input): void
    {
        $standard->ranges()->delete();
        foreach (array_values($input['ranges']) as $order => $range) {
            $standard->ranges()->create([...Arr::only($range, ['status_code', 'min_value', 'min_operator', 'max_value', 'max_operator', 'light_override']),
                'sort_order' => $order]);
        }
        $standard->regions()->sync($standard->region_scope === 'all' ? [] : $input['region_ids']);
        $standard->syncNutrientCodes(array_values(array_unique($input['nutrient_codes'])));
        $standard->unsetRelation('ranges')->unsetRelation('regions');
    }

    /**
     * What gives the standard its scientific meaning, normalised so an unchanged save compares equal.
     *
     * @return array<string, mixed>
     */
    private function scientificData(SoilTestStandard $standard): array
    {
        $data = [];
        foreach (self::SCIENTIFIC_FIELDS as $field) {
            $data[$field] = match ($field) {
                'region_ids' => $standard->regions()->pluck('regions.id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all(),
                'nutrient_codes' => $standard->nutrientCodes(),
                'ranges' => $standard->ranges()->get()->map(fn (SoilTestStandardRange $range): array => [...$range->definition(),
                    'light' => $range->light_override])->all(),
                default => $standard->getAttribute($field),
            };
        }

        return $data;
    }

    /**
     * `{parameter}[_{method}]_{region}`: the method only when the parameter allows several; the
     * region `in` (All India), the state's slug, or the first state's slug with `_plus{n}` for n
     * more states (sorted by name). A taken code gets `_2`, `_3`, ...
     *
     * @param  list<int>  $regionIds
     */
    private function newCode(SoilTestStandard $standard, array $regionIds): string
    {
        $parts = [$standard->parameter_code];
        if ($standard->test_method !== null && count(config('soil_test.parameters.'.$standard->parameter_code.'.methods', [])) > 1) {
            $parts[] = $standard->test_method;
        }
        $parts[] = $standard->region_scope === 'all' ? 'in' : $this->regionPart($regionIds);
        $base = Str::limit(implode('_', $parts), 90, '');
        $code = $base;
        for ($suffix = 2; SoilTestStandard::query()->where('code', $code)->exists(); $suffix++) {
            $code = $base.'_'.$suffix;
        }

        return $code;
    }

    /** @param list<int> $regionIds */
    private function regionPart(array $regionIds): string
    {
        $names = Region::query()->with('translations')->findMany($regionIds)
            ->map(fn (Region $region): string => (string) $region->translatedName(config('languages.default')))->sort()->values();
        $first = Str::slug($names->first(), '_');

        return $names->count() === 1 ? $first : $first.'_plus'.($names->count() - 1);
    }

    /**
     * Another active standard for the same parameter and method whose regions overlap: both All
     * India, or both specific with a shared state.
     */
    private function activeConflict(SoilTestStandard $standard, bool $lock = false): ?SoilTestStandard
    {
        $query = SoilTestStandard::query()->where('is_active', true)->whereKeyNot($standard->id)
            ->where('parameter_code', $standard->parameter_code)->where('test_method', $standard->test_method)
            ->where('region_scope', $standard->region_scope);
        if ($standard->region_scope === 'specific') {
            $query->whereHas('regions', fn ($regions) => $regions->whereIn('regions.id', $standard->regions()->pluck('regions.id')));
        }

        return ($lock ? $query->lockForUpdate() : $query)->orderBy('id')->first();
    }

    /** @param callable(SoilTestStandard): void $change */
    private function change(SoilTestStandard $standard, callable $change): SoilTestStandard
    {
        $standard = DB::transaction(function () use ($standard, $change): SoilTestStandard {
            $record = $this->lock($standard);
            $change($record);
            $record->save();

            return $record;
        });
        Once::flush();

        return $standard;
    }

    private function lock(SoilTestStandard $standard): SoilTestStandard
    {
        return SoilTestStandard::query()->lockForUpdate()->findOrFail($standard->id);
    }

    /** @param array<string, string> $errors */
    private static function fail(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages(array_map(fn (string $message): array => [$message], $errors));
        }
    }

    /**
     * "Gap between 5.5 and 5.6" for each pair of neighbouring ranges that leave values between them.
     *
     * @param  list<array<string, mixed>>  $ranges
     * @return list<string>
     */
    private function gapWarnings(array $ranges): array
    {
        usort($ranges, fn (array $first, array $second): int => match (true) {
            $first['min_value'] === null => -1,
            $second['min_value'] === null => 1,
            default => BigDecimal::of((string) $first['min_value'])->compareTo((string) $second['min_value']),
        });
        $warnings = [];
        foreach (array_slice($ranges, 1) as $index => $next) {
            $upper = $this->bound($ranges[$index], 'max');
            $lower = $this->bound($next, 'min');
            if ($upper === null || $lower === null) {
                continue;
            }
            $comparison = $upper[0]->compareTo($lower[0]);
            if ($comparison < 0 || ($comparison === 0 && ! $upper[1] && ! $lower[1])) {
                $warnings[] = __('soil_test_standards.warnings.gap', ['from' => SoilTestStandardRange::number((string) $upper[0]),
                    'to' => SoilTestStandardRange::number((string) $lower[0])]);
            }
        }

        return $warnings;
    }

    /** @param array<string, mixed> $range */
    private function isOrdered(array $range): bool
    {
        $lower = $this->bound($range, 'min');
        $upper = $this->bound($range, 'max');
        if ($lower === null || $upper === null) {
            return true;
        }
        $comparison = $lower[0]->compareTo($upper[0]);

        return $comparison < 0 || ($comparison === 0 && $lower[1] && $upper[1]);
    }

    /**
     * Two ranges share a value: the tighter lower bound lies below the tighter upper bound, or both
     * meet at one value that each includes.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    private function overlaps(array $first, array $second): bool
    {
        $lower = $this->tighter($this->bound($first, 'min'), $this->bound($second, 'min'), 1);
        $upper = $this->tighter($this->bound($first, 'max'), $this->bound($second, 'max'), -1);
        if ($lower === null || $upper === null) {
            return true;
        }
        $comparison = $lower[0]->compareTo($upper[0]);

        return $comparison < 0 || ($comparison === 0 && $lower[1] && $upper[1]);
    }

    /**
     * The tighter of two bounds on the same side: the higher lower bound ($direction 1) or the lower
     * upper bound ($direction -1); at the same value, included only when both include it.
     *
     * @param  array{0: BigDecimal, 1: bool}|null  $first
     * @param  array{0: BigDecimal, 1: bool}|null  $second
     * @return array{0: BigDecimal, 1: bool}|null
     */
    private function tighter(?array $first, ?array $second, int $direction): ?array
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }
        $comparison = $first[0]->compareTo($second[0]) * $direction;
        if ($comparison !== 0) {
            return $comparison > 0 ? $first : $second;
        }

        return [$first[0], $first[1] && $second[1]];
    }

    /**
     * A range's bound as [value, included], or null when the side has no limit.
     *
     * @param  array<string, mixed>  $range
     * @return array{0: BigDecimal, 1: bool}|null
     */
    private function bound(array $range, string $side): ?array
    {
        $value = $range[$side.'_value'] ?? null;

        return $value === null ? null : [BigDecimal::of((string) $value), in_array($range[$side.'_operator'] ?? null, ['>=', '<='], true)];
    }
}
