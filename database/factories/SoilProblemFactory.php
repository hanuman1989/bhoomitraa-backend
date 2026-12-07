<?php

namespace Database\Factories;

use App\Models\SoilProblem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoilProblem> */
class SoilProblemFactory extends Factory
{
    protected $model = SoilProblem::class;

    public function definition(): array
    {
        return ['slug' => fake()->unique()->slug(2), 'problem_type' => 'physical',
            'default_priority' => 'medium', 'sort_order' => 0, 'verification_status' => 'pending', 'is_active' => false];
    }

    public function withTranslations(string $english = 'Example problem', string $hindi = 'उदाहरण समस्या'): static
    {
        return $this->afterCreating(function (SoilProblem $problem) use ($english, $hindi): void {
            foreach (['en' => $english, 'hi' => $hindi] as $locale => $name) {
                $problem->translations()->create(['locale' => $locale, 'name' => $name, 'description' => $name.' description']);
            }
        });
    }

    public function verified(): static
    {
        return $this->state(fn (): array => ['verification_status' => 'verified']);
    }

    public function active(): static
    {
        return $this->verified()->state(fn (): array => ['is_active' => true]);
    }
}
