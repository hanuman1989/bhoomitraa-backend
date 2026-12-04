<?php

namespace Database\Factories;

use App\Models\Farm;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class FarmerSoilAssessmentFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'farm_id' => fn (array $attributes): int => Farm::factory()->create(['user_id' => $attributes['user_id']])->id,
            'crop_id' => null, 'farm_crop_cycle_id' => null, 'area_scope' => 'farm', 'area_snapshot' => null,
            'source' => 'farmer', 'setup_status' => 'draft', 'completed_step' => 0, 'assessed_at' => null];
    }

    public function completed(): static
    {
        return $this->state(fn (): array => ['setup_status' => 'completed', 'completed_step' => 6, 'assessed_at' => now()]);
    }
}
