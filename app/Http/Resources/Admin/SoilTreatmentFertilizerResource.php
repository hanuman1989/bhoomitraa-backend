<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class SoilTreatmentFertilizerResource extends JsonResource
{
    private bool $eligible = true;

    public function eligibility(bool $eligible): static
    {
        $this->eligible = $eligible;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'name' => $this->resource->translation()?->name,
            'name_en' => $this->translations->firstWhere('locale', 'en')?->name,
            'name_hi' => $this->translations->firstWhere('locale', 'hi')?->name,
            'fertilizer_type' => $this->fertilizer_type, 'is_active' => $this->is_active,
            'verification_status' => $this->verification_status, 'setup_status' => $this->setup_status,
            'image_url' => $this->primaryImage === null ? null : Storage::disk(config('filesystems.fertilizer_images_disk'))->url($this->primaryImage->image_path),
            'is_eligible' => $this->eligible,
        ];
    }
}
