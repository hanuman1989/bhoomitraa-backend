<?php

namespace App\Services\FieldLayout;

use App\Services\CropFieldLayoutOptions;
use Illuminate\Support\Facades\Lang;

/**
 * Display-ready text for the farmer's Field Layout & Spacing: registry fields with labels in both
 * languages, the configuration summary and environment labels. Keys, types, units and limits come
 * from CropFieldLayoutOptions; only the words come from lang/{locale}/field_layout.php.
 */
class FieldLayoutLabels
{
    /** The language shown beside the request language, e.g. Hindi under English. */
    public static function otherLocale(): string
    {
        $locale = app()->getLocale();

        return collect(array_keys(config('languages.supported')))->first(fn (string $code): bool => $code !== $locale) ?? $locale;
    }

    /** Which schematic the frontend draws for a layout type. */
    public static function previewGroup(string $layoutType): string
    {
        return match ($layoutType) {
            'random_distribution' => 'random',
            'continuous_row', 'individual_row', 'trellis_based', 'paired_row', 'grouped_row', 'ridge_furrow', 'trench', 'bower' => 'rows',
            'square', 'rectangular', 'triangular' => 'grid',
            'raised_bed_multi_row', 'floor_bed', 'flat_bed', 'raised_bed_single_row' => 'beds',
            'pole_based' => 'supports',
            'rack_shelf', 'hanging_bag', 'channel_based', 'floating_raft', 'grow_bag', 'container', 'vertical_tower', 'tray' => 'units',
            default => 'manual',
        };
    }

    /**
     * The registry fields of a layout type, in registry order. `min` and `max` are in the canonical
     * unit (metres or a count); the frontend converts them for display.
     *
     * @return list<array<string, mixed>>
     */
    public function fields(string $layoutType, ?string $establishmentType = null, string $scope = 'farmer'): array
    {
        return array_map(function (array $field) use ($establishmentType, $scope): array {
            $key = $field['key'];
            $variant = "field_layout.field_variants.$key.$establishmentType";
            $label = $establishmentType !== null && Lang::has($variant) ? __($variant) : $this->label('fields', $key, $field['label']);
            $labelAlt = $establishmentType !== null && Lang::has($variant, self::otherLocale()) ? __($variant, [], self::otherLocale())
                : $this->label('fields', $key, $field['label'], self::otherLocale());
            $variants = [];
            foreach (['direct_sowing', 'transplanting', 'vegetative_planting'] as $type) {
                $path = "field_layout.field_variants.$key.$type";
                if (Lang::has($path, 'en')) {
                    $variants[$type] = ['en' => __($path, [], 'en'), 'hi' => __($path, [], 'hi')];
                }
            }

            return ['key' => $key, 'label' => $label, 'label_alt' => $labelAlt, 'label_variants' => (object) $variants,
                'type' => $field['type'], 'canonical_unit' => $field['storage_unit'], 'storage_unit' => $field['storage_unit'], 'display_unit' => $field['display_unit'],
                'unit_label' => $this->unit($field['display_unit']), 'required' => $field['required'],
                'required_when' => $field['required_when'] ?? null, 'default' => $field['default'] ?? null,
                'min' => $field['min'] ?? null, 'max' => $field['max'] ?? null, 'step' => $field['step'] ?? null,
                'scope' => $field['scope'], 'farmer_editable' => $field['farmer_editable'],
                'editable' => $scope === 'master' || $field['farmer_editable'],
                'help_text' => Lang::has("field_layout.help.$key") ? __("field_layout.help.$key") : null,
                'choices' => array_map(fn (string $value): array => ['value' => $value, 'label' => $this->label('choices', $value, $value)], $field['options'] ?? [])];
        }, CropFieldLayoutOptions::definition($layoutType, $scope)['fields'] ?? []);
    }

    /** The values in display units, e.g. "Row Spacing: 22.5 cm · Plant Spacing: 10 cm". */
    public function summary(string $layoutType, array $configuration, ?string $establishmentType = null): string
    {
        $parts = [];
        foreach ($this->fields($layoutType, $establishmentType) as $field) {
            $value = $configuration[$field['key']] ?? null;
            if ($value === null) {
                continue;
            }
            $shown = $field['type'] === 'select' ? $this->label('choices', $value, $value)
                : trim($this->number($value, $field['display_unit']).' '.$this->unit($field['display_unit']));
            $parts[] = $field['label'].': '.$shown;
        }

        return $parts === [] ? __('field_layout.no_fixed_spacing') : implode(' · ', $parts);
    }

    /**
     * Where a layout is meant to be used, e.g. "Polyhouse · Hydroponics". Open-field soil farming is
     * the usual case and gets no label, like a layout without restrictions.
     */
    public function environment(?string $farmingType, ?string $growingSystem): ?string
    {
        $parts = array_filter([
            $farmingType === null || $farmingType === 'open_field' ? null
                : $this->label('farming_types', $farmingType, CropFieldLayoutOptions::FARMING_TYPES[$farmingType] ?? $farmingType),
            $growingSystem === null || $growingSystem === 'soil_based' ? null
                : $this->label('growing_systems', $growingSystem, CropFieldLayoutOptions::GROWING_SYSTEMS[$growingSystem] ?? $growingSystem),
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** Metres shown in centimetres or metres, counts as whole numbers; at most two decimals. */
    private function number(float|int $value, ?string $displayUnit): string
    {
        $shown = $displayUnit === 'cm' ? $value * 100 : $value;

        return rtrim(rtrim(number_format($shown, 2, '.', ''), '0'), '.');
    }

    private function unit(?string $displayUnit): ?string
    {
        return in_array($displayUnit, ['cm', 'm', 'count', 'count/m2', 'count/m', '%'], true) ? __("field_layout.units.$displayUnit") : null;
    }

    /** A translated word, or the registry's English text when no translation exists yet. */
    private function label(string $group, string $key, string $fallback, ?string $locale = null): string
    {
        return Lang::has("field_layout.$group.$key", $locale) ? __("field_layout.$group.$key", [], $locale) : $fallback;
    }
}
