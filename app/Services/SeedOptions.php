<?php

namespace App\Services;

use App\Models\Seed;

class SeedOptions
{
    public const MATERIALS = ['seed', 'seedling', 'sapling', 'grafted_sapling', 'tissue_culture_plant', 'cutting',
        'rooted_cutting', 'sucker', 'runner', 'slip', 'vine_cutting', 'tuber', 'bulb', 'corm', 'clove', 'rhizome', 'sett', 'spawn'];

    public const WEIGHT_MATERIALS = ['seed', 'tuber', 'bulb', 'corm', 'clove', 'rhizome', 'sett'];

    public const TREATMENTS = ['untreated', 'treated', 'unknown'];

    public const UNITS = ['g', 'kg', 'quintal', 'count'];

    /** Issues that stop the Seed Calculator from using a seed. `viability_missing` is only a warning. */
    public const CALCULATOR_BLOCKING_ISSUES = ['inactive', 'crop_unpublished', 'weight_missing'];

    public static function basis(string $material): string
    {
        return in_array($material, self::WEIGHT_MATERIALS, true) ? 'weight' : 'count';
    }

    /** @return list<string> */
    public static function units(string $material): array
    {
        return array_values(array_intersect(self::basis($material) === 'weight' ? ['g', 'kg', 'quintal'] : ['count'],
            array_keys(config('farm_crops.quantity_units'))));
    }

    public static function viabilityKey(string $material): ?string
    {
        return match (true) {
            $material === 'seed' => 'germination',
            $material === 'spawn' => null,
            in_array($material, self::WEIGHT_MATERIALS, true) => 'sprouting',
            default => 'survival',
        };
    }

    /** @return array<string, mixed> */
    public static function labels(string $material, ?string $treatment, string $unit): array
    {
        $viability = self::viabilityKey($material);

        return ['material_type_label' => __('seeds.materials.'.$material),
            'treatment_status_label' => $treatment === null ? null : __('seeds.treatments.'.$treatment),
            'default_unit_label' => __('seeds.units.'.$unit), 'quantity_basis' => self::basis($material),
            'viability_label' => $viability === null ? null : __('seeds.viability.'.$viability)];
    }

    /** @return array<string, mixed> */
    public static function options(): array
    {
        $list = static fn (array $values, string $group): array => array_map(static fn (string $code): array => [
            'value' => $code, 'label' => __("seeds.$group.$code"),
            'labels' => ['en' => __("seeds.$group.$code", [], 'en'), 'hi' => __("seeds.$group.$code", [], 'hi')],
        ], $values);
        $materials = $list(self::MATERIALS, 'materials');
        foreach ($materials as &$material) {
            $code = $material['value'];
            $material += ['quantity_basis' => self::basis($code), 'default_unit_code' => self::basis($code) === 'weight' ? 'kg' : 'count',
                'unit_codes' => self::units($code), 'viability_label' => self::labels($code, null, 'count')['viability_label'],
                'establishment_types' => match (true) {
                    $code === 'seed' => ['direct_sowing', 'transplanting'],
                    $code === 'spawn' => ['other'],
                    in_array($code, ['seedling', 'sapling', 'grafted_sapling', 'tissue_culture_plant'], true) => ['transplanting'],
                    default => ['vegetative_planting'],
                }];
        }
        unset($material);

        return ['material_types' => $materials, 'treatment_statuses' => $list(self::TREATMENTS, 'treatments'),
            'quantity_units' => array_map(static fn (array $unit): array => [...$unit, 'quantity_basis' => $unit['value'] === 'count' ? 'count' : 'weight'], $list(self::UNITS, 'units')),
            'supported_locales' => config('languages.supported'), 'default_locale' => config('languages.default')];
    }

    /**
     * Whether the Seed Calculator can use this seed. $cropPublished is the crop half of Seed::scopePublished().
     *
     * @return array{calculator_ready: bool, calculator_issues: list<string>, calculator_issue_labels: object}
     */
    public static function calculatorReadiness(Seed $seed, bool $cropPublished): array
    {
        $weight = self::basis($seed->material_type) === 'weight';
        $issues = array_keys(array_filter([
            'inactive' => ! $seed->is_active,
            'crop_unpublished' => ! $cropPublished,
            'weight_missing' => $weight && $seed->thousand_unit_weight_g === null,
            'viability_missing' => $weight && $seed->germination_reference_pct === null,
        ]));

        return ['calculator_ready' => array_intersect($issues, self::CALCULATOR_BLOCKING_ISSUES) === [],
            'calculator_issues' => $issues,
            'calculator_issue_labels' => (object) array_combine($issues, array_map(fn (string $code): string => __('seeds.calculator_issues.'.$code), $issues))];
    }
}
