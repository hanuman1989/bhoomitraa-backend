<?php

namespace Database\Factories;

use App\Models\Crop;
use App\Models\FertilizerRecommendation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FertilizerRecommendation> */
class FertilizerRecommendationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'crop_id' => Crop::factory()->published(),
            'variety_scope' => 'all',
            'season_scope' => 'all',
            'region_scope' => 'all',
            'irrigation_condition' => null,
            'knowledge_source_id' => null,
            'is_verified' => false,
            'is_active' => false,
        ];
    }

    public function active(): static
    {
        return $this->state(['is_verified' => true, 'is_active' => true]);
    }
}
