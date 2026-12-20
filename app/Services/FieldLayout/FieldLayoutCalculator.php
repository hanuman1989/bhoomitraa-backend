<?php

namespace App\Services\FieldLayout;

use App\Services\CropFieldLayoutOptions;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use OverflowException;

class FieldLayoutCalculator
{
    public const VERSION = 2;

    /** @param array<string, mixed> $configuration @return array<string, mixed> */
    public function calculate(string $layoutType, array $configuration, ?string $areaSqm): array
    {
        $area = $areaSqm === null ? 0.0 : (float) $areaSqm;
        $areaBased = CropFieldLayoutOptions::isAreaBased($layoutType);
        $usable = (float) ($configuration['usable_area_pct'] ?? 100);
        $effectiveArea = $area * $usable / 100;
        $assumptions = $areaBased && $usable < 100 ? ['usable_area_pct_applied'] : [];
        $warnings = [];
        $values = ['planting_units' => null, 'planting_units_with_extra' => null];
        $status = $areaBased && $area <= 0 ? 'insufficient_data' : 'manual_required';
        $type = 'none';
        try {
            if ($areaBased && $area > 0) {
                [$type, $geometry] = $this->estimate($layoutType, $configuration, $effectiveArea);
                $units = $this->plantingUnits($layoutType, $configuration, $effectiveArea, $geometry);
                $values = [...$geometry, ...$values, 'planting_units' => $units];
                $status = $geometry !== [] || $units !== null ? 'estimated' : 'manual_required';
                $values['units_per_m2_effective'] = $units === null ? null : $units / $effectiveArea;
                $values['units_per_acre'] = $this->grossUnits($layoutType, $configuration, 4046.8564224);
                $values['units_per_hectare'] = $this->grossUnits($layoutType, $configuration, 10000);
                if ($layoutType === 'random_distribution' && $units !== null) {
                    $type = 'planting_units';
                }
            } elseif (! $areaBased) {
                [$type, $geometry] = $this->structures($layoutType, $configuration);
                $values = [...$geometry, ...$values, 'planting_units' => $geometry['planting_units'] ?? null];
                $status = $geometry === [] ? 'manual_required' : 'estimated';
            }
            if ($values['planting_units'] !== null && isset($configuration['gap_filling_pct'])) {
                $extra = BigDecimal::of($values['planting_units'])
                    ->multipliedBy(BigDecimal::of((string) $configuration['gap_filling_pct'])->plus(100))
                    ->dividedBy(100, 0, RoundingMode::CEILING);
                if ($extra->isGreaterThan(PHP_INT_MAX)) {
                    throw new OverflowException;
                }
                $values['planting_units_with_extra'] = $extra->toInt();
            }
        } catch (OverflowException) {
            $status = 'insufficient_data';
            $type = 'none';
            $values = ['planting_units' => null, 'planting_units_with_extra' => null];
            $warnings[] = 'capacity_out_of_range';
        }
        if ($values['planting_units'] === null) {
            $warnings[] = 'density_not_set';
        }
        if ($areaBased && $area <= 0) {
            $warnings[] = 'area_not_set';
        }

        return ['status' => $status, 'result_type' => $type, 'values' => $values, 'area_sqm' => $areaSqm,
            'effective_area_sqm' => $areaBased && $area > 0 ? rtrim(rtrim(sprintf('%.8F', $effectiveArea), '0'), '.') : null,
            'assumptions' => $assumptions, 'warnings' => $warnings, 'calculation_version' => self::VERSION];
    }

    /**
     * Whether the seed calculator can use a layout master. Area layouts run this calculator on 1 acre, the same
     * path as the admin preview; structure layouts need their per-structure density from the registry.
     *
     * @param  array<string, mixed>|null  $configuration
     * @return array{calculator_ready: bool, calculator_issues: list<string>, calculator_issue_labels: object}
     */
    public function calculatorReadiness(string $layoutType, ?array $configuration, bool $active): array
    {
        $issues = $active ? [] : ['inactive'];
        if (in_array($layoutType, CropFieldLayoutOptions::CALCULATOR_UNSUPPORTED_TYPES, true)) {
            $issues[] = 'not_supported';
        } elseif (! $this->hasDensity($layoutType, $configuration ?? [])) {
            $issues[] = 'density_missing';
        }

        return ['calculator_ready' => $issues === [], 'calculator_issues' => $issues,
            'calculator_issue_labels' => (object) array_combine($issues, array_map(fn (string $code): string => __('field_layout.calculator_issues.'.$code), $issues))];
    }

    /** @param array<string, mixed> $configuration */
    private function hasDensity(string $layoutType, array $configuration): bool
    {
        // An incomplete or invalid configuration (for example a draft) cannot be calculated.
        if (CropFieldLayoutOptions::configurationErrors($layoutType, $configuration) !== []) {
            return false;
        }
        if (! CropFieldLayoutOptions::isAreaBased($layoutType)) {
            return isset($configuration[CropFieldLayoutOptions::STRUCTURE_DENSITY_KEYS[$layoutType]]);
        }
        $configuration = CropFieldLayoutOptions::normalize($layoutType, $configuration);

        return $this->calculate($layoutType, $configuration, '4046.8564224')['values']['planting_units'] !== null;
    }

    /** Gross reference-area counts use whole positions/supports and never deduct usable-area percentage. */
    private function grossUnits(string $type, array $configuration, float $area): ?int
    {
        [, $geometry] = $this->estimate($type, $configuration, $area);

        return $this->plantingUnits($type, $configuration, $area, $geometry);
    }

    private function plantingUnits(string $type, array $configuration, float $area, array $geometry): ?int
    {
        if ($type === 'random_distribution') {
            return isset($configuration['units_per_m2']) ? $this->down($area * $configuration['units_per_m2']) : null;
        }
        if ($type === 'pole_based') {
            return $geometry['plants'];
        }
        if (isset($geometry['planting_positions'], $configuration['units_per_position'])) {
            return $this->down($geometry['planting_positions'] * $configuration['units_per_position']);
        }
        if (CropFieldLayoutOptions::usesUnitsPerMetre($type, $configuration) && isset($configuration['units_per_metre'])) {
            return $this->down($this->rowLength($type, $configuration, $area) * $configuration['units_per_metre']);
        }

        return null;
    }

    /** @return array{0: string, 1: array<string, int>} */
    private function structures(string $type, array $configuration): array
    {
        $countKey = match ($type) {
            'grow_bag', 'container' => 'container_count', 'hanging_bag' => 'support_count', 'rack_shelf' => 'rack_count',
            'channel_based' => 'channel_count', 'floating_raft' => 'raft_count', 'vertical_tower' => 'tower_count', 'tray' => 'tray_count',
            default => null,
        };
        if ($countKey === null || ! isset($configuration[$countKey])) {
            return ['none', []];
        }
        $count = $configuration[$countKey];
        if (in_array($type, ['grow_bag', 'container', 'hanging_bag', 'rack_shelf'], true)) {
            $perUnit = match ($type) {
                'grow_bag', 'container' => $configuration['plants_per_container'],
                'hanging_bag' => $configuration['units_per_support'],
                'rack_shelf' => $configuration['levels_per_rack'] * $configuration['units_per_level'],
            };

            return ['planting_units', ['structure_count' => $count, 'planting_units' => $this->down($count * $perUnit)]];
        }
        $sitesKey = match ($type) {
            'channel_based' => 'sites_per_channel', 'floating_raft' => 'sites_per_raft', 'vertical_tower' => 'sites_per_tower', 'tray' => 'cells_per_tray',
        };
        $sites = $this->down($count * $configuration[$sitesKey]);
        $values = ['structure_count' => $count, 'planting_sites' => $sites];
        if (isset($configuration['units_per_site'])) {
            $values['planting_units'] = $this->down($sites * $configuration['units_per_site']);
        }

        return ['planting_sites', $values];
    }

    public function estimateLabel(array $result, ?string $establishmentType = null): string
    {
        if ($result['status'] === 'manual_required' || $result['status'] === 'insufficient_data') {
            return __('field_layout.estimates.'.$result['status']);
        }
        $values = array_map(fn (mixed $value): string => is_numeric($value) ? number_format((float) $value) : '', $result['values']);
        if (isset($result['values']['planting_units']) && $result['result_type'] !== 'supports_and_plants') {
            $kind = match ($establishmentType) {
                'direct_sowing' => 'seeds', 'transplanting' => 'seedlings', 'vegetative_planting' => 'pieces', default => 'planting_units',
            };

            return __('field_layout.estimates.'.$kind, ['count' => $values['planting_units']]);
        }

        return match ($result['result_type']) {
            'row_length' => isset($result['values']['planting_positions'])
                ? __('field_layout.estimates.row_length_and_positions', ['length' => $values['row_length_m'], 'positions' => $values['planting_positions']])
                : __('field_layout.estimates.row_length', ['length' => $values['row_length_m']]),
            'planting_positions' => __('field_layout.estimates.planting_positions', ['positions' => $values['planting_positions']]),
            'supports_and_plants' => isset($result['values']['plants_per_support'])
                ? __('field_layout.estimates.supports_and_planting_units', ['supports' => $values['supports'], 'plants' => $values['plants'],
                    'per_support' => $values['plants_per_support']])
                : __('field_layout.estimates.supports_and_plants', ['supports' => $values['supports'], 'plants' => $values['plants']]),
            'planting_sites' => __('field_layout.estimates.planting_sites', ['count' => $values['planting_sites']]),
            default => __('field_layout.estimates.growing_area', ['area' => $values['growing_area_sqm'] ?? '']),
        };
    }

    public function estimateNote(array $result): ?string
    {
        return $result['status'] === 'estimated' ? __('field_layout.estimates.note') : null;
    }

    /** @return array{0: string, 1: array<string, int>} */
    private function estimate(string $layoutType, array $configuration, float $area): array
    {
        return match ($layoutType) {
            'random_distribution' => ['none', []],
            'continuous_row', 'paired_row', 'grouped_row', 'flat_bed', 'raised_bed_single_row', 'raised_bed_multi_row', 'ridge_furrow', 'trench' => $this->rows($layoutType, $configuration, $area),
            'individual_row', 'rectangular', 'trellis_based', 'bower' => ['planting_positions', [
                'planting_positions' => $this->down($area / ($configuration['row_spacing_m'] * $configuration['plant_spacing_m']))]],
            'square', 'triangular' => ['planting_positions', ['planting_positions' => $this->down(
                $area / ($configuration['planting_distance_m'] ** 2 * ($layoutType === 'triangular' ? sqrt(3) / 2 : 1)))]],
            'pole_based' => $this->poles($configuration, $area),
            'floor_bed' => ['growing_area', ['growing_area_sqm' => $this->down($area * $configuration['bed_width_m']
                / ($configuration['bed_width_m'] + $configuration['path_width_m']))]],
            default => ['none', []],
        };
    }

    private function rows(string $type, array $configuration, float $area): array
    {
        $length = $this->rowLength($type, $configuration, $area);
        $values = ['row_length_m' => $this->down($length)];
        if (isset($configuration['plant_spacing_m'])) {
            $values['planting_positions'] = $this->down($length / $configuration['plant_spacing_m']);
        }

        return ['row_length', $values];
    }

    private function rowLength(string $type, array $configuration, float $area): float
    {
        if (in_array($type, ['paired_row', 'grouped_row'], true)) {
            $rows = $type === 'paired_row' ? 2 : $configuration['rows_per_group'];

            return $area * $rows / (($rows - 1) * $configuration['within_group_spacing_m'] + $configuration['between_group_spacing_m']);
        }

        return match ($type) {
            'flat_bed', 'raised_bed_single_row', 'raised_bed_multi_row' => $area * ($configuration['rows_per_bed'] ?? 1)
                / ($configuration['bed_width_m'] + $configuration['path_width_m']),
            'ridge_furrow' => $area / $configuration['ridge_spacing_m'],
            'trench' => $area / $configuration['trench_spacing_m'],
            default => $area / $configuration['row_spacing_m'],
        };
    }

    private function poles(array $configuration, float $area): array
    {
        $supports = $this->down($area / ($configuration['support_row_spacing_m'] * $configuration['support_spacing_m']));

        return ['supports_and_plants', ['supports' => $supports, 'plants' => $this->down($supports * $configuration['plants_per_support']),
            'plants_per_support' => $configuration['plants_per_support']]];
    }

    private function down(float $value): int
    {
        if (! is_finite($value) || $value >= PHP_INT_MAX || $value < 0) {
            throw new OverflowException;
        }

        return (int) floor($value + 1e-9);
    }
}
