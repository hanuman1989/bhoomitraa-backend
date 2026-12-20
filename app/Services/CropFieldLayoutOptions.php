<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as LaravelValidator;

class CropFieldLayoutOptions
{
    public const VERSION = 1;

    public const CROP_SCOPES = ['all', 'specific'];

    public const FARMING_TYPES = [
        'open_field' => 'Open Farm', 'polyhouse' => 'Polyhouse', 'glasshouse' => 'Greenhouse / Glasshouse',
        'shade_net_house' => 'Shade-net House', 'net_house' => 'Net House', 'indoor' => 'Indoor Farming',
        'growing_shed' => 'Growing Shed', 'rooftop' => 'Rooftop Farming', 'container_farm' => 'Container Farming',
        'low_tunnel' => 'Low Tunnel', 'high_tunnel' => 'High Tunnel', 'other' => 'Other',
    ];

    public const GROWING_SYSTEMS = [
        'soil_based' => 'Soil Based', 'substrate_based' => 'Substrate Based', 'hydroponics' => 'Hydroponics',
        'aeroponics' => 'Aeroponics', 'aquaponics' => 'Aquaponics', 'other' => 'Other',
    ];

    public const DEFERRED_TYPES = ['quincunx', 'contour', 'custom'];

    /** Technical storage limits, not agricultural recommendations. */
    public const MAX_DISTANCE = 1000000;

    public const MAX_COUNT = 65535;

    public const STRUCTURE_TYPES = ['rack_shelf', 'hanging_bag', 'channel_based', 'floating_raft', 'vertical_tower', 'grow_bag', 'container', 'tray'];

    /** Layout types the seed calculator cannot estimate. */
    public const CALCULATOR_UNSUPPORTED_TYPES = [...self::DEFERRED_TYPES, 'floor_bed'];

    /**
     * Structure layouts multiply a farmer-entered structure count, so a 1-acre run cannot produce units.
     * These are the per-structure densities the calculation needs instead.
     */
    public const STRUCTURE_DENSITY_KEYS = [
        'grow_bag' => 'plants_per_container', 'container' => 'plants_per_container', 'rack_shelf' => 'units_per_level',
        'hanging_bag' => 'units_per_support', 'channel_based' => 'units_per_site', 'floating_raft' => 'units_per_site',
        'vertical_tower' => 'units_per_site', 'tray' => 'units_per_site',
    ];

    /** Layouts whose planting units can come from row length × `units_per_metre` when no plant spacing is set. */
    public const ROW_DENSITY_TYPES = ['continuous_row', 'ridge_furrow', 'trench', 'flat_bed', 'raised_bed_single_row', 'raised_bed_multi_row'];

    /**
     * Whether planting units come from full-precision row length × `units_per_metre`: a row-density layout with
     * no plant spacing (a multi-row raised bed only when planted as continuous rows). With plant spacing,
     * positions × `units_per_position` apply instead.
     *
     * @param  array<string, mixed>  $configuration
     */
    public static function usesUnitsPerMetre(string $type, array $configuration): bool
    {
        return in_array($type, self::ROW_DENSITY_TYPES, true) && ! isset($configuration['plant_spacing_m'])
            && ($type !== 'raised_bed_multi_row' || ($configuration['planting_pattern'] ?? 'individual_plants') === 'continuous_row');
    }

    public static function isAreaBased(string $type): bool
    {
        return ! in_array($type, self::STRUCTURE_TYPES, true);
    }

    /** @return array<string, array{label: string, fields: list<array<string, mixed>>}> */
    public static function layouts(): array
    {
        $row = self::distance('row_spacing_m', 'Row Spacing');
        $plant = self::distance('plant_spacing_m', 'Plant Spacing');
        $optionalPlant = [...$plant, 'required' => false];
        $bed = self::distance('bed_width_m', 'Bed Width');
        $path = self::distance('path_width_m', 'Path Width', allowZero: true);
        $container = [self::count('plants_per_container', 'Plants per Container')];
        $layouts = [
            'random_distribution' => ['label' => 'Random Distribution', 'fields' => []],
            'continuous_row' => ['label' => 'Continuous Rows', 'fields' => [$row]],
            'individual_row' => ['label' => 'Individual Plant Rows', 'fields' => [$row, $plant]],
            'square' => ['label' => 'Square System', 'fields' => [self::distance('planting_distance_m', 'Planting Distance', displayUnit: 'm')]],
            'rectangular' => ['label' => 'Rectangular System', 'fields' => [$row, $plant]],
            'triangular' => ['label' => 'Triangular System', 'fields' => [self::distance('planting_distance_m', 'Planting Distance', displayUnit: 'm')]],
            'paired_row' => ['label' => 'Paired Rows', 'fields' => [
                self::distance('within_group_spacing_m', 'Within-group Spacing'), self::distance('between_group_spacing_m', 'Between-group Spacing'), $optionalPlant]],
            'grouped_row' => ['label' => 'Grouped Rows', 'fields' => [
                self::count('rows_per_group', 'Rows per Group', 2), self::distance('within_group_spacing_m', 'Within-group Spacing'),
                self::distance('between_group_spacing_m', 'Between-group Spacing'), $optionalPlant]],
            'flat_bed' => ['label' => 'Flat Bed', 'fields' => [$bed, $path, self::count('rows_per_bed', 'Rows per Bed'), [...$row, 'required' => false], $optionalPlant]],
            'raised_bed_single_row' => ['label' => 'Single-row Raised Bed', 'fields' => [$bed, $path, $optionalPlant]],
            'raised_bed_multi_row' => ['label' => 'Multi-row Raised Bed', 'fields' => [
                $bed, $path, self::count('rows_per_bed', 'Rows per Bed', 2), $row,
                ['key' => 'planting_pattern', 'label' => 'Planting Pattern', 'type' => 'select', 'required' => false,
                    'default' => 'individual_plants', 'options' => ['individual_plants', 'continuous_row'], 'display_unit' => null, 'storage_unit' => null],
                [...$plant, 'required' => false, 'required_when' => ['planting_pattern' => 'individual_plants']],
            ]],
            'ridge_furrow' => ['label' => 'Ridge and Furrow', 'fields' => [self::distance('ridge_spacing_m', 'Ridge Spacing'), $optionalPlant]],
            'trench' => ['label' => 'Trench', 'fields' => [self::distance('trench_spacing_m', 'Trench Spacing'), $optionalPlant]],
            'pole_based' => ['label' => 'Pole-based Layout', 'fields' => [
                self::distance('support_row_spacing_m', 'Support Row Spacing', displayUnit: 'm'),
                self::distance('support_spacing_m', 'Support Spacing', displayUnit: 'm'), self::count('plants_per_support', 'Plants per Support')]],
            'trellis_based' => ['label' => 'Trellis-based Layout', 'fields' => [$row, $plant]],
            'bower' => ['label' => 'Bower / Pergola', 'fields' => [$row, $plant]],
            'rack_shelf' => ['label' => 'Rack & Shelf', 'fields' => [
                self::growingUnit(['bag', 'tray', 'block']), self::count('levels_per_rack', 'Levels per Rack'), self::count('units_per_level', 'Units per Level')]],
            'hanging_bag' => ['label' => 'Hanging Bag', 'fields' => [self::growingUnit(['bag']), self::count('units_per_support', 'Units per Support')]],
            'floor_bed' => ['label' => 'Floor Bed', 'fields' => [$bed, $path]],
            'channel_based' => ['label' => 'Hydroponic Channels', 'fields' => [self::count('sites_per_channel', 'Sites per Channel')]],
            'floating_raft' => ['label' => 'Floating Raft', 'fields' => [self::count('sites_per_raft', 'Sites per Raft')]],
            'grow_bag' => ['label' => 'Grow Bag', 'fields' => $container],
            'container' => ['label' => 'Container', 'fields' => $container],
            'vertical_tower' => ['label' => 'Vertical Tower', 'fields' => [self::count('sites_per_tower', 'Sites per Tower')]],
            'tray' => ['label' => 'Tray', 'fields' => [self::count('cells_per_tray', 'Cells per Tray')]],
        ];
        $positions = ['individual_row', 'square', 'rectangular', 'triangular', 'paired_row', 'grouped_row', 'flat_bed',
            'raised_bed_single_row', 'raised_bed_multi_row', 'ridge_furrow', 'trench', 'trellis_based', 'bower'];
        foreach ($layouts as $type => &$definition) {
            if ($type === 'random_distribution') {
                $definition['fields'][] = self::optionalNumber('units_per_m2', 'Planting units per m²');
            }
            if (in_array($type, self::ROW_DENSITY_TYPES, true)) {
                $definition['fields'][] = self::optionalNumber('units_per_metre', 'Planting units per metre');
            }
            if (in_array($type, $positions, true)) {
                $definition['fields'][] = [...self::count('units_per_position', 'Planting units per position'), 'required' => false];
            }
            if (in_array($type, ['channel_based', 'floating_raft', 'vertical_tower', 'tray'], true)) {
                $definition['fields'][] = [...self::count('units_per_site', 'Planting units per site'), 'required' => false];
            }
            $definition['fields'][] = [...self::optionalNumber('gap_filling_pct', 'Extra for replacement', 0, 100),
                'display_unit' => '%', 'storage_unit' => '%'];
            foreach ($definition['fields'] as &$field) {
                $field += ['scope' => 'master', 'farmer_editable' => ! in_array($field['key'], ['units_per_m2', 'units_per_metre', 'gap_filling_pct'], true),
                    'step' => $field['type'] === 'integer' ? 1 : 0.01];
            }
            unset($field);
        }
        unset($definition);

        return $layouts;
    }

    /** @return array<string, mixed> */
    public static function definition(string $type, string $scope = 'master'): array
    {
        $definition = self::layouts()[$type] ?? null;
        if ($definition === null) {
            return [];
        }
        if ($scope === 'farmer') {
            if (self::isAreaBased($type)) {
                $definition['fields'][] = [...self::optionalNumber('usable_area_pct', 'Usable area', 1, 100),
                    'scope' => 'farmer', 'farmer_editable' => true, 'display_unit' => '%', 'storage_unit' => '%', 'default' => 100];
            }
            $countKey = match ($type) {
                'grow_bag', 'container' => 'container_count', 'hanging_bag' => 'support_count', 'rack_shelf' => 'rack_count',
                'channel_based' => 'channel_count', 'floating_raft' => 'raft_count', 'vertical_tower' => 'tower_count', 'tray' => 'tray_count',
                default => null,
            };
            if ($countKey !== null) {
                $definition['fields'][] = [...self::count($countKey, 'Actual count'), 'required' => false, 'scope' => 'farmer', 'farmer_editable' => true];
            }
        }

        return ['value' => $type, ...$definition, 'configuration_version' => self::VERSION, 'preview_key' => $type];
    }

    /** @param array<string, mixed> $configuration @return array<string, list<string>> */
    public static function configurationErrors(string $type, array $configuration, string $scope = 'master'): array
    {
        $definition = self::definition($type, $scope);
        if ($definition === []) {
            return ['layout_type' => ['The selected layout type is not supported.']];
        }
        $fields = $definition['fields'];
        $rules = ['configuration' => ['present', 'array']];
        foreach ($fields as $field) {
            $required = $field['required'] || (isset($field['required_when']) && ($configuration['planting_pattern'] ?? 'individual_plants') === 'individual_plants');
            $fieldRules = $required ? ['required'] : ['sometimes', 'nullable'];
            if ($field['type'] === 'select') {
                $fieldRules[] = Rule::in($field['options']);
            } else {
                $fieldRules = [...$fieldRules, $field['type'] === 'integer' ? 'integer' : 'numeric', 'min:'.$field['min'], 'max:'.$field['max']];
            }
            $rules['configuration.'.$field['key']] = $fieldRules;
        }
        $validator = Validator::make(['configuration' => $configuration], $rules);
        $validator->after(function (LaravelValidator $validator) use ($configuration, $fields, $type): void {
            foreach (array_diff(array_keys($configuration), array_column($fields, 'key')) as $key) {
                $validator->errors()->add('configuration.'.$key, __('field_layout.validation.not_allowed'));
            }
            foreach ($fields as $field) {
                $value = $configuration[$field['key']] ?? null;
                if ($value !== null && $field['type'] !== 'select' && (! is_numeric($value) || ! is_finite((float) $value))) {
                    $validator->errors()->add('configuration.'.$field['key'], __('field_layout.validation.finite'));
                }
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if (in_array($type, ['raised_bed_multi_row', 'flat_bed'], true) && isset($configuration['row_spacing_m'])
                && ($configuration['rows_per_bed'] - 1) * $configuration['row_spacing_m'] > $configuration['bed_width_m'] + 1e-9) {
                $validator->errors()->add('configuration.row_spacing_m', __('field_layout.validation.rows_do_not_fit'));
            }
            if ($type === 'raised_bed_multi_row' && ($configuration['planting_pattern'] ?? 'individual_plants') === 'continuous_row'
                && isset($configuration['plant_spacing_m'])) {
                $validator->errors()->add('configuration.plant_spacing_m', __('field_layout.validation.plant_spacing_not_applicable'));
            }
        });

        return $validator->errors()->messages();
    }

    /** @param array<string, mixed> $configuration @return array<string, mixed> */
    public static function normalize(string $type, array $configuration, string $scope = 'master'): array
    {
        if ($type === 'raised_bed_multi_row') {
            $configuration['planting_pattern'] ??= 'individual_plants';
        }
        foreach (self::definition($type, $scope)['fields'] ?? [] as $field) {
            if (! array_key_exists($field['key'], $configuration)) {
                continue;
            }
            if ($configuration[$field['key']] === null && ! $field['required']) {
                unset($configuration[$field['key']]);
            } elseif ($field['type'] !== 'select') {
                $configuration[$field['key']] = $field['type'] === 'integer' ? (int) $configuration[$field['key']] : (float) $configuration[$field['key']];
            }
        }

        return $configuration;
    }

    /** @return array<string, mixed> */
    private static function distance(string $key, string $label, bool $allowZero = false, string $displayUnit = 'cm'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => 'number', 'required' => true, 'display_unit' => $displayUnit,
            'storage_unit' => 'm', 'min' => $allowZero ? 0 : 0.000001, 'max' => self::MAX_DISTANCE];
    }

    /** @return array<string, mixed> */
    private static function count(string $key, string $label, int $minimum = 1): array
    {
        return ['key' => $key, 'label' => $label, 'type' => 'integer', 'required' => true, 'display_unit' => 'count',
            'storage_unit' => 'count', 'min' => $minimum, 'max' => self::MAX_COUNT, 'step' => 1];
    }

    /** @return array<string, mixed> */
    private static function optionalNumber(string $key, string $label, float $minimum = 0.000001, float $maximum = self::MAX_DISTANCE): array
    {
        $unit = match ($key) {
            'units_per_m2' => 'count/m2', 'units_per_metre' => 'count/m', default => 'count',
        };

        return ['key' => $key, 'label' => $label, 'type' => 'number', 'required' => false,
            'display_unit' => $unit, 'storage_unit' => $unit, 'min' => $minimum, 'max' => $maximum, 'step' => 0.01];
    }

    /** @param list<string> $options @return array<string, mixed> */
    private static function growingUnit(array $options): array
    {
        return ['key' => 'growing_unit_type', 'label' => 'Growing Unit Type', 'type' => 'select', 'required' => true,
            'options' => $options, 'display_unit' => null, 'storage_unit' => null];
    }
}
