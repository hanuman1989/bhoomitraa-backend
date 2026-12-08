<?php

namespace Database\Factories;

use App\Models\Crop;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FertilizerRecommendation> */
class FertilizerRecommendationFactory extends Factory
{
    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function verified(): static
    {
        return $this->state(['is_verified' => true]);
    }

    public function active(): static
    {
        return $this->verified()->state(['is_active' => true]);
    }

    public function withNutrients(): static
    {
        return $this->has(FertilizerRecommendationNutrient::factory(), 'nutrients');
    }

    public function definition(): array
    {
        return ['crop_id' => Crop::factory()->published(), 'variety_scope' => 'all', 'season_scope' => 'all',
            'region_scope' => 'all', 'irrigation_condition' => null,
            'is_verified' => false, 'is_active' => false];
    }
}
