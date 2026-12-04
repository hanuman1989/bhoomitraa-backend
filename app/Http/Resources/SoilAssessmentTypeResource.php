<?php

namespace App\Http\Resources;

use App\Services\SoilAssessment\SoilAssessmentTypeManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SoilAssessmentTypeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $translation = $this->resource->translation();

        return [
            'id' => $this->id,
            'assessment_type' => $this->assessment_type,
            'slug' => $this->slug,
            'title' => $translation?->title,
            'short_description' => $translation?->short_description,
            'description' => $translation?->description,
            'image' => $this->image,
            'image_url' => app(SoilAssessmentTypeManager::class)->imageUrl($this->image),
            'sort_order' => $this->sort_order,
            'status' => $this->status,
            'translations' => (object) $this->translations->mapWithKeys(fn ($row): array => [$row->locale => [
                'title' => $row->title, 'short_description' => $row->short_description, 'description' => $row->description,
            ]])->all(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
