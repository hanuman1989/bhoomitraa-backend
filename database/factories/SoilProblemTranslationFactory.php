<?php

namespace Database\Factories;

use App\Models\SoilProblem;
use App\Models\SoilProblemTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoilProblemTranslation> */
class SoilProblemTranslationFactory extends Factory
{
    protected $model = SoilProblemTranslation::class;

    public function definition(): array
    {
        return ['soil_problem_id' => SoilProblem::factory(), 'locale' => 'en',
            'name' => fake()->words(3, true), 'description' => fake()->paragraph()];
    }
}
