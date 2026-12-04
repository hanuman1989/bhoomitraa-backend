<?php

namespace Database\Factories;

use App\Models\FarmerSoilAssessment;
use App\Models\SoilAssessmentType;
use Illuminate\Database\Eloquent\Factories\Factory;

class FarmerSoilAssessmentResultFactory extends Factory
{
    public function definition(): array
    {
        return ['farmer_soil_assessment_id' => FarmerSoilAssessment::factory(), 'assessment_type' => 'soil_texture',
            'soil_assessment_type_id' => SoilAssessmentType::factory()->state(['assessment_type' => 'soil_texture']), 'other_type' => null];
    }
}
