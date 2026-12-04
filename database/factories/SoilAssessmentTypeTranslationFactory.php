<?php

namespace Database\Factories;

use App\Models\SoilAssessmentType;
use Illuminate\Database\Eloquent\Factories\Factory;

class SoilAssessmentTypeTranslationFactory extends Factory
{
    public function definition(): array
    {
        return ['soil_assessment_type_id' => SoilAssessmentType::factory(), 'locale' => 'en',
            'title' => fake()->words(2, true), 'short_description' => null, 'description' => null];
    }
}
