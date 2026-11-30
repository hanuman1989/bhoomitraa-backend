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
            'continuous_row', 'individual_row', 'trellis_based' => 'rows',
            'square', 'rectangular' => 'grid',
            'raised_bed_multi_row', 'floor_bed' => 'beds',
            'pole_based' => 'supports',
            'rack_shelf', 'hanging_bag', 'channel_based', 'grow_bag', 'container', 'vertical_tower', 'tray' => 'units',
            default => 'manual',
        };
    }

    /**
     * The registry fields of a layout type, in registry order. `min` and `max` are in the canonical
     * unit (metres or a count); the frontend converts them for display.
     *
     * @return list<array<string, mixed>>
     */
    public function fields(string $layoutType): array
    {
        return array_map(fn (array $field): array => [
            'key' => $field['key'],
            'label' => $this->label('fields', $field['key'], $field['label']),
            'label_alt' => $this->label('fields', $field['key'], $field['label'], self::otherLocale()),
            'type' => $field['type'],
            'canonical_unit' => $field['storage_unit'],
            'display_unit' => $field['display_unit'],
            'unit_label' => $this->unit($field['display_unit']),
            'required' => $field['required'],
            'required_when' => $field['required_when'] ?? null,
            'default' => $field['default'] ?? null,
            'min' => $field['min'] ?? null,
            'max' => $field['max'] ?? null,
            'choices' => array_map(fn (string $value): array => ['value' => $value, 'label' => $this->label('choices', $value, $value)],
                $field['options'] ?? []),
        ], CropFieldLayoutOptions::layouts()[$layoutType]['fields'] ?? []);
    }

    /** The values in display units, e.g. "Row Spacing: 22.5 cm · Plant Spacing: 10 cm". */
    public function summary(string $layoutType, array $configuration): string
    {
        $parts = [];
        foreach (CropFieldLayoutOptions::layouts()[$layoutType]['fields'] ?? [] as $field) {
            $value = $configuration[$field['key']] ?? null;
            if ($value === null) {
                continue;
            }
            $shown = $field['type'] === 'select' ? $this->label('choices', $value, $value)
                : trim($this->number($value, $field['display_unit']).' '.$this->unit($field['display_unit']));
            $parts[] = $this->label('fields', $field['key'], $field['label']).': '.$shown;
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
        return $displayUnit === 'cm' || $displayUnit === 'm' ? __("field_layout.units.$displayUnit") : null;
    }

    /** A translated word, or the registry's English text when no translation exists yet. */
    private function label(string $group, string $key, string $fallback, ?string $locale = null): string
    {
        return Lang::has("field_layout.$group.$key", $locale) ? __("field_layout.$group.$key", [], $locale) : $fallback;
    }
}
