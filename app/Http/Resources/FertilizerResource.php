<?php

namespace App\Http\Resources;

use App\Http\Resources\Admin\FertilizerImageResource;
use App\Models\FertilizerNutrient;
use App\Models\SoilTreatment;
use App\Services\SoilReport\SoilReportText;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FertilizerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'fertilizer_code' => $this->fertilizer_code,
            'name' => SoilReportText::field($this->translations, 'name'),
            'description' => SoilReportText::field($this->translations, 'description'),
            'usage_instructions' => SoilReportText::field($this->translations, 'usage_instructions'),
            'fertilizer_type' => $this->fertilizer_type,
            'form' => $this->form,
            'brand_name' => $this->brand_name,
            'manufacturer_name' => $this->manufacturer_name,
            'grade' => $this->grade,
            'default_unit_code' => $this->default_unit_code,
            'reference_pack_quantity' => $this->reference_pack_quantity,
            'reference_pack_unit_code' => $this->reference_pack_unit_code,
            'application_method' => $this->application_method,
            'composition_notes' => $this->composition_notes,
            'verification_status' => $this->verification_status,
            'is_active' => $this->is_active,
            'nutrients' => $this->nutrients->map(fn (FertilizerNutrient $nutrient): array => $nutrient
                ->only(['id', 'nutrient_code', 'content_value', 'content_unit_code']))->values()->all(),
            'images' => FertilizerImageResource::collection($this->images),
            'soil_treatments' => $this->soilTreatments->map(fn (SoilTreatment $treatment): array => [
                'id' => $treatment->id,
                'slug' => $treatment->slug,
                'name' => SoilReportText::field($treatment->translations, 'name'),
                'treatment_type' => $treatment->treatment_type,
                'application_timing' => $treatment->application_timing,
                'application_days' => $treatment->application_days,
                'requires_soil_test' => $treatment->requires_soil_test,
                'requires_expert_review' => $treatment->requires_expert_review,
            ])->values()->all(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
