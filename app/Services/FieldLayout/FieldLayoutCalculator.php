<?php

namespace App\Services\FieldLayout;

/**
 * Rough estimates for a field layout on the crop's area (technical requirements §19). Distances are
 * metres and the area is square metres. Counts are rounded down. Layouts without a geometric rule,
 * or that need real unit counts, return `manual_required`; a crop without an area returns
 * `insufficient_data`. Nothing is guessed.
 */
class FieldLayoutCalculator
{
    public const VERSION = 1;

    /**
     * @param  array<string, mixed>  $configuration  validated and normalized registry values
     * @return array{status: string, result_type: string, values: array<string, float|int>, area_sqm: ?string, calculation_version: int}
     */
    public function calculate(string $layoutType, array $configuration, ?string $areaSqm): array
    {
        $area = $areaSqm === null ? 0.0 : (float) $areaSqm;
        [$status, $type, $values] = match (true) {
            $this->isManual($layoutType) => ['manual_required', 'none', []],
            $area <= 0 => ['insufficient_data', 'none', []],
            default => ['estimated', ...$this->estimate($layoutType, $configuration, $area)],
        };

        return ['status' => $status, 'result_type' => $type, 'values' => $values, 'area_sqm' => $areaSqm,
            'calculation_version' => self::VERSION];
    }

    /** The farmer-facing estimate, e.g. "≈ 277 planting positions". */
    public function estimateLabel(array $result): string
    {
        $values = array_map(fn (float|int $value): string => number_format($value), $result['values']);

        return match ($result['status']) {
            'manual_required' => __('field_layout.estimates.manual_required'),
            'insufficient_data' => __('field_layout.estimates.insufficient_data'),
            default => match ($result['result_type']) {
                'row_length' => isset($values['planting_positions'])
                    ? __('field_layout.estimates.row_length_and_positions', ['length' => $values['row_length_m'], 'positions' => $values['planting_positions']])
                    : __('field_layout.estimates.row_length', ['length' => $values['row_length_m']]),
                'planting_positions' => __('field_layout.estimates.planting_positions', ['positions' => $values['planting_positions']]),
                'supports_and_plants' => __('field_layout.estimates.supports_and_plants', ['supports' => $values['supports'], 'plants' => $values['plants']]),
                default => __('field_layout.estimates.growing_area', ['area' => $values['growing_area_sqm']]),
            },
        };
    }

    /** Why an estimate is rough; shown only beside an estimate. */
    public function estimateNote(array $result): ?string
    {
        return $result['status'] === 'estimated' ? __('field_layout.estimates.note') : null;
    }

    /** Random sowing has no geometric count; growing units need real unit counts, which are not collected. */
    private function isManual(string $layoutType): bool
    {
        return in_array($layoutType, ['random_distribution', 'rack_shelf', 'hanging_bag', 'channel_based', 'grow_bag',
            'container', 'vertical_tower', 'tray'], true);
    }

    /** @return array{0: string, 1: array<string, float|int>} */
    private function estimate(string $layoutType, array $configuration, float $area): array
    {
        return match ($layoutType) {
            'continuous_row' => ['row_length', ['row_length_m' => $this->down($area / $configuration['row_spacing_m'])]],
            'individual_row', 'rectangular', 'trellis_based' => ['planting_positions', [
                'planting_positions' => $this->down($area / ($configuration['row_spacing_m'] * $configuration['plant_spacing_m'])),
            ]],
            'square' => ['planting_positions', ['planting_positions' => $this->down($area / $configuration['planting_distance_m'] ** 2)]],
            'raised_bed_multi_row' => $this->raisedBeds($configuration, $area),
            'pole_based' => $this->poles($configuration, $area),
            'floor_bed' => ['growing_area', ['growing_area_sqm' => $this->down(
                $area * $configuration['bed_width_m'] / ($configuration['bed_width_m'] + $configuration['path_width_m'])
            )]],
        };
    }

    /** Row length ≈ A × rows per bed / (bed width + path width); positions only with a plant spacing. */
    private function raisedBeds(array $configuration, float $area): array
    {
        $rowLength = $area * $configuration['rows_per_bed'] / ($configuration['bed_width_m'] + $configuration['path_width_m']);
        $values = ['row_length_m' => $this->down($rowLength)];
        if (isset($configuration['plant_spacing_m'])) {
            $values['planting_positions'] = $this->down($rowLength / $configuration['plant_spacing_m']);
        }

        return ['row_length', $values];
    }

    /** Supports ≈ A / (support row spacing × support spacing); plants = supports × plants per support. */
    private function poles(array $configuration, float $area): array
    {
        $supports = $this->down($area / ($configuration['support_row_spacing_m'] * $configuration['support_spacing_m']));

        return ['supports_and_plants', ['supports' => $supports, 'plants' => $supports * $configuration['plants_per_support']]];
    }

    /** Rounds down; the tiny allowance keeps exact results such as 100 / 2 from becoming 49. */
    private function down(float $value): int
    {
        return (int) floor($value + 1e-9);
    }
}
