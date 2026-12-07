<?php

namespace App\Http\Resources;

use App\Models\Fertilizer;
use App\Models\SoilProblemTreatment;
use App\Services\SoilReport\SoilReportText;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SoilProblemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['soil_problem' => [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => SoilReportText::field($this->translations, 'name'),
            'problem_type' => $this->problem_type,
            'treatments' => $this->problemTreatments->map(function (SoilProblemTreatment $link): array {
                $treatment = $link->soilTreatment;

                return [
                    'id' => $treatment->id,
                    'slug' => $treatment->slug,
                    'name' => SoilReportText::field($treatment->translations, 'name'),
                    'recommendation_type' => $link->recommendation_type,
                    'requires_soil_test' => $treatment->requires_soil_test,
                    'fertilizers' => $treatment->fertilizers->map(fn (Fertilizer $fertilizer): array => [
                        'slug' => $fertilizer->slug,
                        'name' => SoilReportText::field($fertilizer->translations, 'name'),
                        'fertilizer_type' => $fertilizer->fertilizer_type,
                        ...($fertilizer->grade === null ? [] : ['grade' => $fertilizer->grade]),
                    ])->values()->all(),
                ];
            })->values()->all(),
        ]];
    }
}
