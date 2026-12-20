<?php

namespace App\Http\Resources\Admin;

use App\Models\Seed;
use App\Models\SeedTranslation;
use App\Services\SeedOptions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SeedResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $translation = $this->resource->translation();
        $detail = $this->resource->relationLoaded('images');
        // The list sets crop_published for the whole page; a single record asks once.
        $cropPublished = $this->resource->getAttribute('crop_published')
            ?? Seed::query()->withPublishedCrop()->whereKey($this->id)->exists();

        return ['id' => $this->id, 'seed_id' => $this->id,
            ...$this->resource->only($this->resource->getFillable()),
            ...SeedOptions::labels($this->material_type, $this->treatment_status, $this->default_unit_code),
            ...SeedOptions::calculatorReadiness($this->resource, $cropPublished),
            'name' => $translation?->name, 'description' => $this->when($detail, fn (): ?string => $translation?->description),
            'crop_name' => $this->whenLoaded('crop', fn (): ?string => $this->crop?->translatedName()),
            'crop_color' => $this->whenLoaded('crop', fn (): ?string => $this->crop?->crop_color),
            'crop_variety_name' => $this->whenLoaded('cropVariety', fn (): ?string => $this->cropVariety?->translatedName()),
            'translations' => $this->when($detail, fn (): object => (object) $this->translations->mapWithKeys(
                fn (SeedTranslation $row): array => [$row->locale => $row->only(['name', 'description'])])->all()),
            'primary_image' => $this->whenLoaded('primaryImage', fn () => $this->primaryImage === null ? null : new SeedImageResource($this->primaryImage)),
            'images' => $this->when($detail, fn () => SeedImageResource::collection($this->images)),
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString()];
    }
}
