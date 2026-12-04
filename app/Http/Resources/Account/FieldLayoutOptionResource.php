<?php

namespace App\Http\Resources\Account;

use App\Models\CropFieldLayout;
use App\Services\CropFieldLayoutOptions;
use App\Services\FieldLayout\FieldLayoutLabels;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One master layout in the farmer's Field Layout & Spacing picker: its titles in both languages, the
 * recommended values (metres and counts) and the registry fields to edit them. `$available` is false
 * only for a saved plan's layout that no longer fits the crop.
 */
class FieldLayoutOptionResource extends JsonResource
{
    public function __construct(CropFieldLayout $layout, private bool $available = true, private ?string $establishmentType = null)
    {
        parent::__construct($layout);
    }

    public function toArray(Request $request): array
    {
        /** @var CropFieldLayout $layout */
        $layout = $this->resource;
        $labels = app(FieldLayoutLabels::class);
        $translation = $layout->translation();
        $otherTitle = $layout->translations->firstWhere('locale', FieldLayoutLabels::otherLocale())?->title;
        $configuration = CropFieldLayoutOptions::normalize($layout->layout_type, $layout->configuration ?? []);

        return [
            'id' => $layout->id,
            'layout_type' => $layout->layout_type,
            'title' => $translation?->title,
            'title_alt' => $otherTitle !== $translation?->title ? $otherTitle : null,
            'description' => $translation?->description,
            'important_considerations' => $translation?->important_considerations,
            'reference_note' => $layout->reference_note,
            'environment_label' => $labels->environment($layout->farming_type, $layout->growing_system),
            'is_method_specific' => $layout->sowing_method_id !== null,
            'is_available' => $this->available,
            'unavailable_label' => $this->available ? null : __('field_layout.no_longer_available'),
            'configuration' => (object) $configuration,
            'fields' => $labels->fields($layout->layout_type, $this->establishmentType),
            'preview_group' => FieldLayoutLabels::previewGroup($layout->layout_type),
            'summary_label' => $labels->summary($layout->layout_type, $configuration, $this->establishmentType),
        ];
    }
}
